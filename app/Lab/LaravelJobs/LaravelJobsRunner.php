<?php

declare(strict_types=1);

namespace App\Lab\LaravelJobs;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\SharedNpmCandidates;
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
 * One lane of the `laravel-jobs` benchmark: particle-academy/laravel-jobs in a
 * real host, and @particle-academy/job-board's JobsClient driven at it over HTTP.
 * Moved from laravel-jobs-reference (owner, 2026-11-19: "it should be a lab,
 * not a separate app"), so the checks run against the CANDIDATE before its tag
 * rather than against a release after the fact.
 *
 * 1. The host (SidecarHost::forLaravelJobs: the starter kit + the laravel-jobs
 *    candidate + the committed overlay lanes/laravel-jobs/host) is prepared.
 * 2. Its migrations and LiveServeSeeder run against a per-run SQLite file, and
 *    it is served on loopback by PHP's built-in server on the framework's own
 *    server.php, with the recording autoloader prepended.
 * 3. `/up` is asked (host-boots), and the seeded posting must be visible in
 *    `/api/jobs/postings` before any live check counts (`fixture_visible`).
 * 4. lanes/laravel-jobs/drive.mjs drives JobsClient and raw axios at it, with
 *    V8 coverage on, from job-board's own retained runtime (never the lab's
 *    node_modules).
 * 5. lanes/laravel-jobs/drive.php runs the in-process scenarios inside the host.
 * 6. LaravelJobsChecks judges the capture. What the run used is derived from
 *    what LOADED: the PHP class log and the Node coverage; both repos are
 *    required.
 *
 * ## Why PHP's server directly, not `php artisan serve`
 *
 * `artisan serve` forwards ONLY ServeCommand::$passthroughVariables to the
 * server it starts (APP_ENV, PATH and a few Herd/Xdebug ones) and unsets the
 * rest, so DB_* set in its environment is silently dropped and the server reads
 * the host's .env database instead. laravel-jobs-reference measured exactly
 * that: every request answered 200 from an empty database, and the failure read
 * like a bug in the package's visible() scope. It worked around it with an
 * `.env.liveserve` file; that would mean writing into a built host, which is
 * read-only and shared by runs. Starting `php -S` on the framework's server.php
 * (what `serve` itself runs) gives the server this process's environment,
 * KitProcessEnv's forced DB_* included, and lets the class recorder in. The
 * visibility check in step 3 stays anyway: it is the guard that catches a
 * server reading the wrong database, whatever the cause.
 *
 * Zero paid: no model is called and no provider key is read.
 */
class LaravelJobsRunner
{
    public const REFERENCE = 'laravel-jobs-v1';

    public const KIND = 'laravel-jobs';

    public const MUST_LOAD = ['laravel-jobs', 'job-board'];

    /** Every file a lane writes into its run directory (raw coverage and storage aside). */
    public const FILES = [
        'laravel-jobs-result.json', 'laravel-jobs-php-job.json', 'laravel-jobs-php.json', 'laravel-jobs-php.log',
        'laravel-jobs-js-job.json', 'laravel-jobs-js.json', 'laravel-jobs-js.log',
        'laravel-jobs-migrate.log', 'laravel-jobs-server.log', 'node-coverage.json', 'node-coverage.log', 'classes.log', 'host.sqlite',
    ];

    public function __construct(private readonly ?SidecarHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = LaravelJobsBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The laravel-jobs runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the laravel-jobs benchmark runs only its zero-paid scripted host and client (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a laravel-jobs lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('laravel-jobs.host', ['message' => 'Preparing the Laravel host']);
            $host = ($this->host ?? SidecarHost::forLaravelJobs())->ensure(fn (string $m) => $log?->append('laravel-jobs.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The laravel-jobs host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit']];
        $detail += ['project_dir' => $hostDir, 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'],
            'candidate' => $host['candidate'], 'overlay' => $host['overlay'] ?? null]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $t = microtime(true);
        try {
            $npmBase = (new FixtureRuntime)->npmBase('job-board');
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $result = $this->capture($hostDir, $runDir, fn (string $m) => $log?->append('laravel-jobs.capture', ['message' => $m]), 'none', $npmBase);
        $timing['capture_s'] = round(microtime(true) - $t, 1);

        $judged = LaravelJobsChecks::evaluate($result);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $npm = $this->nodeCoverage($runDir, $npmBase);
        try {
            $selection = JobBoardPeerRuntime::selection($npmBase);
            $used = [
                ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'],
                ...SharedNpmCandidates::usage($npmBase, $npm['packages'], app(CandidateInstaller::class)->state(), $selection['cores'], $selection['peer']),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'unknown' => false, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'unknown' => false, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $count = LaravelJobsScenarios::count();
        $evidence = array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60));
        $structural = match (true) {
            $failures === [] => Verdict::pass("All {$passed} checks passed over {$count} observations: the publish gate holds against a narrowed select, no anonymous caller became a candidate, events reach the employer and nobody else without contact details, a listener that throws did not destroy an application, resumes are served to the candidate and the employer only with a 404 for everyone else, the board lists what it should, and every JobsClient method reached a route the package serves."),
            LaravelJobsChecks::onlyUnknown($failures) => Verdict::unknown(count($failures).' check(s) could not be judged.', $evidence),
            default => Verdict::fail(count($failures).' check(s) failed.', $evidence),
        };

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED
            // (`loaded`, against `project_dir`), and the npm entries of
            // `used_packages`, measured from job-board's own retained runtime
            // (RunLaneJob::SELF_CREDITING_NPM), never the lab's node_modules.
            'loaded' => $php['loaded'],
            'loaded_npm' => $npm['packages'],
            'used_packages' => $used,
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'npm' => $npm, 'used' => $used],
            'candidate_versions' => [
                'laravel-jobs' => $result['inproc']['versions']['laravel-jobs']['changelog'] ?? null,
                'job-board' => $result['http']['version'] ?? null,
            ],
            'fixture_visible' => $result['fixture_visible'] ?? null,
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
     * Seed and serve the host, drive the client at it, run the in-process
     * scenarios. The capture LaravelJobsChecks judges; also written to the run
     * directory as laravel-jobs-result.json.
     *
     * @param  callable(string):void|null  $say
     * @param  string|null  $npmBase  the runtime job-board is imported from (FixtureRuntime::npmBase('job-board') when null)
     * @return array<string,mixed>
     */
    public function capture(string $hostDir, string $runDir, ?callable $say = null, string $sabotage = 'none', ?string $npmBase = null): array
    {
        $say ??= static fn (string $m) => null;
        $npmBase ??= (new FixtureRuntime)->npmBase('job-board');
        $timeout = (int) config('lab.laravel_jobs.timeout');
        $php = (string) config('lab.kit_site.php');
        File::deleteDirectory($runDir);
        foreach (['storage/app/private', 'storage/app/public', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views',
            'node-coverage'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $result = ['sabotage' => $sabotage, 'base' => null, 'fixture_visible' => null, 'fixture_body' => null, 'host_boots' => null, 'http' => [], 'inproc' => [], 'errors' => []];
        $recorder = ['LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir))];
        $prepend = ['-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php')];

        // ---- the live host: migrate and seed the run's own file, then serve it
        $port = self::freePort();
        $base = "http://127.0.0.1:{$port}";
        $result['base'] = $base;
        $liveEnv = KitProcessEnv::make($runDir.'/host.sqlite', [
            'APP_URL' => $base, 'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'SESSION_DRIVER' => 'array',
            // The flag whose old default WAS defect 2, set explicitly so the run
            // asserts the safe configuration rather than inheriting one.
            'LARAVEL_JOBS_ALLOW_INPUT_USER_ID' => 'false',
        ]);
        $server = null;
        try {
            $migrateLog = '';
            foreach ([['migrate', '--force', '--no-interaction'], ['db:seed', '--force', '--no-interaction', '--class=LiveServeSeeder']] as $args) {
                $p = new Process([$php, 'artisan', ...$args], $hostDir, $liveEnv, null, $timeout);
                $p->run();
                $migrateLog .= '### '.implode(' ', $args).' (exit '.var_export($p->getExitCode(), true).")\n".$p->getOutput().$p->getErrorOutput()."\n";
                if (! $p->isSuccessful()) {
                    File::put($runDir.'/laravel-jobs-migrate.log', $migrateLog);
                    throw new RuntimeException('artisan '.$args[0].' failed: '.substr($p->getErrorOutput() ?: $p->getOutput(), -800));
                }
            }
            File::put($runDir.'/laravel-jobs-migrate.log', $migrateLog);

            $server = new Process([$php, ...$prepend, '-S', "127.0.0.1:{$port}", '-t', $hostDir.'/public',
                // server.php serves getcwd(), so it runs from public/ as `serve` runs it.
                $hostDir.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], $hostDir.'/public', $liveEnv + $recorder, null, null);
            $server->start();
            $say("host on {$base}");
            $up = null;
            $deadline = microtime(true) + 60;
            while (microtime(true) < $deadline && $server->isRunning()) {
                $up = self::get($base.'/up');
                if ($up['status'] !== null) {
                    break;
                }
                usleep(200_000);
            }
            // The framework's own health answer ({"status":"up"} to a JSON
            // request), not merely a status: PHP's server answers 200 with a
            // fatal error's text when the application never boots.
            $result['host_boots'] = ['status' => $up['status'] ?? null, 'health_page' => (json_decode((string) ($up['body'] ?? ''), true)['status'] ?? null) === 'up'];
            if (($up['status'] ?? null) === null) {
                throw new RuntimeException('The host did not start answering on '.$base.': '.substr($server->getErrorOutput(), -1000));
            }

            // Visible over HTTP, or nothing the server says measures the package.
            $board = self::get($base.'/api/jobs/postings');
            $result['fixture_body'] = substr((string) $board['body'], 0, 2000);
            $result['fixture_visible'] = $board['status'] === 200 && str_contains((string) $board['body'], (string) LaravelJobsScenarios::load()['live']['published_slug']);

            $jsJob = ['base' => $base, 'scenarios' => LaravelJobsScenarios::path(), 'out' => $runDir.'/laravel-jobs-js.json'];
            File::put($runDir.'/laravel-jobs-js-job.json', json_encode($jsJob, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            // As FixtureRuntime::node(): bare imports resolve from the selected
            // runtime (job-board's retained one), never the lab's node_modules.
            $script = [base_path('lanes/laravel-jobs/drive.mjs'), $runDir.'/laravel-jobs-js-job.json'];
            $node = new Process([(string) config('lab.lanes.node'), ...($npmBase !== base_path() ? [base_path('lanes/node/fixture-entry.mjs'), $npmBase] : []), ...$script],
                base_path(), KitProcessEnv::make($runDir.'/unused.sqlite', ['NODE_V8_COVERAGE' => $runDir.'/node-coverage']), null, $timeout);
            $say('driving JobsClient');
            $node->run();
            File::put($runDir.'/laravel-jobs-js.log', 'exit '.var_export($node->getExitCode(), true)."\n".$node->getOutput().$node->getErrorOutput());
            if (! $node->isSuccessful()) {
                $result['errors'][] = 'the client leg failed (exit '.var_export($node->getExitCode(), true).'): '.substr($node->getErrorOutput() ?: $node->getOutput(), -1000);
            }
            $js = is_file($runDir.'/laravel-jobs-js.json') ? json_decode((string) file_get_contents($runDir.'/laravel-jobs-js.json'), true) : null;
            if (is_array($js)) {
                $result['http'] = $js;
            } else {
                $result['errors'][] = 'the client leg wrote nothing (exit '.var_export($node->getExitCode(), true).'): '.substr($node->getErrorOutput(), -1000);
            }
        } catch (Throwable $e) {
            $result['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            if ($server !== null) {
                $server->stop(3);
                File::put($runDir.'/laravel-jobs-server.log', 'exit '.var_export($server->getExitCode(), true)."\n".$server->getOutput().$server->getErrorOutput());
            }
        }

        // ---- the in-process scenarios, each on a fresh in-memory database
        $phpJob = ['scenarios' => LaravelJobsScenarios::path(), 'out' => $runDir.'/laravel-jobs-php.json'];
        File::put($runDir.'/laravel-jobs-php-job.json', json_encode($phpJob, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $drive = new Process([$php, ...$prepend, base_path('lanes/laravel-jobs/drive.php'), $runDir.'/laravel-jobs-php-job.json'], $hostDir,
            KitProcessEnv::make(':memory:', [
                'APP_URL' => 'http://localhost', 'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'SESSION_DRIVER' => 'array',
                'LARAVEL_JOBS_ALLOW_INPUT_USER_ID' => 'false',
            ] + $recorder), null, $timeout);
        $say('running the in-process scenarios');
        $drive->run();
        File::put($runDir.'/laravel-jobs-php.log', 'exit '.var_export($drive->getExitCode(), true)."\n".$drive->getOutput().$drive->getErrorOutput());
        if (! $drive->isSuccessful()) {
            $result['errors'][] = 'the in-process leg failed (exit '.var_export($drive->getExitCode(), true).'): '.substr($drive->getErrorOutput() ?: $drive->getOutput(), -1000);
        }
        $in = is_file($runDir.'/laravel-jobs-php.json') ? json_decode((string) file_get_contents($runDir.'/laravel-jobs-php.json'), true) : null;
        if (is_array($in)) {
            $result['inproc'] = $in;
        } else {
            $result['errors'][] = 'the in-process driver wrote nothing (exit '.var_export($drive->getExitCode(), true).'): '.substr($drive->getErrorOutput() ?: $drive->getOutput(), -1000);
        }

        File::put($runDir.'/laravel-jobs-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return $result;
    }

    /** @return array{status: ?int, body: ?string} */
    private static function get(string $url): array
    {
        $body = @file_get_contents($url, false, stream_context_create(['http' => ['method' => 'GET', 'timeout' => 10, 'ignore_errors' => true,
            'header' => "Accept: application/json\r\n"]]));
        $status = null;
        foreach (array_reverse($http_response_header ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
                break;
            }
        }

        return ['status' => $status, 'body' => $body === false ? null : $body];
    }

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            throw new RuntimeException("Cannot find a free loopback port: {$errstr}");
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir, string $npmBase): array
    {
        $out = $runDir.'/node-coverage.json';
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out, $npmBase], base_path(), null, null, 300);

        return CoverageConverter::run($process, $out, 'client leg');
    }
}
