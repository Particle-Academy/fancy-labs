<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use App\Lab\Certify\PythonCandidate;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\BrowserLabel;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\Lanes\CoverageConverter;
use App\Lab\RunLog;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One lane of the `cowork` benchmark: two people sharing one live UI, in two
 * real headless browser peers, over a real host and the selected socket server.
 *
 * 1. The host: the starter kit plus the fancy-cowork-php candidate
 *    (SidecarHost::forCowork()), migrated into a fresh SQLite database per
 *    run; or the Node or Python host in lanes/cowork, for their briefs. The
 *    socket server is a per-run fancy-sockets process by default, or Genie's
 *    shared WebSockets service when selected. Laravel publishes through its
 *    own `fancy-pusher` driver.
 * 2. The fixture project (CoworkFixture): the browser app built from the
 *    agent-integrations and fancy-query candidates in the kit site project.
 * 3. `cowork:doctor` runs on the host as it is, with nothing bound.
 * 4. The driver (lanes/cowork/driver.mjs) starts the host twice
 *    (once with nothing bound, once with the lab's scenario bindings, both
 *    from lanes/cowork/laravel-router.php), then runs every scenario in one
 *    headless browser, one context per peer, with trusted input.
 * 5. CoworkChecks judges; what the run used is what LOADED: the host's PHP
 *    class log (the Node host's V8 coverage, or the Python host's own record of
 *    the functions its requests ran), and the browser's V8 coverage mapped
 *    through source maps.
 *
 * Zero paid: no model is called.
 */
class CoworkRunner
{
    public const REFERENCE = 'cowork-v1';

    public const KIND = 'cowork';

    /** The Python host's package (cowork-python-v1). */
    public const PYTHON = 'fancy-cowork-py';

    /** What each Python host process executed: the unbound one, then the bound one. */
    public const PYTHON_REPORTS = ['cowork-python-unbound.json', 'cowork-python.json'];

    /** Every file a lane writes into its run directory (screenshots aside). */
    public const FILES = ['cowork-job.json', 'cowork-result.json', 'cowork-events.log', 'driver.log', 'classes.log', 'doctor.log', 'host.sqlite', 'storage/logs/laravel.log', 'sockets.log', 'node-coverage.json', 'node-coverage.log',
        'sockets-execution.json', 'sockets-window.json', ...self::PYTHON_REPORTS];

    /**
     * Genie's WebSockets connection, as Genie hands it to every process.
     * Passed to the host and the browser by NAME: no value, and above all not
     * the secret, is ever written into the job, a log or a result.
     */
    public const SOCKET_ENV = ['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME'];

    /** The repos a run must load, by backend, or it measured nothing about them. */
    public const MUST_LOAD = ['laravel' => ['fancy-cowork-php', 'agent-integrations', 'fancy-query'], 'node' => ['fancy-cowork-js', 'agent-integrations', 'fancy-query'],
        'python' => [self::PYTHON, 'agent-integrations', 'fancy-query']];

    public function __construct(private readonly ?SidecarHost $host = null, private readonly ?CoworkFixture $fixture = null, private readonly ?SocketServer $sockets = null, private readonly ?CoworkNodeHost $nodeHost = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = CoworkBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php', 'backend' => $brief['backend'],
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug'], 'backend' => $brief['backend']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The cowork runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the cowork benchmark runs only its zero-paid scripted browser peers (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a cowork lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $sockets = $this->sockets ?? SocketServer::fromConfig();
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $stack['sockets'] = $sockets->mode();
        $detail['sockets'] = ['server' => $sockets->mode(), 'presence_routing' => $sockets->presenceRouting()];
        // Rebound: the closure captured the stack by value, so a refusal from
        // here on must still say which socket server the lane was on.
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if (! $sockets->isOwn()) {
            $absent = array_values(array_filter(self::SOCKET_ENV, static fn (string $name): bool => ! is_string(getenv($name)) || getenv($name) === ''));
            if ($absent !== []) {
                return $refuse('Refused: no Genie WebSockets service connection in this process (missing '.implode(', ', $absent).'). Run the lab under Genie with the shared `websockets` engine in use (genie `services` list).');
            }
        }

        $node = $brief['backend'] === 'node';
        $nodeHost = $this->nodeHost ?? new CoworkNodeHost;
        if ($node && $nodeHost->candidate() === null) {
            return $refuse('Refused: no fancy-cowork-js candidate is installed for the Node host: run `php artisan lab:install-candidate fancy-cowork-js <sha>`.');
        }
        $python = null;
        if ($brief['backend'] === 'python') {
            $python = PythonCandidate::selected(self::PYTHON, CoworkPackages::find(self::PYTHON)['name']);
            if ($python === null) {
                return $refuse('Refused: no fancy-cowork-py candidate is installed for the Python host: run `php artisan lab:install-candidate fancy-cowork-py <sha>`.');
            }
        }

        try {
            $interpreter = $python?->python();
            if ($sockets->isOwn()) {
                $log?->append('cowork.sockets', ['message' => 'Preparing fancy-sockets']);
                $sockets->ensure(fn (string $m) => $log?->append('cowork.sockets', ['message' => $m]));
            }
            $log?->append('cowork.fixture', ['message' => 'Preparing the fixture project']);
            $fixture = ($this->fixture ?? new CoworkFixture)->ensure(fn (string $m) => $log?->append('cowork.fixture', ['message' => $m]));
            $say = fn (string $m) => $log?->append('cowork.host', ['message' => $m]);
            $say(['laravel' => 'Preparing the Laravel host', 'node' => 'Preparing the Node host', 'python' => 'Using the installed fancy-cowork-py candidate'][$brief['backend']]);
            // The Python host is one file run by the candidate's own interpreter: nothing to build.
            $host = match ($brief['backend']) {
                'python' => null,
                'node' => $nodeHost->ensure($say),
                default => ($this->host ?? SidecarHost::forCowork())->ensure($say),
            };
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The cowork fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $fixtureDir = (string) $fixture['dir'];
        $stack += ['fixture' => $fixture['key']];
        $detail += ['fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidates' => $fixture['candidates']]];
        if ($host !== null) {
            $stack += ['host' => $host['key'], ...($node ? [] : ['starter' => $host['starter_commit']])];
            $detail += ['project_dir' => (string) $host['dir'],
                'host' => ['key' => $host['key'], ...($node ? [] : ['starter_commit' => $host['starter_commit']]), 'built_at' => $host['built_at'], 'candidate' => $host['candidate']]];
        }

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $hostDir = $host === null ? $runDir : (string) $host['dir'];
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'screenshots'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['cowork-events.log', 'classes.log'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $driver = ['scenarios' => [], 'errors' => []];
        try {
            $env = $this->env($runDir, $hostDir);
            // fancy-sockets: this run's own server and app. Its connection is
            // process env ONLY: `$env` is written into the job file, and the
            // secret must never be.
            $socketEnv = $sockets->isOwn() ? $sockets->start($runDir) : [];
            if ($brief['backend'] === 'laravel') {
                $this->migrate($hostDir, $env + $socketEnv);
            }
            $doctor = $this->doctor($hostDir, $env + $socketEnv, $runDir, $brief['backend'], $interpreter);
            $t = microtime(true);
            $driver = $this->drive($runDir, $this->job($runDir, $fixtureDir, $hostDir, $env, $sockets->presenceRouting(), $brief['backend'], $interpreter), $socketEnv);
            $timing['drive_s'] = round(microtime(true) - $t, 1);
            foreach ($driver['scenarios'] as $i => $row) {
                if (is_array($row) && ($row['name'] ?? null) === 'nothing-until-configured') {
                    $driver['scenarios'][$i]['doctor'] = $doctor;
                }
            }
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            $sockets->stop($runDir);
        }

        $judged = CoworkChecks::evaluate($driver);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used
        $browser = array_values(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])));
        // The Node host's own V8 coverage (cowork-node-v1); the Laravel host's class log.
        $npm = $node ? $this->nodeCoverage($runDir) : null;
        $php = $brief['backend'] !== 'laravel' ? ['loaded' => [], 'booted_only' => []] : LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        try {
            $used = [
                ...($python === null ? UsedPackages::projectUsage($hostDir, $node ? (array) $npm['packages'] : $php['loaded'])['used'] : []),
                ...UsedPackages::projectUsage($fixtureDir, $browser)['used'],
                // The socket server ran as its own process from a checkout
                // verified to be its commit, so it is credited from that, with
                // the first-party packages it runs on (fancy-ws).
                ...($sockets->isOwn() ? [$sockets->used(), ...$sockets->dependencies()] : []),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        $executed = null;
        if ($python !== null) {
            try {
                [$credit, $executed] = $python->proven(array_map(static fn (string $f): string => $runDir.'/'.$f, self::PYTHON_REPORTS));
                $used = [$credit, ...$used];
            } catch (RuntimeException $e) {
                // Which code ran is not proven, so nothing in this run is credited.
                $used = [];
                $failures[] = ['check' => 'provenance', 'step' => null, 'detail' => $e->getMessage()];
            }
        }
        foreach (self::MUST_LOAD[$brief['backend']] ?? self::MUST_LOAD['laravel'] as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed with two browser peers over ".['laravel' => 'Laravel', 'node' => 'Node (fancy-cowork-js)', 'python' => 'Python (fancy-cowork-py)'][$brief['backend']].' and '.($sockets->isOwn() ? 'fancy-sockets (at '.substr($sockets->used()['reference'], 0, 7).'), presence whispered directly with the server-stamped sender' : "Genie's WebSockets service, presence routed through the server").": refused everything until configured, honoured consent none, notify and accept, blocked the lower rank's real input and handed back at idleMs, followed, drove only with control, kept independent views apart, never put a masked value on the wire, and refused off-origin, oversize, rate-exceeding and host-refused intents.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'loaded' => $php['loaded'],
            // Read by RunLaneJob::used(): what the Python host executed, once proven.
            'loaded_python' => $executed,
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'] ?? [], 'browser' => $driver['coverage'] ?? null, 'node' => $npm, 'python' => $executed, 'used' => $used],
            'used_packages' => $used,
            'socket_receipt' => $sockets->receipt(),
            'browser_version' => $driver['browser'] ?? null,
            'steps' => $steps,
            'failures' => $failures,
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /**
     * The host's environment for this run (socket credentials passed separately). `false`
     * values CLEAR an inherited variable (KitProcessEnv), which is how a
     * DB_CONNECTION from the shell can never reach the host.
     *
     * @return array<string,string|false>
     */
    private function env(string $runDir, string $hostDir): array
    {
        File::put($runDir.'/host.sqlite', '');

        return KitProcessEnv::make($runDir.'/host.sqlite', [
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'APP_DEBUG' => 'true', 'LOG_STACK' => 'single',
            'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'QUEUE_CONNECTION' => 'sync',
            'CW_EVENTS' => $runDir.'/cowork-events.log', 'CW_SCENARIO' => $runDir.'/scenario.json',
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
    }

    /** @param array<string,string> $env */
    private function migrate(string $hostDir, array $env): void
    {
        $migrate = new Process([(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction'], $hostDir, $env, null, 300);
        $migrate->run();
        if (! $migrate->isSuccessful()) {
            throw new RuntimeException('Migrating the host database failed: '.substr($migrate->getErrorOutput().$migrate->getOutput(), -1000));
        }
    }

    /**
     * `cowork:doctor` on the host exactly as installed: nothing is bound there
     * (the lab's bindings live in the router, which artisan never loads).
     *
     * @param  array<string,string>  $env
     * @return array{exit:?int, output:string}
     */
    private function doctor(string $hostDir, array $env, string $runDir, string $backend = 'laravel', ?string $python = null): array
    {
        // The Node and Python hosts' `--doctor` is their package's doctor() with nothing bound.
        $command = match ($backend) {
            'node' => [(string) config('lab.lanes.node'), 'node-host.mjs', '--doctor'],
            'python' => [...self::pythonHost($python), '--doctor'],
            default => [(string) config('lab.kit_site.php'), 'artisan', 'cowork:doctor', '--no-interaction', '--no-ansi'],
        };
        $doctor = new Process($command, $hostDir, $env, null, 120);
        $doctor->run();
        $output = $doctor->getOutput().$doctor->getErrorOutput();
        File::put($runDir.'/doctor.log', 'exit '.var_export($doctor->getExitCode(), true)."\n".$output);

        return ['exit' => $doctor->getExitCode(), 'output' => mb_substr($output, 0, 4000)];
    }

    /** @return list<string> the Python host, run by the candidate's own interpreter and nothing from the environment */
    private static function pythonHost(?string $python): array
    {
        return [$python ?? throw new RuntimeException('The Python host needs its candidate\'s interpreter.'), '-I', '-B', base_path('lanes/cowork/python-host.py')];
    }

    /** @param array<string,string> $env
     * @return array<string,mixed> the driver's job */
    private function job(string $runDir, string $fixtureDir, string $hostDir, array $env, string $presenceRouting = 'server', string $backend = 'laravel', ?string $python = null): array
    {
        $php = (string) config('lab.kit_site.php');
        // The Node host (cowork-node-v1) runs from its own project, exits on stdin end so its
        // V8 coverage is written, and trusts the system's CAs for the TLS socket service.
        // The Python host (cowork-python-v1) stops the same way, for its own measurement.
        $command = match ($backend) {
            'node' => [(string) config('lab.lanes.node'), '--use-system-ca', 'node-host.mjs', '--port', '{port}'],
            'python' => [...self::pythonHost($python), '--port', '{port}'],
            default => [$php, '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), '-S', '127.0.0.1:{port}', base_path('lanes/cowork/laravel-router.php')],
        };
        if ($backend === 'node') {
            $env['NODE_V8_COVERAGE'] = $runDir.'/node-coverage';
        }
        if ($backend === 'python') {
            $env['CW_PYTHON_REPORT_DIR'] = $runDir;
        }

        return [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'dist' => $fixtureDir.'/dist',
            'out' => $runDir,
            'host_dir' => $hostDir,
            // The driver spawns with these on top of its own environment; the
            // cleared names are listed so it can drop them (JSON has no `false`).
            'env' => array_filter($env, static fn ($v): bool => $v !== false),
            'clear_env' => array_keys(array_filter($env, static fn ($v): bool => $v === false)),
            // Names only: the driver copies these from its own environment.
            'pass_env' => self::SOCKET_ENV,
            // How cursors and field activity travel: the page reads it (SocketServer::presenceRouting).
            'presence_routing' => $presenceRouting,
            'backend' => ['kind' => $backend, 'command' => $command, 'graceful' => $backend !== 'laravel'],
            'margin_ms' => CoworkChecks::HAND_BACK_MARGIN_MS,
            'cursor_wait_ms' => CoworkChecks::CURSOR_WAIT_MS,
            'cursor_samples' => CoworkChecks::CURSOR_SAMPLES,
            'masked_drain_ms' => CoworkChecks::MASKED_DRAIN_MS,
            'mirrored_apply_ms' => CoworkChecks::MIRRORED_APPLY_MS,
            'mirrored_presence_idle_ms' => CoworkChecks::MIRRORED_PRESENCE_IDLE_MS,
            'mirrored_heartbeat_ms' => CoworkChecks::MIRRORED_HEARTBEAT_MS,
        ];
    }

    /**
     * Which first-party npm packages the Node host EXECUTED, from the directory its
     * NODE_V8_COVERAGE wrote on exit (lanes/passkeys/node-coverage.mjs, which drops the
     * host script itself and credits what ran from node_modules by its path).
     *
     * @return array{packages: list<string>, scripts: int, unmapped: list<string>}
     */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';

        return CoverageConverter::run(new Process([(string) config('lab.lanes.node'), base_path('lanes/passkeys/node-coverage.mjs'), $runDir.'/node-coverage', $out], base_path(), null, null, 300), $out, 'node host');
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job, array $socketEnv = []): array
    {
        File::put($runDir.'/cowork-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/cowork/driver.mjs'), $runDir.'/cowork-job.json', $runDir.'/cowork-result.json'],
            base_path(), $socketEnv === [] ? null : $socketEnv, null, (int) config('lab.cowork.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/cowork-result.json') ? json_decode((string) file_get_contents($runDir.'/cowork-result.json'), true) : null;
        if (! is_array($result)) {
            return ['scenarios' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
