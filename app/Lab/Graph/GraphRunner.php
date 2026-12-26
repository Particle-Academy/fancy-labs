<?php

declare(strict_types=1);

namespace App\Lab\Graph;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\BrowserLabel;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One lane of the `graph` benchmark: every built-in fancy-graph view, 2D and 3D,
 * in a real browser through the package's public API.
 *
 * 1. The fixture (GraphFixture) is a consumer's frontend: the packed fancy-graph
 *    candidate, fancy-3d-three at the version it is built against (or a
 *    verified selected adapter/core over the same retained peers), and the
 *    peers npm adds, built with Vite from lanes/graph/app.
 * 2. The driver (lanes/graph/driver.mjs) serves that build and drives each
 *    preset in the sidecar's headless browser: a real click to pick, the
 *    view's handle for focus, camera and positions, its data-fancy-graph*
 *    attributes and its canvas pixels for what a person sees.
 * 3. GraphChecks judges against lanes/graph/app/data.json and the package's
 *    documented contract; what the run used comes from browser coverage.
 *
 * Zero paid: no model is called.
 */
class GraphRunner
{
    public const REFERENCE = 'graph-v1';

    public const KIND = 'graph';

    public const HOST = 'graph.localhost';

    public const FILES = ['graph-job.json', 'graph-result.json', 'driver.log'];

    /** The graph is mandatory; selected core and adapter code must also execute. */
    public const MUST_LOAD = ['fancy-graph'];

    /** The npm packages the browser can credit: what the views import. */
    public const BROWSER_PACKAGES = ['@particle-academy/fancy-graph', '@particle-academy/fancy-3d-three', '@particle-academy/fancy-3d'];

    public function __construct(private readonly ?GraphFixture $fixture = null) {}

    /** @return list<string> */
    public static function mustLoad(bool $selectedAdapter, bool $selectedCore = false): array
    {
        return [...self::MUST_LOAD, ...($selectedAdapter ? [GraphAdapterCandidate::REPO] : []),
            ...($selectedCore ? [GraphCoreCandidate::REPO] : [])];
    }

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = GraphBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php',
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The graph runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the graph benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a graph lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('graph.fixture', ['message' => 'Preparing the fancy-graph fixture']);
            $fixture = ($this->fixture ?? new GraphFixture)->ensure(fn (string $m) => $log?->append('graph.fixture', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The graph fixture did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $stack += ['fixture' => $fixture['key']];
        $detail += ['project_dir' => (string) $fixture['dir'],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $fixture['candidate'],
                'adapter' => $fixture['adapter'] ?? null, 'core' => $fixture['core'] ?? null, 'three' => $fixture['three'] ?? null]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];
        ['driver' => $driver, 'timing' => $driven] = $this->execute((string) $fixture['dir'], $runDir);
        $timing += $driven;

        $judged = GraphChecks::evaluate($driver);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used: the packages whose code the browser ran, at the version installed
        $browser = array_values(array_intersect(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])), self::BROWSER_PACKAGES));
        $selectedAdapter = $fixture['adapter']['candidate'] ?? null;
        $selectedCore = $fixture['core']['candidate'] ?? null;
        try {
            // These identities prepared the immutable runtime. A later registry
            // swap cannot change which commit this execution measured.
            $captured = ['fancy-graph' => $fixture['candidate'] + ['ecosystem' => 'npm']];
            foreach ([GraphAdapterCandidate::class => $selectedAdapter, GraphCoreCandidate::class => $selectedCore] as $class => $entry) {
                if ($entry !== null) {
                    if (! is_array($entry)) {
                        throw new RuntimeException('The fixture has malformed selected graph peer metadata: '.$class::REPO);
                    }
                    $entry = $class::verify($entry);
                    $class::verifyInstalled((string) $fixture['dir'], $entry);
                    $captured[$class::REPO] = $entry;
                } elseif (array_key_exists($class::REPO, $fixture['candidates'] ?? [])) {
                    throw new RuntimeException('The graph fixture omitted its selected peer identity: '.$class::REPO);
                }
            }
            $used = UsedPackages::fromLabNpm((string) $fixture['dir'], $browser, $captured);
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        $hasSelectedAdapter = $selectedAdapter !== null;
        $hasSelectedCore = $selectedCore !== null;
        foreach (self::mustLoad($hasSelectedAdapter, $hasSelectedCore) as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed: fancy-graph listed exactly its four 2D and three 3D presets; every one rendered the data's 40 nodes and 45 links on its theme's background, each of the five types in its own colour; a real click picked and selected a node; a markup label stayed text; stepFocus walked the links in input order; neighbourhood mode labelled only the focus and its neighbours; orbit and zoom moved the camera by what was asked; each preset laid the graph out in its own shape; and both themes painted their documented backgrounds, with no page or console error.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'coverage' => ['browser' => $driver['coverage'] ?? null, 'used' => $used],
            'used_packages' => $used,
            'candidate_versions' => ['fancy-graph' => $driver['version'] ?? null, 'fancy-3d-three' => $fixture['adapter']['version'] ?? null,
                'fancy-3d' => array_column($used, 'version', 'repo')[GraphCoreCandidate::REPO] ?? null],
            'origin' => $driver['origin'] ?? null,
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
     * Drive the browser in a fresh run directory. No database: what a lane
     * needs from the lab is resolved by run().
     *
     * @return array{driver: array<string,mixed>, timing: array<string,float>}
     */
    public function execute(string $fixtureDir, string $runDir): array
    {
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/screenshots');
        $t = microtime(true);
        try {
            $driver = $this->drive($runDir, $fixtureDir);
        } catch (Throwable $e) {
            $driver = ['observations' => [], 'errors' => [$e::class.': '.$e->getMessage()]];
        }

        return ['driver' => $driver, 'timing' => ['browser_s' => round(microtime(true) - $t, 1)]];
    }

    /** @return array<string,mixed> */
    private function drive(string $runDir, string $fixtureDir): array
    {
        $job = [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'out' => $runDir,
            'host' => self::HOST,
            'package' => $fixtureDir.'/node_modules/@particle-academy/fancy-graph',
            'dist' => $fixtureDir.'/dist',
        ];
        File::put($runDir.'/graph-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/graph/driver.mjs'), $runDir.'/graph-job.json', $runDir.'/graph-result.json'],
            base_path(), KitProcessEnv::make($runDir.'/driver-unused.sqlite'), null, GraphPackages::config()['timeout']);
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/graph-result.json') ? json_decode((string) file_get_contents($runDir.'/graph-result.json'), true) : null;
        if (! is_array($result)) {
            return ['observations' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
