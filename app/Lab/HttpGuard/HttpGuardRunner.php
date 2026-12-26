<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\UsedPackages;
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
 * One lane of the `http-guard` benchmark (fancy-conformance suites/http/SPEC.md,
 * CC-fancy-0031).
 *
 * 1. The Laravel host (SidecarHost::forHttpGuard: the starter kit + the
 *    fancy-http-guard candidate, nothing else) is prepared.
 * 2. Two real hosts start on loopback, each behind a small HTTP server of the
 *    lab's own that counts the body bytes the application pulled:
 *    lanes/http-guard/laravel-host.php inside the Laravel host (with the
 *    recording autoloader), and lanes/http-guard/python/host.py, FastAPI with
 *    fancy-http-guard, under the lanes venv.
 * 3. Every scenario in lanes/http-guard/scenarios.json (fancy-conformance
 *    `http/request-guards` rows) is sent to BOTH, byte for byte the same, over
 *    a raw socket (HttpGuardClient).
 * 4. lanes/http-guard/normalise.mjs runs @particle-academy/fancy-http-errors in
 *    Node over every response both hosts sent, with V8 coverage on.
 * 5. HttpGuardChecks judges the capture. What the run used is derived from what
 *    LOADED: the PHP class log, the Python process's module report, the Node
 *    process's coverage; the three repos are required.
 *
 * Zero paid: no model is called. Everything is written to the lane's run
 * directory beside the kit runs, so the run page lists it (KitRunArtifacts).
 */
class HttpGuardRunner
{
    public const REFERENCE = 'http-guard-v1';

    public const KIND = 'http-guard';

    public const MUST_LOAD = ['fancy-http-guard', 'fancy-http-guard-py', 'fancy-http-errors'];

    /** Every file a lane writes into its run directory (raw coverage aside). */
    public const FILES = [
        'http-guard-result.json', 'http-guard-laravel-job.json', 'http-guard-fastapi-job.json',
        'http-guard-laravel-events.log', 'http-guard-fastapi-events.log', 'http-guard-laravel.log', 'http-guard-fastapi.log',
        'http-guard-normalise-in.json', 'http-guard-normalise-out.json', 'http-guard-normalise.log', 'http-guard-fastapi-loaded.json',
        'node-coverage.json', 'node-coverage.log', 'classes.log', 'host.sqlite', 'storage/logs/laravel.log',
    ];

    public function __construct(private readonly ?SidecarHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = HttpGuardBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The http-guard runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the http-guard benchmark runs only its zero-paid scripted hosts (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: an http-guard lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('http-guard.host', ['message' => 'Preparing the Laravel host']);
            $host = ($this->host ?? SidecarHost::forHttpGuard())->ensure(fn (string $m) => $log?->append('http-guard.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The http-guard Laravel host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit']];
        $detail += ['project_dir' => $hostDir, 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidate' => $host['candidate']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $t = microtime(true);
        $result = $this->capture($hostDir, $runDir, fn (string $m) => $log?->append('http-guard.capture', ['message' => $m]));
        $timing['capture_s'] = round(microtime(true) - $t, 1);

        $judged = HttpGuardChecks::evaluate($result);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $python = is_file($runDir.'/http-guard-fastapi-loaded.json') ? json_decode((string) file_get_contents($runDir.'/http-guard-fastapi-loaded.json'), true) : null;
        $npm = $this->nodeCoverage($runDir);
        try {
            (new FixtureRuntime)->verifyPythonReport('fancy-http-guard-py', is_array($python) ? $python : null);
            $used = [
                ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'],
                ...UsedPackages::fromPythonReport(is_array($python) ? $python : null),
                ...UsedPackages::fromLabNpm((new FixtureRuntime)->npmBase('fancy-http-errors'), $npm['packages'], app(CandidateInstaller::class)->state()),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $count = count(HttpGuardScenarios::all());
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed over {$count} scenarios on both hosts: every guard and renderer verdict is the spec's, oversize bodies were refused with no body byte read and over-long ones with a bounded read, every error response is the schema's envelope with the response's own request id, no 5xx carried what the application raised, Laravel and FastAPI answered identically, and the npm normaliser turned every real response into the spec's sentence.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED,
            // the Python process's own module report and the npm tuples already
            // measured from the selected environment, never shared node_modules.
            'loaded' => $php['loaded'],
            'loaded_python' => is_array($python) ? $python : null,
            'loaded_npm' => $npm['packages'],
            'used_packages' => $used,
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'npm' => $npm, 'python' => $python, 'used' => $used],
            'candidate_versions' => array_map(static fn (array $v): ?string => isset($v['version']) ? (string) $v['version'] : null, (array) ($result['versions'] ?? [])),
            'scenarios' => $count,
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
     * Start both hosts, send every scenario to each, stop them, and run the
     * normaliser over what they sent. The capture HttpGuardChecks judges; also
     * written to the run directory as http-guard-result.json.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function capture(string $hostDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
    {
        $say ??= static fn (string $m) => null;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views', 'node-coverage'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['classes.log', 'host.sqlite', 'http-guard-laravel-events.log', 'http-guard-fastapi-events.log'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $doc = HttpGuardScenarios::load();
        $result = ['sabotage' => $sabotage, 'source' => $doc['source'], 'hosts' => [], 'normalised' => [], 'versions' => [], 'errors' => []];

        $jobs = [
            'laravel' => ['scenarios' => HttpGuardScenarios::path(), 'events' => $runDir.'/http-guard-laravel-events.log', 'storage' => $runDir.'/storage'],
            'fastapi' => ['scenarios' => HttpGuardScenarios::path(), 'events' => $runDir.'/http-guard-fastapi-events.log', 'loaded' => $runDir.'/http-guard-fastapi-loaded.json'],
        ];
        $processes = [];
        try {
            foreach ($jobs as $host => $job) {
                File::put($runDir."/http-guard-{$host}-job.json", json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $processes[$host] = $this->start($host, $hostDir, $runDir);
                $say("{$host} host on 127.0.0.1:{$processes[$host]['port']}");
                $result['hosts'][$host] = ['port' => $processes[$host]['port'], 'responses' => []];
            }
            foreach (HttpGuardScenarios::all() as $s) {
                foreach (array_keys($jobs) as $host) {
                    try {
                        $result['hosts'][$host]['responses'][$s['id']] = HttpGuardClient::send($processes[$host]['port'], $s, (int) $doc['chunk_bytes']);
                    } catch (RuntimeException $e) {
                        $result['errors'][] = "{$host} {$s['id']}: ".$e->getMessage();
                    }
                }
            }
        } catch (Throwable $e) {
            $result['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            foreach ($processes as $host => $p) {
                $this->stop($host, $p, $runDir);
            }
        }

        // ---- what each host's server measured, by scenario
        foreach (array_keys($jobs) as $host) {
            foreach (preg_split('/\R/', (string) @file_get_contents($jobs[$host]['events'])) ?: [] as $line) {
                $event = trim($line) === '' ? null : json_decode($line, true);
                if (! is_array($event)) {
                    continue;
                }
                if (($event['kind'] ?? null) === 'version') {
                    $result['versions'][$host] = $event;
                } elseif (($event['kind'] ?? null) === 'request' && isset($result['hosts'][$host]['responses'][$event['scenario'] ?? ''])) {
                    $result['hosts'][$host]['responses'][$event['scenario']]['app_read'] = $event['app_read'] ?? null;
                    $result['hosts'][$host]['responses'][$event['scenario']]['drained_after_response'] = $event['drained_after_response'] ?? null;
                    if (($event['error'] ?? null) !== null) {
                        $result['errors'][] = "{$host} {$event['scenario']}: the host's server raised {$event['error']}";
                    }
                }
            }
        }

        // ---- the normaliser, over the responses as sent
        $inputs = [];
        foreach ($result['hosts'] as $host => $h) {
            foreach ($h['responses'] as $id => $r) {
                $inputs[] = ['host' => $host, 'id' => $id, 'status' => $r['status'], 'headers' => (object) $r['headers'], 'body' => $r['body']];
            }
        }
        File::put($runDir.'/http-guard-normalise-in.json', json_encode(['responses' => $inputs], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $node = new Process((new FixtureRuntime)->node('fancy-http-errors', base_path('lanes/http-guard/normalise.mjs'), [$runDir.'/http-guard-normalise-in.json', $runDir.'/http-guard-normalise-out.json']),
            base_path(), KitProcessEnv::make($runDir.'/host.sqlite', ['NODE_V8_COVERAGE' => $runDir.'/node-coverage']), null, (int) config('lab.http_guard.timeout'));
        $node->run();
        File::put($runDir.'/http-guard-normalise.log', 'exit '.var_export($node->getExitCode(), true)."\n".$node->getOutput().$node->getErrorOutput());
        if (! $node->isSuccessful()) {
            $result['errors'][] = 'the normaliser exited '.$node->getExitCode();
        }
        $normalised = is_file($runDir.'/http-guard-normalise-out.json') ? json_decode((string) file_get_contents($runDir.'/http-guard-normalise-out.json'), true) : null;
        if (! is_array($normalised)) {
            $result['errors'][] = 'the normaliser wrote nothing (exit '.$node->getExitCode().'): '.substr($node->getErrorOutput(), -1000);
        } else {
            $result['normalised'] = (array) ($normalised['outputs'] ?? []);
            $result['versions']['npm'] = ['package' => $normalised['package'] ?? null, 'version' => $normalised['version'] ?? null];
            foreach ((array) ($normalised['errors'] ?? []) as $e) {
                $result['errors'][] = 'normaliser: '.$e;
            }
        }

        File::put($runDir.'/http-guard-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return $result;
    }

    /** @return array{process: Process, port: int} */
    private function start(string $host, string $hostDir, string $runDir): array
    {
        $job = $runDir."/http-guard-{$host}-job.json";
        if ($host === 'laravel') {
            $env = KitProcessEnv::make($runDir.'/host.sqlite', [
                'APP_ENV' => 'local', 'APP_DEBUG' => 'true', 'APP_URL' => 'http://127.0.0.1',
                'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
                'LOG_STACK' => 'single', 'LARAVEL_STORAGE_PATH' => $runDir.'/storage',
            ]);
            $command = [(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
                base_path('lanes/http-guard/laravel-host.php'), $job];
            $cwd = $hostDir;
        } else {
            $env = KitProcessEnv::make($runDir.'/host.sqlite', ['PYTHONDONTWRITEBYTECODE' => '1', 'PYTHONIOENCODING' => 'utf-8']);
            $command = [(new FixtureRuntime)->python('fancy-http-guard-py'), '-I', '-B', base_path('lanes/http-guard/python/host.py'), $job];
            $cwd = base_path();
        }

        $process = new Process($command, $cwd, $env, null, null);
        $process->start();
        $deadline = microtime(true) + 60;
        $out = '';
        while (microtime(true) < $deadline) {
            $out .= $process->getIncrementalOutput();
            if (preg_match('/\{"listening":\s*(\d+)\}/', $out, $m) === 1) {
                return ['process' => $process, 'port' => (int) $m[1]];
            }
            if (! $process->isRunning()) {
                break;
            }
            usleep(100_000);
        }
        $process->stop(3);
        File::put($runDir."/http-guard-{$host}.log", $process->getOutput().$process->getErrorOutput());

        throw new RuntimeException("The {$host} host did not start listening: ".substr($process->getErrorOutput(), -1500));
    }

    /** @param array{process: Process, port: int} $p */
    private function stop(string $host, array $p, string $runDir): void
    {
        $sock = @stream_socket_client('tcp://127.0.0.1:'.$p['port'], $errno, $errstr, 5);
        if ($sock !== false) {
            @fwrite($sock, "POST /__lab/stop HTTP/1.1\r\nhost: 127.0.0.1\r\ncontent-length: 0\r\nconnection: close\r\n\r\n");
            @fread($sock, 1024);
            fclose($sock);
        }
        $deadline = microtime(true) + 20;
        while ($p['process']->isRunning() && microtime(true) < $deadline) {
            usleep(100_000);
        }
        if ($p['process']->isRunning()) {
            $p['process']->stop(3);
        }
        File::put($runDir."/http-guard-{$host}.log", 'exit '.var_export($p['process']->getExitCode(), true)."\n".$p['process']->getOutput().$p['process']->getErrorOutput());
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';

        return CoverageConverter::run(new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out, (new FixtureRuntime)->npmBase('fancy-http-errors')], base_path(), null, null, 300), $out, 'normaliser');
    }
}
