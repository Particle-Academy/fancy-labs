<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\Lanes\CoverageConverter;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One lane of the `sidecar-auth` benchmark.
 *
 * 1. The sidecar host (SidecarHost: the starter kit + the fancy-service-token
 *    candidate) is prepared.
 * 2. A real sidecar process starts on loopback: the FastAPI app
 *    (lanes/sidecar/python/sidecar.py, under the lanes venv) or the node:http
 *    app (lanes/sidecar/node/sidecar.mjs, with NODE_V8_COVERAGE), configured
 *    by environment with two fresh random keys (current and previous) and the
 *    previous key's grace window.
 * 3. The host driver (lanes/sidecar/host-driver.php) runs inside the host with
 *    the recording autoloader and sends every scenario through the host's own
 *    HTTP client.
 * 4. The sidecar is stopped by closing its stdin, so it exits normally and
 *    writes what it loaded.
 * 5. SidecarChecks judges every scenario; LeakScan searches every file the run
 *    wrote for every token and key; what the run used is derived from what
 *    LOADED: the PHP class log against the host's lockfile, the Python
 *    process's own module report, the Node process's V8 coverage.
 *
 * Zero paid: no model is called. Everything is written to the lane's run
 * directory beside the kit runs, so the run page lists it (KitRunArtifacts).
 * The keys never touch a file: they reach the processes by environment, and
 * the tokens the driver sent are handed back through a scratch file outside the
 * run directory that is deleted once the scan has read it.
 */
class SidecarRunner
{
    public const REFERENCE = 'sidecar-v1';

    public const KIND = 'sidecar-auth';

    /** Every file a lane writes into its run directory (raw coverage aside). */
    public const FILES = [
        'sidecar-job.json', 'sidecar-result.json', 'sidecar-events.log', 'sidecar.log', 'sidecar-process.log', 'host-driver.log',
        'classes.log', 'sidecar-loaded.json', 'node-coverage.json', 'node-coverage.log', 'leak-scan.json', 'host.sqlite', 'storage/logs/laravel.log',
    ];

    private const LEG = ['python' => 'fancy-service-token-py', 'node' => 'fancy-service-token-js'];

    /**
     * The repos a sidecar's run must load, or it measured nothing about them.
     * BenchmarkCandidates derives the benchmark's requirement from this.
     *
     * @return list<string>
     */
    public static function mustLoad(string $sidecar): array
    {
        return ['fancy-service-token', self::LEG[$sidecar] ?? throw new RuntimeException("Unknown sidecar {$sidecar}.")];
    }

    public function __construct(private readonly SidecarHost $host = new SidecarHost) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = SidecarBriefs::find((string) $test->slug);
        $sidecar = $brief['sidecar'];
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php', 'sidecar' => $sidecar];
        $detail = ['brief' => $brief['slug'], 'sidecar' => $sidecar];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The sidecar runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the sidecar-auth benchmark runs only its zero-paid scripted caller (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a sidecar lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('sidecar.host', ['message' => 'Preparing the sidecar host']);
            $host = $this->host->ensure(fn (string $m) => $log?->append('sidecar.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The sidecar host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit']];
        $detail += ['project_dir' => $hostDir, 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidate' => $host['candidate']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'node-coverage'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['sidecar-events.log', 'sidecar.log', 'classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }

        $keys = ['current' => random_bytes(32), 'previous' => random_bytes(32)];
        $kids = ['current' => 'k-cur-'.bin2hex(random_bytes(3)), 'previous' => 'k-prev-'.bin2hex(random_bytes(3))];
        $scratch = sys_get_temp_dir().'/flabs-sidecar-tokens-'.$laneId.'-'.bin2hex(random_bytes(6)).'.json';
        $context = ['sidecar' => $sidecar, 'request_id_prefix' => 'lab-'.$laneId, 'accept_until' => 0,
            'previous_kid' => $kids['previous'], 'current_kid' => $kids['current'], 'unsafe_request_id' => 'not a safe id; <script>'];
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $process = null;
        $input = null;
        $driver = ['scenarios' => [], 'errors' => []];

        try {
            $t = microtime(true);
            $context['accept_until'] = time() + (int) config('lab.sidecar.grace_s');
            [$process, $input, $port] = $this->startSidecar($sidecar, $runDir, $keys, $kids, $context['accept_until']);
            $timing['sidecar_start_s'] = round(microtime(true) - $t, 1);
            $log?->append('sidecar.started', ['message' => "{$sidecar} sidecar on 127.0.0.1:{$port}"]);

            $t = microtime(true);
            $driver = $this->drive($hostDir, $runDir, $port, $keys, $kids, $context, $scratch);
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $driver['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            $this->stopSidecar($process, $input, $runDir);
        }

        // ---- judge
        $events = [];
        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/sidecar-events.log')) ?: [] as $line) {
            $decoded = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($decoded)) {
                $events[] = $decoded;
            }
        }
        $judged = SidecarChecks::evaluate($driver, $events, (string) @file_get_contents($runDir.'/sidecar.log'), $context);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $python = $sidecar === 'python' && is_file($runDir.'/sidecar-loaded.json') ? json_decode((string) file_get_contents($runDir.'/sidecar-loaded.json'), true) : null;
        $npm = null;
        try {
            // Keep the leak scan and scratch-token cleanup on converter failure too.
            $npm = $sidecar === 'node' ? $this->nodeCoverage($runDir) : null;
            if ($sidecar === 'python') {
                (new FixtureRuntime)->verifyPythonReport('fancy-service-token-py', is_array($python) ? $python : null);
            }
            $used = [
                ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'],
                ...UsedPackages::fromPythonReport(is_array($python) ? $python : null),
                ...UsedPackages::fromLabNpm($sidecar === 'node' ? (new FixtureRuntime)->npmBase('fancy-service-token-js') : base_path(), $npm['packages'] ?? [], app(CandidateInstaller::class)->state()),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::mustLoad($sidecar) as $leg) {
            if (! in_array($leg, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$leg}, so it measured nothing about it"];
            }
        }

        // ---- the leak scan: last, over everything the run wrote
        $tokens = is_file($scratch) ? (json_decode((string) file_get_contents($scratch), true) ?: []) : [];
        @unlink($scratch);
        $leakStep = ['index' => count($steps), 'call' => 'no-secret-or-token-captured', 'by' => 'lab', 'pass' => false, 'problems' => [], 'text' => ''];
        try {
            if ($tokens === []) {
                throw new RuntimeException('the host reported no tokens, so there was nothing to search for');
            }
            $scan = LeakScan::scan($runDir, LeakScan::needles(array_values(array_map('strval', $tokens)), array_values($keys)));
            File::put($runDir.'/leak-scan.json', json_encode($scan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $leakStep['text'] = "{$scan['needles']} needles ({$scan['files']} files, {$scan['bytes']} bytes searched)";
            foreach ($scan['hits'] as $hit) {
                $leakStep['problems'][] = "{$hit['needle']} found in {$hit['file']}";
            }
        } catch (RuntimeException $e) {
            $leakStep['problems'][] = 'the leak scan could not run: '.$e->getMessage();
        }
        $leakStep['pass'] = $leakStep['problems'] === [];
        if (! $leakStep['pass']) {
            $failures[] = ['check' => 'leak', 'step' => $leakStep['index'], 'detail' => implode('; ', $leakStep['problems'])];
        }
        $steps[] = $leakStep;

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed against the {$sidecar} sidecar: the valid calls reached the handler with their request id, every refusal carried its named reason before any body byte reached the application, the previous key worked inside its window and not after it, and no token or key appears in anything the run captured.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED,
            // the Python process's own module report and the npm tuples already
            // measured from the selected environment, never shared node_modules.
            'loaded' => $php['loaded'],
            'loaded_python' => is_array($python) ? $python : null,
            'loaded_npm' => $npm['packages'] ?? null,
            'used_packages' => $used,
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'npm' => $npm, 'python' => $python, 'used' => $used],
            'steps' => $steps,
            'failures' => $failures,
            'accept_until' => $context['accept_until'],
            'laravel' => $driver['laravel'] ?? null,
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /**
     * @param  array{current:string, previous:string}  $keys
     * @param  array{current:string, previous:string}  $kids
     * @return array{0: Process, 1: InputStream, 2: int}
     */
    private function startSidecar(string $sidecar, string $runDir, array $keys, array $kids, int $acceptUntil): array
    {
        $env = KitProcessEnv::make($runDir.'/host.sqlite', [
            'FST_KEYS' => (string) json_encode([
                ['kid' => $kids['current'], 'secret_hex' => bin2hex($keys['current']), 'accept_until' => null],
                ['kid' => $kids['previous'], 'secret_hex' => bin2hex($keys['previous']), 'accept_until' => $acceptUntil],
            ]),
            'FST_AUDIENCE' => 'ocr-sidecar',
            'FST_ISSUER' => 'flabs-host',
            'FST_CLOCK_SKEW' => '10',
            'SIDECAR_LOG' => $runDir.'/sidecar.log',
            'SIDECAR_EVENTS' => $runDir.'/sidecar-events.log',
            'SIDECAR_LOADED' => $runDir.'/sidecar-loaded.json',
            'NODE_V8_COVERAGE' => $runDir.'/node-coverage',
            'PYTHONDONTWRITEBYTECODE' => '1',
        ]);
        $command = $sidecar === 'python'
            ? [(new FixtureRuntime)->python('fancy-service-token-py'), '-I', '-B', base_path('lanes/sidecar/python/sidecar.py')]
            : (new FixtureRuntime)->node('fancy-service-token-js', base_path('lanes/sidecar/node/sidecar.mjs'));

        $input = new InputStream;
        $process = new Process($command, base_path(), $env, null, null);
        $process->setInput($input);
        $process->start();

        $deadline = microtime(true) + 60;
        $out = '';
        while (microtime(true) < $deadline) {
            $out .= $process->getIncrementalOutput();
            if (preg_match('/\{"listening":\s*(\d+)\}/', $out, $m) === 1) {
                return [$process, $input, (int) $m[1]];
            }
            if (! $process->isRunning()) {
                break;
            }
            usleep(100_000);
        }
        $input->close();
        $process->stop(3);
        File::put($runDir.'/sidecar-process.log', $process->getOutput().$process->getErrorOutput());

        throw new RuntimeException("The {$sidecar} sidecar did not start listening: ".substr($process->getErrorOutput(), -1500));
    }

    private function stopSidecar(?Process $process, ?InputStream $input, string $runDir): void
    {
        if ($process === null) {
            return;
        }
        $input?->close();
        $deadline = microtime(true) + 20;
        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        if ($process->isRunning()) {
            $process->stop(3);
        }
        File::put($runDir.'/sidecar-process.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
    }

    /**
     * @param  array{current:string, previous:string}  $keys
     * @param  array{current:string, previous:string}  $kids
     * @param  array<string,mixed>  $context
     * @return array<string,mixed>
     */
    private function drive(string $hostDir, string $runDir, int $port, array $keys, array $kids, array $context, string $scratch): array
    {
        $job = [
            'sidecar_url' => 'http://127.0.0.1:'.$port.'/ocr',
            'audience' => 'ocr-sidecar',
            'other_audience' => 'billing-sidecar',
            'request_id_prefix' => $context['request_id_prefix'],
            'accept_until' => $context['accept_until'],
            'pages' => 200,
        ];
        File::put($runDir.'/sidecar-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $env = KitProcessEnv::make($runDir.'/host.sqlite', [
            'APP_URL' => 'http://127.0.0.1',
            'LAB_CLASS_LOG' => $runDir.'/classes.log',
            'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
            'LOG_STACK' => 'single',
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage',
            'FANCY_SERVICE_TOKEN_ISSUER' => 'flabs-host',
            'FANCY_SERVICE_TOKEN_KEY_ID' => $kids['current'],
            'FANCY_SERVICE_TOKEN_SECRET' => 'base64:'.base64_encode($keys['current']),
            'LAB_FST_PREVIOUS_KID' => $kids['previous'],
            'LAB_FST_PREVIOUS_SECRET' => 'base64:'.base64_encode($keys['previous']),
            'LAB_TOKENS_SCRATCH' => $scratch,
        ]);
        $process = new Process([
            (string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
            base_path('lanes/sidecar/host-driver.php'), $runDir.'/sidecar-job.json', $runDir.'/sidecar-result.json',
        ], $hostDir, $env, null, (int) config('lab.sidecar.timeout'));
        $process->run();
        File::put($runDir.'/host-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/sidecar-result.json') ? json_decode((string) file_get_contents($runDir.'/sidecar-result.json'), true) : null;
        if (! is_array($result)) {
            return ['scenarios' => [], 'errors' => ['the host driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the host driver exited '.$process->getExitCode();
        }

        return $result;
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';

        return CoverageConverter::run(new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out, (new FixtureRuntime)->npmBase('fancy-service-token-js')], base_path(), null, null, 300), $out, 'node sidecar');
    }
}
