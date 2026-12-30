<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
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
 * One lane of a `laravel-host` benchmark: one PHP package (fancy-seo,
 * laravel-courses, fancy-mlm-php or fancy-live; LaravelHostPackages) in a REAL
 * Laravel host, built from the starter kit, the candidate and the half a
 * consumer of that package writes. The lane's reference names the package, so
 * every package is its own test and one package's defect never blocks
 * another's release (owner, 2026-11-19, q_cd142dc2).
 *
 * 1. The host (SidecarHost::forLaravelHost) is prepared.
 * 2. If the lane has an auxiliary server (lanes/laravel-host/<lane>/aux-server.php,
 *    fancy-live's fake Pusher HTTP API), it is served on loopback first and
 *    records every request it receives.
 * 3. The host's migrations and LiveServeSeeder run against a per-run SQLite
 *    file, and it is served by PHP's built-in server on the framework's own
 *    server.php (never `artisan serve`, which drops DB_*; see LaravelJobsRunner),
 *    with the recording autoloader prepended.
 * 4. `/up` must answer with the framework's health page (host-boots), and the
 *    seeded fixture must be visible at the script's `visible` path before any
 *    live check counts.
 * 5. lanes/laravel-host/<lane>/live.php drives the served host over HTTP, as a
 *    browser or a crawler would: cookies, CSRF, a real sign-in.
 * 6. lanes/laravel-host/<lane>/drive.php runs the in-process scenarios inside
 *    the host, each on a fresh migrated in-memory database.
 * 7. The package's checks judge the capture. What the run used is derived from
 *    the PHP classes that LOADED, and the package must be among them.
 *
 * Zero paid: no model is called and no provider key is read.
 */
class LaravelHostRunner
{
    public const KIND = 'laravel-host';

    /** Every file a lane writes into its run directory (storage and the aux log aside). */
    public const FILES = [
        'laravel-host-result.json', 'laravel-host-php-job.json', 'laravel-host-php.json', 'laravel-host-php.log',
        'laravel-host-live-job.json', 'laravel-host-live.json', 'laravel-host-live.log',
        'laravel-host-migrate.log', 'laravel-host-server.log', 'laravel-host-aux.log', 'laravel-host-aux-requests.log',
        'classes.log', 'host.sqlite',
        'teachers-job.json', 'teachers-exit.json',
    ];

    public function __construct(private readonly ?SidecarHost $host = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => (string) $test->slug];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The laravel-host runner needs its own lane.');
        }
        $repo = LaravelHostPackages::forReference(is_string($lane->reference ?? null) ? $lane->reference : null);
        if ($lane->builder !== 'reference' || $repo === null) {
            return $refuse('Refused: a laravel-host benchmark runs only its zero-paid scripted host (references '.implode(', ', LaravelHostPackages::references()).').');
        }
        if (LaravelHostPackages::forSlug((string) $test->slug) !== $repo) {
            return $refuse("Refused: the lane's reference {$lane->reference} certifies {$repo}, which is not what test {$test->slug} certifies.");
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a laravel-host lane runs with --review-policy=checks, which calls no model.');
        }
        $detail['package'] = $repo;

        try {
            $writer = $repo === 'laravel-courses' ? CoursesFinePrintCandidate::selected() : null;
            $coursesCandidates = $repo === 'laravel-courses' ? CoursesCandidates::selected() : [];
            $auditCandidate = $repo === 'fancy-audit-log' ? AuditLogCandidate::selected() : null;
            $teacherCandidate = $repo === TeachersAidChecks::REPO ? TeachersAidCandidate::selected() : null;
            $log?->append('laravel-host.host', ['message' => "Preparing the {$repo} host"]);
            $host = ($this->host ?? SidecarHost::forLaravelHost($repo))->ensure(fn (string $m) => $log?->append('laravel-host.host', ['message' => $m]));
            if ($teacherCandidate !== null) {
                TeachersAidCandidate::verifyHost($host['dir'], $teacherCandidate);
            }
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail("The {$repo} host did not build.", [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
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
        $result = $this->capture($repo, $hostDir, $runDir, fn (string $m) => $log?->append('laravel-host.capture', ['message' => $m]));
        $timing['capture_s'] = round(microtime(true) - $t, 1);

        /** @var class-string<PackageChecks> $checks */
        $checks = LaravelHostPackages::spec($repo)['checks'];
        $judged = $checks::evaluate($result);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $coverageVerified = true;
        try {
            $used = $repo === TeachersAidChecks::REPO
                ? TeachersAidUsage::collect(['run_dir' => $runDir, 'lane_id' => $laneId, 'project_dir' => $hostDir])
                : UsedPackages::projectUsage($hostDir, $php['loaded'])['used'];
        } catch (RuntimeException $e) {
            $coverageVerified = false;
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'unknown' => false, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        if (! in_array($repo, array_column($used, 'repo'), true)) {
            // Verified Teachers-aid receipts include method returns; empty credit then means failed checks.
            $reason = match (true) {
                ! $coverageVerified => "the run could not verify {$repo} coverage; no coverage credit was recorded",
                $repo === TeachersAidChecks::REPO => "the run loaded {$repo}, but its checks failed; no coverage credit was recorded",
                default => "the run did not load {$repo}, so it measured nothing about it",
            };
            $failures[] = ['check' => 'coverage', 'step' => null, 'unknown' => false, 'detail' => $reason];
        }
        if ($writer !== null) {
            try {
                CoursesFinePrintCandidate::verify($hostDir, $used, $writer);
            } catch (RuntimeException $e) {
                $used = array_values(array_filter($used, static fn (array $entry): bool => $entry['repo'] !== 'fine-print'));
                $failures[] = ['check' => 'candidate-identity', 'step' => null, 'unknown' => false, 'detail' => $e->getMessage()];
            }
        }

        if ($auditCandidate !== null) {
            try {
                AuditLogCandidate::verify($hostDir, $used, $auditCandidate);
            } catch (RuntimeException $e) {
                $used = array_values(array_filter($used, static fn (array $entry): bool => $entry['repo'] !== 'fancy-audit-log'));
                $failures[] = ['check' => 'candidate-identity', 'step' => null, 'unknown' => false, 'detail' => $e->getMessage()];
            }
        }
        if ($coursesCandidates !== []) {
            try {
                CoursesCandidates::verify($hostDir, $used, $coursesCandidates);
            } catch (RuntimeException $error) {
                $used = array_values(array_filter($used, static fn (array $entry): bool => ! isset($coursesCandidates[$entry['repo']])));
                $failures[] = ['check' => 'candidate-identity', 'step' => null, 'unknown' => false, 'detail' => $error->getMessage()];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $count = count(LaravelHostScenarios::inProcess($repo));
        $evidence = array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60));
        $structural = match (true) {
            $failures === [] => Verdict::pass("All {$passed} checks passed ({$count} in-process scenarios and the client leg): ".$checks::passSummary()),
            StepBook::onlyUnknown($failures) => Verdict::unknown(count($failures).' check(s) could not be judged.', $evidence),
            default => Verdict::fail(count($failures).' check(s) failed.', $evidence),
        };

        $detail += [
            'run_dir' => $runDir,
            'lane_id' => $laneId,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED
            // (`loaded`, against `project_dir`). No npm is loaded by these lanes.
            'loaded' => $php['loaded'],
            'used_packages' => $used,
            ...($repo === 'laravel-courses' ? ['selected_courses_candidates' => CoursesCandidates::fingerprint($coursesCandidates)] : []),
            ...($writer !== null ? ['selected_fine_print' => ['commit' => $writer['commit'], 'tree_sha256' => $writer['tree_sha256']]] : []),
            ...($auditCandidate !== null ? ['selected_candidate' => ['repo' => 'fancy-audit-log', 'commit' => $auditCandidate['commit'],
                'tree_sha256' => $auditCandidate['tree_sha256'], 'files' => count($auditCandidate['files'])]] : []),
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'used' => $used],
            'candidate_versions' => [$repo => $result['inproc']['versions'][$repo]['changelog'] ?? null],
            'fixture_visible' => $result['fixture_visible'] ?? null,
            'findings' => $result['live']['findings'] ?? [],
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
     * Seed and serve the host, drive it over HTTP, run the in-process
     * scenarios. The capture a package's checks judge; also written to the run
     * directory as laravel-host-result.json.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function capture(string $repo, string $hostDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
    {
        $say ??= static fn (string $m) => null;
        $doc = LaravelHostScenarios::load($repo);
        $lane = LaravelHostPackages::laneDir($repo);
        $timeout = (int) config('lab.laravel_host.timeout');
        $php = (string) config('lab.kit_site.php');
        if ($repo === TeachersAidChecks::REPO && file_exists($runDir)) {
            throw new RuntimeException('Teachers-aid refuses to replace an existing lane directory or its evidence.');
        }
        File::deleteDirectory($runDir);
        foreach (['storage/app/private', 'storage/app/public', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        if ($repo === TeachersAidChecks::REPO) {
            TeachersAidUsage::prepare($hostDir, $runDir);
        }
        $result = ['sabotage' => $sabotage, 'repo' => $repo, 'base' => null, 'aux' => null, 'fixture_visible' => null, 'fixture_body' => null,
            'host_boots' => null, 'live' => [], 'inproc' => [], 'errors' => []];
        if ($repo === 'fancy-x-files') {
            $result['matcher_budget_ms'] = (int) config('lab.laravel_host.matcher_budget_ms');
        }
        if ($repo === TeachersAidChecks::REPO) {
            $result['driver_exits'] = ['live' => null, 'inproc' => null];
        }
        $recorder = ['LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir))];
        $prepend = ['-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php')];

        $aux = null;
        $server = null;
        $auxLog = $runDir.'/laravel-host-aux-requests.log';
        // The in-process leg can throw too. Its retained exception can defer
        // Process destruction, so the auxiliary server needs explicit cleanup.
        try {
            try {
                // ---- the auxiliary server (fancy-live: a fake Pusher HTTP API)
                $auxUrl = '';
                if (LaravelHostScenarios::hasAux($repo)) {
                    $auxPort = self::freePort();
                    $auxUrl = "http://127.0.0.1:{$auxPort}";
                    File::put($auxLog, '');
                    $aux = new Process([$php, '-S', "127.0.0.1:{$auxPort}", $lane.'/aux-server.php'], $lane,
                        KitProcessEnv::make($runDir.'/unused.sqlite', ['LAB_AUX_LOG' => $auxLog]), null, null);
                    $aux->start();
                    $result['aux'] = $auxUrl;
                    $deadline = microtime(true) + 20;
                    while (microtime(true) < $deadline && $aux->isRunning() && self::get($auxUrl.'/__lab/health')['status'] === null) {
                        usleep(100_000);
                    }
                    if (self::get($auxUrl.'/__lab/health')['status'] !== 200) {
                        throw new RuntimeException('The auxiliary server did not start on '.$auxUrl.': '.substr($aux->getErrorOutput(), -800));
                    }
                    $say("auxiliary server on {$auxUrl}");
                }

                // ---- the live host: migrate and seed the run's own file, then serve it
                $port = self::freePort();
                $base = "http://127.0.0.1:{$port}";
                $result['base'] = $base;
                $hostEnv = self::env($doc, ['aux' => $auxUrl, 'storage' => $runDir.'/storage', 'base' => $base]);
                $liveEnv = KitProcessEnv::make($runDir.'/host.sqlite', ['APP_URL' => $base, 'LARAVEL_STORAGE_PATH' => $runDir.'/storage',
                    // The script, for the seeder's fixture constants.
                    'LAB_SCENARIOS' => LaravelHostScenarios::path($repo)] + $hostEnv);
                $migrateLog = '';
                foreach ([['migrate', '--force', '--no-interaction'], ['db:seed', '--force', '--no-interaction', '--class=LiveServeSeeder']] as $args) {
                    $p = new Process([$php, 'artisan', ...$args], $hostDir, $liveEnv, null, $timeout);
                    $p->run();
                    $migrateLog .= '### '.implode(' ', $args).' (exit '.var_export($p->getExitCode(), true).")\n".$p->getOutput().$p->getErrorOutput()."\n";
                    if (! $p->isSuccessful()) {
                        File::put($runDir.'/laravel-host-migrate.log', $migrateLog);
                        throw new RuntimeException('artisan '.$args[0].' failed: '.substr($p->getErrorOutput() ?: $p->getOutput(), -800));
                    }
                }
                File::put($runDir.'/laravel-host-migrate.log', $migrateLog);

                $server = new Process([$php, ...$prepend, '-S', "127.0.0.1:{$port}", '-t', $hostDir.'/public',
                    // server.php serves getcwd(), so it runs from public/ as `serve` runs it.
                    LaravelHostScenarios::router($repo, $hostDir)], $hostDir.'/public', $liveEnv + $recorder, null, null);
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
                $result['host_boots'] = ['status' => $up['status'] ?? null, 'health_page' => (json_decode((string) ($up['body'] ?? ''), true)['status'] ?? null) === 'up'];
                if (($up['status'] ?? null) === null) {
                    throw new RuntimeException('The host did not start answering on '.$base.': '.substr($server->getErrorOutput(), -1000));
                }

                // Visible over HTTP, or nothing the server says measures the package.
                $probe = self::get($base.$doc['visible']['path']);
                $result['fixture_body'] = substr((string) $probe['body'], 0, 2000);
                $result['fixture_visible'] = $probe['status'] === 200 && str_contains((string) $probe['body'], (string) $doc['visible']['contains']);

                // ---- the client leg
                $liveJob = ['base' => $base, 'aux' => $auxUrl, 'aux_log' => $auxLog, 'scenarios' => LaravelHostScenarios::path($repo), 'out' => $runDir.'/laravel-host-live.json',
                    'host_dir' => $hostDir, 'storage' => $runDir.'/storage'];
                File::put($runDir.'/laravel-host-live-job.json', json_encode($liveJob, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $client = new Process([$php, $lane.'/live.php', $runDir.'/laravel-host-live-job.json'], base_path(), KitProcessEnv::make($runDir.'/unused.sqlite'), null, $timeout);
                $say('driving the host over HTTP');
                $client->run();
                if ($repo === TeachersAidChecks::REPO) {
                    $result['driver_exits']['live'] = $client->getExitCode();
                }
                File::put($runDir.'/laravel-host-live.log', 'exit '.var_export($client->getExitCode(), true)."\n".$client->getOutput().$client->getErrorOutput());
                if (! $client->isSuccessful()) {
                    $result['errors'][] = 'the client leg failed (exit '.var_export($client->getExitCode(), true).'): '.substr($client->getErrorOutput() ?: $client->getOutput(), -1000);
                }
                $live = is_file($runDir.'/laravel-host-live.json') ? json_decode((string) file_get_contents($runDir.'/laravel-host-live.json'), true) : null;
                if (is_array($live)) {
                    $result['live'] = $live;
                } else {
                    $result['errors'][] = 'the client leg wrote nothing (exit '.var_export($client->getExitCode(), true).'): '.substr($client->getErrorOutput(), -1000);
                }
            } catch (Throwable $e) {
                $result['errors'][] = $e::class.': '.$e->getMessage();
            } finally {
                if ($server !== null) {
                    $server->stop(3);
                    File::put($runDir.'/laravel-host-server.log', 'exit '.var_export($server->getExitCode(), true)."\n".$server->getOutput().$server->getErrorOutput());
                }
            }

            // ---- the in-process scenarios, each on a fresh in-memory database
            // (the auxiliary server stays up: in-process scenarios may publish to it)
            $phpJob = ['scenarios' => LaravelHostScenarios::path($repo), 'out' => $runDir.'/laravel-host-php.json', 'repo' => $repo, 'aux' => $result['aux'], 'aux_log' => $auxLog,
                'storage' => $runDir.'/storage'];
            File::put($runDir.'/laravel-host-php-job.json', json_encode($phpJob, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $drive = new Process([$php, ...$prepend, $lane.'/drive.php', $runDir.'/laravel-host-php-job.json'], $hostDir,
                KitProcessEnv::make(':memory:', ['APP_URL' => 'http://localhost', 'LARAVEL_STORAGE_PATH' => $runDir.'/storage']
                    // `inproc_env` first: what only the in-process leg runs with
                    // (APP_ENV=testing, as the host's own feature tests would run).
                    + self::env($doc, ['aux' => (string) $result['aux'], 'storage' => $runDir.'/storage', 'base' => 'http://localhost'], 'inproc_env')
                    + self::env($doc, ['aux' => (string) $result['aux'], 'storage' => $runDir.'/storage', 'base' => 'http://localhost']) + $recorder), null, $timeout);
            $say('running the in-process scenarios');
            $drive->run();
            if ($repo === TeachersAidChecks::REPO) {
                $result['driver_exits']['inproc'] = $drive->getExitCode();
            }
            File::put($runDir.'/laravel-host-php.log', 'exit '.var_export($drive->getExitCode(), true)."\n".$drive->getOutput().$drive->getErrorOutput());
            if (! $drive->isSuccessful()) {
                $result['errors'][] = 'the in-process leg failed (exit '.var_export($drive->getExitCode(), true).'): '.substr($drive->getErrorOutput() ?: $drive->getOutput(), -1000);
            }
            $in = is_file($runDir.'/laravel-host-php.json') ? json_decode((string) file_get_contents($runDir.'/laravel-host-php.json'), true) : null;
            if (is_array($in)) {
                $result['inproc'] = $in;
            } else {
                $result['errors'][] = 'the in-process driver wrote nothing (exit '.var_export($drive->getExitCode(), true).'): '.substr($drive->getErrorOutput() ?: $drive->getOutput(), -1000);
            }

            if ($repo === TeachersAidChecks::REPO) {
                try {
                    $result = TeachersAidUsage::observe($runDir, $result);
                } catch (RuntimeException $error) {
                    $result['errors'][] = $error->getMessage();
                }
            }
            File::put($runDir.'/laravel-host-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            if ($repo === TeachersAidChecks::REPO) {
                TeachersAidUsage::seal($runDir, $result['driver_exits']);
            }

            return $result;
        } finally {
            if ($aux !== null && $aux->isStarted()) {
                $aux->stop(3);
                File::put($runDir.'/laravel-host-aux.log', 'exit '.var_export($aux->getExitCode(), true)."\n".$aux->getOutput().$aux->getErrorOutput());
            }
        }
    }

    /**
     * The script's `env`, with `{aux}`, `{storage}` and `{base}` filled in.
     *
     * @param  array<string,mixed>  $doc
     * @param  array<string,string>  $vars
     * @return array<string,string>
     */
    public static function env(array $doc, array $vars, string $section = 'env'): array
    {
        $out = [];
        foreach ((array) ($doc[$section] ?? []) as $key => $value) {
            $out[(string) $key] = strtr((string) $value, ['{aux}' => $vars['aux'] ?? '', '{storage}' => $vars['storage'] ?? '', '{base}' => $vars['base'] ?? '']);
        }

        return $out;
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
}
