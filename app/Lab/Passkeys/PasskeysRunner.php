<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\PythonCandidate;
use App\Lab\Certify\ReactFancyCandidate;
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
 * One lane of the `passkeys` benchmark: the use case the three passkey
 * packages exist for, in a real browser against a real backend.
 *
 * 1. The backend is prepared: for the Laravel brief, the starter kit plus the
 *    fancy-passkeys-php candidate (SidecarHost::forPasskeys()), migrated into
 *    a fresh SQLite database per phase; for the Node brief, the fixture
 *    project's node-host.mjs with the fancy-passkeys-js candidate; for the
 *    Python brief, python-host.py run by the fancy-passkeys-py candidate's own
 *    interpreter.
 * 2. The fixture project (PasskeysFixture) holds the browser app built from
 *    the fancy-passkeys-ui candidate.
 * 3. A throwaway self-signed certificate for `passkeys.test` is made for the
 *    https phase (its SPKI pin is how the browser trusts it).
 * 4. The driver (lanes/passkeys/driver.mjs) runs every phase in the sidecar's
 *    headless browser with Chromium's virtual WebAuthn authenticator.
 * 5. PasskeysChecks judges; what the run used is derived from what LOADED: the
 *    host's PHP class log, the Node host's V8 coverage, the Python host's own
 *    record of the functions its requests ran, the browser's V8
 *    coverage mapped through the bundle's source maps.
 *
 * Zero paid: no model is called. The run directory lives beside the kit runs,
 * so the run page lists it (KitRunArtifacts).
 */
class PasskeysRunner
{
    public const REFERENCE = 'passkeys-v1';

    public const KIND = 'passkeys';

    /** The Python host's package (passkeys-python-v1). */
    public const PYTHON = 'fancy-passkeys-py';

    /** What the Python host executed, by phase. The third phase refuses to start, so it has none. */
    public const PYTHON_REPORTS = ['https' => 'passkeys-python-https.json', 'localhost' => 'passkeys-python-localhost.json'];

    public const HTTPS_HOST = 'passkeys.test';

    public const LOCALHOST_HOST = 'lab.localhost';

    public const WRONG_HOST = 'evil.lab.localhost';

    /** The phases the driver runs, each with its own backend process (and database). */
    public const PHASES = ['https', 'localhost', 'ip-literal-config'];

    /** Every file a lane writes into its run directory (screenshots and raw coverage aside). */
    public const FILES = [
        'passkeys-job.json', 'passkeys-result.json', 'passkeys-events.log', 'driver.log', 'classes.log', 'node-coverage.json', 'node-coverage.log',
        'tls/cert.pem', 'tls/key.pem', 'host-https.sqlite', 'host-localhost.sqlite', 'host-ip-literal-config.sqlite', 'storage/logs/laravel.log',
        'passkeys-python-https.json', 'passkeys-python-localhost.json',
    ];

    /** The repos each brief's run must load, or it measured nothing about them. */
    private const MUST_LOAD = ['laravel' => ['fancy-passkeys-php', 'fancy-passkeys-ui'], 'node' => ['fancy-passkeys-js', 'fancy-passkeys-ui'],
        'python' => [self::PYTHON, 'fancy-passkeys-ui']];

    public function __construct(private readonly ?SidecarHost $host = null, private readonly ?PasskeysFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = PasskeysBriefs::find((string) $test->slug);
        $backend = $brief['backend'];
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php', 'backend' => $backend,
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug'], 'backend' => $backend];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The passkeys runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the passkeys benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a passkeys lane runs with --review-policy=checks, which calls no model.');
        }

        $fixtureBuilder = $this->fixture ?? new PasskeysFixture;
        try {
            if ($backend === 'node' && ! isset($fixtureBuilder->candidates()[PasskeysFixture::JS])) {
                return $refuse('Refused: no fancy-passkeys-js candidate is installed: run `php artisan lab:install-candidate fancy-passkeys-js <sha>`.');
            }
            $python = $backend === 'python' ? PythonCandidate::selected(self::PYTHON, PasskeysPackages::find(self::PYTHON)['name']) : null;
            if ($backend === 'python' && $python === null) {
                return $refuse('Refused: no fancy-passkeys-py candidate is installed: run `php artisan lab:install-candidate fancy-passkeys-py <sha>`.');
            }
            $interpreter = $python?->python();
            $log?->append('passkeys.fixture', ['message' => 'Preparing the fixture project']);
            $fixture = $fixtureBuilder->ensure(fn (string $m) => $log?->append('passkeys.fixture', ['message' => $m]));
            $host = null;
            if ($backend === 'laravel') {
                $log?->append('passkeys.host', ['message' => 'Preparing the Laravel host']);
                $host = ($this->host ?? SidecarHost::forPasskeys())->ensure(fn (string $m) => $log?->append('passkeys.host', ['message' => $m]));
            }
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The passkeys fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $fixtureDir = (string) $fixture['dir'];
        $stack += ['fixture' => $fixture['key']] + ($host === null ? [] : ['host' => $host['key'], 'starter' => $host['starter_commit']]);
        $detail += ['fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidates' => $fixture['candidates'], 'versions' => $fixture['versions']]]
            + ($host === null ? [] : ['project_dir' => (string) $host['dir'], 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidate' => $host['candidate']]]);

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'node-coverage', 'screenshots', 'tls'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['passkeys-events.log', 'classes.log'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $driver = ['scenarios' => [], 'errors' => []];
        try {
            $spki = PasskeysCertificate::make(self::HTTPS_HOST, $runDir.'/tls');
            $job = $this->job($backend, $runDir, $fixtureDir, $host === null ? null : (string) $host['dir'], $spki, $interpreter);
            $t = microtime(true);
            $driver = $this->drive($runDir, $job);
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        }

        // ---- judge
        $events = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/passkeys-events.log')) ?: [] as $line) {
            $decoded = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $events[] = $decoded;
            }
        }
        $judged = PasskeysChecks::evaluate($driver, $events);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used
        $browser = array_values(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])));
        $php = $host === null ? null : LoadedClasses::packages((string) $host['dir'], $runDir.'/classes.log');
        $npm = $backend === 'node' ? $this->nodeCoverage($runDir) : null;
        try {
            $used = [
                ...($php === null ? [] : UsedPackages::projectUsage((string) $host['dir'], $php['loaded'])['used']),
                ...$this->npmUsed($fixtureDir, [...$browser, ...($npm['packages'] ?? [])], $fixture['react_fancy_candidate'] ?? null),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        $executed = null;
        if ($python !== null) {
            try {
                [$credit, $executed] = $python->proven(array_map(static fn (string $f): string => $runDir.'/'.$f, array_values(self::PYTHON_REPORTS)));
                $used = [$credit, ...$used];
            } catch (RuntimeException $e) {
                // Which code ran is not proven, so nothing in this run is credited.
                $used = [];
                $failures[] = ['check' => 'provenance', 'step' => null, 'detail' => $e->getMessage()];
            }
        }
        foreach (self::MUST_LOAD[$backend] as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed against the {$backend} backend: registered and signed in at an https origin and at http://*.localhost, refused an IP-literal origin in the browser and in the configuration, refused a wrong-origin assertion, refused a replayed one at its consumed challenge, refused and flagged a cloned counter, and listed and revoked passkeys.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED.
            // The npm ones are credited here (from the fixture's lockfile), so
            // `used` below is the whole answer.
            'loaded' => $php['loaded'] ?? [],
            // Also read there: what the Python host executed, once proven.
            'loaded_python' => $executed,
            'coverage' => ['php' => $php['loaded'] ?? [], 'php_booted_only' => $php['booted_only'] ?? [], 'browser' => $driver['coverage'] ?? null, 'node' => $npm, 'python' => $executed, 'used' => $used],
            'used_packages' => $used,
            'origins' => $driver['origins'] ?? null,
            'phases' => $driver['phases'] ?? [],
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
     * npm packages that ran, credited from whichever tree holds them: the
     * fixture's (the candidates, checked against their packed integrity) or
     * the lab's own (React, and react-fancy when no packed candidate of it was built in).
     *
     * @param  list<string>  $names
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    private function npmUsed(string $fixtureDir, array $names, ?array $peer = null): array
    {
        $lock = json_decode((string) @file_get_contents($fixtureDir.'/package-lock.json'), true)['packages'] ?? [];
        $inFixture = [];
        $inLab = [];
        foreach (array_unique($names) as $name) {
            isset($lock['node_modules/'.$name]) ? $inFixture[] = $name : $inLab[] = $name;
        }
        $candidates = app(CandidateInstaller::class)->state();

        return [
            ...ReactFancyCandidate::usage($fixtureDir, $inFixture, $candidates, $peer),
            ...UsedPackages::fromLabNpm(base_path(), $inLab, $candidates),
        ];
    }

    /** @return array<string,mixed> the driver's job */
    private function job(string $backend, string $runDir, string $fixtureDir, ?string $hostDir, string $spki, ?string $python = null): array
    {
        $phaseEnv = [];
        $start = [];
        if ($backend === 'laravel') {
            $env = KitProcessEnv::make($runDir.'/host-https.sqlite', [
                'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'APP_DEBUG' => 'true', 'LOG_STACK' => 'single', 'AUTH_MODEL' => 'LabPasskeyUser',
                'SESSION_DRIVER' => 'file', 'CACHE_STORE' => 'file', 'PASSKEYS_RATE_LIMITER' => 'lab-passkeys', 'PK_EVENTS' => $runDir.'/passkeys-events.log',
                'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes((string) $hostDir)),
            ]);
            foreach (self::PHASES as $phase) {
                $db = $runDir.'/host-'.$phase.'.sqlite';
                File::put($db, '');
                $migrate = new Process([(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction'], $hostDir, ['DB_DATABASE' => $db] + $env, null, 300);
                $migrate->run();
                if (! $migrate->isSuccessful()) {
                    throw new RuntimeException("Migrating the {$phase} database failed: ".substr($migrate->getErrorOutput().$migrate->getOutput(), -1000));
                }
                $phaseEnv[$phase] = ['DB_DATABASE' => $db];
            }
            $start = [
                'command' => [(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), '-S', '127.0.0.1:{port}', base_path('lanes/passkeys/laravel-router.php')],
                'cwd' => $hostDir, 'env' => array_filter($env, static fn ($v): bool => $v !== false), 'rp_env' => 'PASSKEYS_RP_ID', 'origins_env' => 'PASSKEYS_ORIGINS',
            ];
        } elseif ($backend === 'python') {
            foreach (self::PHASES as $phase) {
                $phaseEnv[$phase] = ['PK_DB' => $runDir.'/host-'.$phase.'.sqlite']
                    + (isset(self::PYTHON_REPORTS[$phase]) ? ['PK_PYTHON_REPORT' => $runDir.'/'.self::PYTHON_REPORTS[$phase]] : []);
            }
            $start = [
                'command' => [(string) $python, '-I', '-B', base_path('lanes/passkeys/python-host.py')], 'cwd' => $runDir,
                'env' => ['PK_EVENTS' => $runDir.'/passkeys-events.log'], 'rp_env' => 'PK_RP_ID', 'origins_env' => 'PK_ORIGINS',
            ];
        } else {
            $start = [
                'command' => [(string) config('lab.lanes.node'), $fixtureDir.'/node-host.mjs'], 'cwd' => $fixtureDir,
                'env' => ['PK_EVENTS' => $runDir.'/passkeys-events.log', 'NODE_V8_COVERAGE' => $runDir.'/node-coverage'], 'rp_env' => 'PK_RP_ID', 'origins_env' => 'PK_ORIGINS',
            ];
        }

        return [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'backend' => $backend,
            'dist' => $fixtureDir.'/dist',
            'out' => $runDir,
            'https_host' => self::HTTPS_HOST, 'localhost_host' => self::LOCALHOST_HOST, 'wrong_host' => self::WRONG_HOST,
            'cert' => ['key' => $runDir.'/tls/key.pem', 'cert' => $runDir.'/tls/cert.pem', 'spki' => $spki],
            'phase_env' => $phaseEnv === [] ? new \stdClass : $phaseEnv,
            'start' => $start,
        ];
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job): array
    {
        File::put($runDir.'/passkeys-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/passkeys/driver.mjs'), $runDir.'/passkeys-job.json', $runDir.'/passkeys-result.json'],
            base_path(), null, null, (int) config('lab.passkeys.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/passkeys-result.json') ? json_decode((string) file_get_contents($runDir.'/passkeys-result.json'), true) : null;
        if (! is_array($result)) {
            return ['scenarios' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';

        return CoverageConverter::run(new Process([(string) config('lab.lanes.node'), base_path('lanes/passkeys/node-coverage.mjs'), $runDir.'/node-coverage', $out], base_path(), null, null, 300), $out, 'node host');
    }
}
