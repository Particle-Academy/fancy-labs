<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

use App\Lab\Certify\FixtureRuntime;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\KitSite\LoadedClasses;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Runs a `fun-lab` lane: ONE gamification season (FunLabChecks' header has it),
 * played three times, once through each of the three implementations, each on
 * a fresh SQLite database, each judged by the same FunLabChecks:
 *
 * - PHP: the laravel-fun-lab candidate in the starter kit (FunLabHost), the
 *   host's migrations, lanes/fun-lab/quest.php;
 * - Node: the fancy-fun-lab-js candidate, packed from its commit, in its own
 *   fixture (FunLabFixture), on its node:sqlite store, lanes/fun-lab/quest.mjs;
 * - Python: the fancy-fun-lab-py candidate, pip-installed from its commit into
 *   the lanes venv, on its sqlite3 store, lanes/fun-lab/quest.py.
 *
 * So the three are held to one use case, not only to the conformance tables.
 * Zero paid: no model, no browser. Each package is credited at the commit
 * that ran: PHP from the host's class log, Node from the fixture's read-back
 * integrity, Python from the distribution's PEP 610 record.
 */
class FunLabRunner
{
    public const REFERENCE = 'fun-lab-v1';

    public const KIND = 'fun-lab';

    public const RUNTIMES = ['php', 'node', 'python'];

    public const FILES = [
        'fun-lab-job.json', 'fun-lab-result.json', 'driver.log', 'classes.log', 'migrate.log', 'host.sqlite', 'storage/logs/laravel.log',
        'fun-lab-node-job.json', 'fun-lab-node-result.json', 'node-driver.log', 'node.sqlite',
        'fun-lab-python-job.json', 'fun-lab-python-result.json', 'python-driver.log', 'python.sqlite',
    ];

    public const MUST_LOAD = ['laravel-fun-lab', 'fancy-fun-lab-js', 'fancy-fun-lab-py'];

    public function __construct(private readonly ?FunLabHost $host = null, private readonly ?FunLabFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = FunLabBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The fun-lab runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the fun-lab benchmark runs only its zero-paid scripted season (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a fun-lab lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $python = self::pythonCandidate();
            $log?->append('fun-lab.host', ['message' => 'Preparing the Laravel host']);
            $host = ($this->host ?? new FunLabHost)->ensure(fn (string $m) => $log?->append('fun-lab.host', ['message' => $m]));
            $log?->append('fun-lab.fixture', ['message' => 'Preparing the Node fixture']);
            $fixture = ($this->fixture ?? new FunLabFixture)->ensure(fn (string $m) => $log?->append('fun-lab.fixture', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The fun-lab host or fixture did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $fixtureDir = (string) $fixture['dir'];
        $node = (array) $fixture['candidate'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit'], 'fixture' => $fixture['key']];
        $detail += ['project_dir' => $hostDir,
            'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $node],
            'python_candidate' => $python];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        foreach (['storage/app', 'storage/logs', 'storage/framework/cache/data', 'storage/framework/sessions', 'storage/framework/views'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['classes.log', 'host.sqlite'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $drivers = [];
        foreach (self::RUNTIMES as $runtime) {
            $t = microtime(true);
            try {
                $drivers[$runtime] = match ($runtime) {
                    'php' => $this->drivePhp($runDir, $hostDir),
                    'node' => $this->driveNode($runDir, $fixtureDir, $node),
                    'python' => $this->drivePython($runDir),
                };
            } catch (Throwable $e) {
                $drivers[$runtime] = ['observations' => [], 'errors' => [$e::class.': '.$e->getMessage()]];
            }
            $timing["{$runtime}_s"] = round(microtime(true) - $t, 1);
        }

        $steps = [];
        $failures = [];
        foreach (self::RUNTIMES as $i => $runtime) {
            $judged = FunLabChecks::evaluate($drivers[$runtime], $runtime, $i * count(FunLabChecks::STEPS));
            $steps = [...$steps, ...$judged['steps']];
            $failures = [...$failures, ...$judged['failures']];
        }

        // ---- what it used, each at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $pythonReport = is_array($drivers['python']['coverage'] ?? null) ? $drivers['python']['coverage'] : [];
        $used = [];
        try {
            $used = [...$used, ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used']];
        } catch (RuntimeException $e) {
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        try {
            $used = [...$used, ...FunLabFixture::credit($fixtureDir, $node, (string) ($drivers['node']['version'] ?? ''))];
        } catch (RuntimeException $e) {
            $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        try {
            (new FixtureRuntime)->verifyPythonReport('fancy-fun-lab-py', $pythonReport);
            $used = [...$used, ...self::creditPython($pythonReport, $python)];
        } catch (RuntimeException $e) {
            $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed, the same season through laravel-fun-lab in the starter kit, fancy-fun-lab on Node and fancy-fun-lab on Python: levels announced once and in order with their achievements, weighted group XP truncated per metric, a one-off prize given once, weekly boards on XP earned this week and the all-time board on lifetime XP, progress from the level floor and never negative, an opted-out player off the board, a period board refused with the event log off, and per-player analytics counting that player only.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED,
            // the Node twin at its packed commit, the Python twin's PEP 610 record.
            'loaded' => $php['loaded'],
            'loaded_python' => $pythonReport,
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'python' => $pythonReport, 'used' => $used],
            'used_packages' => $used,
            'candidate_versions' => array_map(static fn (array $d): ?string => isset($d['version']) ? (string) $d['version'] : null, $drivers),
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
     * The fancy-fun-lab-py candidate `lab:install-candidate` put in the lanes venv.
     *
     * @return array{name:string, commit:string, version:?string}
     */
    public static function pythonCandidate(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state['fancy-fun-lab-py'] ?? null;
        if (! is_array($c) || ($c['ecosystem'] ?? null) !== 'pypi' || ! is_string($c['commit'] ?? null)) {
            throw new RuntimeException('No fancy-fun-lab-py candidate is installed: run `php artisan lab:install-candidate fancy-fun-lab-py <sha>`.');
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    /**
     * The Python twin, credited at the commit its PEP 610 record names, and only
     * when that is the candidate the lab installed.
     *
     * @param  array{distributions: list<array<string,mixed>>}  $report
     * @param  array{name:string, commit:string, version:?string}  $candidate
     * @return list<array<string,mixed>>
     */
    public static function creditPython(array $report, array $candidate): array
    {
        foreach (UsedPackages::fromPythonReport($report) as $entry) {
            if (($entry['repo'] ?? null) === 'fancy-fun-lab-py' && strtolower((string) ($entry['reference'] ?? '')) === $candidate['commit']
                && (! is_string($candidate['version'] ?? null) || $entry['version'] === $candidate['version'])) {
                return [$entry];
            }
        }

        return [];
    }

    /**
     * The environment the Node and Python twin drivers run in: KitProcessEnv's
     * scrub, so the candidates' code sees only what a process needs to start
     * (PATH, temp dirs and the like) and NOTHING of the queue worker's own
     * environment: no provider key, no token, no signing key. Every other name
     * is cleared (false). A null env would hand them everything.
     *
     * @return array<string, string|false>
     */
    public static function twinEnv(string $runDir): array
    {
        return KitProcessEnv::make($runDir.'/twin-unused.sqlite');
    }

    /** @return array<string, string|false> */
    private function env(string $runDir, string $hostDir): array
    {
        return KitProcessEnv::make($runDir.'/host.sqlite', [
            'LARAVEL_STORAGE_PATH' => $runDir.'/storage', 'LOG_STACK' => 'single',
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
    }

    /** @return array<string,mixed> */
    private function drivePhp(string $runDir, string $hostDir): array
    {
        $env = $this->env($runDir, $hostDir);
        $migrate = new Process([(string) config('lab.kit_site.php'), 'artisan', 'migrate', '--force', '--no-interaction'], $hostDir, $env, null, 300);
        $migrate->run();
        File::put($runDir.'/migrate.log', 'exit '.var_export($migrate->getExitCode(), true)."\n".$migrate->getOutput().$migrate->getErrorOutput());
        if (! $migrate->isSuccessful()) {
            throw new RuntimeException('Migrating the host database failed: '.substr($migrate->getErrorOutput().$migrate->getOutput(), -1000));
        }

        return $this->drive($runDir, 'fun-lab-job.json', 'fun-lab-result.json', 'driver.log', ['host_dir' => $hostDir],
            [(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), base_path('lanes/fun-lab/quest.php')], $hostDir, $env);
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @return array<string,mixed>
     */
    private function driveNode(string $runDir, string $fixtureDir, array $candidate): array
    {
        return $this->drive($runDir, 'fun-lab-node-job.json', 'fun-lab-node-result.json', 'node-driver.log',
            ['fixture_dir' => $fixtureDir, 'database' => $runDir.'/node.sqlite', 'commit' => $candidate['commit']],
            [(string) config('lab.lanes.node'), base_path('lanes/fun-lab/quest.mjs')], $fixtureDir, self::twinEnv($runDir));
    }

    /** @return array<string,mixed> */
    private function drivePython(string $runDir): array
    {
        return $this->drive($runDir, 'fun-lab-python-job.json', 'fun-lab-python-result.json', 'python-driver.log',
            ['database' => $runDir.'/python.sqlite'],
            [(new FixtureRuntime)->python('fancy-fun-lab-py'), '-I', '-B', base_path('lanes/fun-lab/quest.py')], base_path(), self::twinEnv($runDir));
    }

    /**
     * @param  array<string,mixed>  $job
     * @param  list<string>  $command
     * @param  array<string, string|false>|null  $env
     * @return array<string,mixed>
     */
    private function drive(string $runDir, string $jobFile, string $resultFile, string $logFile, array $job, array $command, string $cwd, ?array $env): array
    {
        File::put($runDir.'/'.$jobFile, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([...$command, $runDir.'/'.$jobFile, $runDir.'/'.$resultFile], $cwd, $env ?? self::twinEnv($runDir), null, (int) config('lab.fun_lab.timeout'));
        $process->run();
        File::put($runDir.'/'.$logFile, 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/'.$resultFile) ? json_decode((string) file_get_contents($runDir.'/'.$resultFile), true) : null;
        if (! is_array($result)) {
            return ['observations' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
