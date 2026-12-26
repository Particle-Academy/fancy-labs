<?php

declare(strict_types=1);

namespace App\Lab\Map;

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

/**
 * One lane of the `map` benchmark: a consumer page using fancy-map with Leaflet
 * in a real headless browser, with every map tile drawn on loopback.
 *
 * MapFixture installs the candidate and builds the page, lanes/map/driver.mjs
 * uses it and records facts, MapChecks judges them. The package is credited only
 * when browser coverage saw it run from the candidate's own bytes.
 *
 * Zero paid: no model is called.
 */
class MapRunner
{
    public const KIND = 'map';

    public const REFERENCE = 'map-v1';

    public const FILES = ['map-job.json', 'map-result.json', 'driver.log'];

    public function __construct(private readonly ?MapFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $started = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The map runner needs its own lane.');
        }
        $brief = MapBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) $lane->builder, 'reference' => $lane->reference, 'runtime' => 'php', 'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug'], 'cost_usd' => 0];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$why), $detail, $stack, self::KIND);

        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('the map benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('a map lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $fixture = ($this->fixture ?? new MapFixture)->ensure(static fn (string $m) => $log?->append('map.fixture', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The map fixture did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse($e->getMessage());
        }

        $runDir = rtrim((string) config('lab.kit_site.root'), '/').'/runs/lane-'.$laneId;
        $driver = $this->drive($runDir, (string) $fixture['dir']);
        ['steps' => $steps, 'failures' => $failures, 'used' => $used] = $this->judge($driver, $fixture);
        $verdict = $failures === []
            ? Verdict::pass('All '.count($steps).' checks passed: fancy-map drew tiles and pins where they belong, followed the site\'s theme light and dark, kept to the consumer\'s camera, markers and selection, tracked a moving position, kept hostile text as text, left nothing behind on unmount, and rendered on the server.')
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].'] '.$f['detail'], $failures));

        $detail += ['project_dir' => (string) $fixture['dir'], 'run_dir' => $runDir,
            'fixture' => array_intersect_key($fixture, array_flip(['key', 'built_at', 'candidate', 'versions'])),
            'coverage' => ['browser' => $driver['coverage'] ?? null, 'used' => $used], 'used_packages' => $used,
            'candidate_versions' => [MapPackages::REPO => $driver['version'] ?? null, 'leaflet' => $driver['engine'] ?? null],
            'browser_version' => $driver['browser'] ?? null, 'origin' => $driver['origin'] ?? null,
            'steps' => $steps, 'failures' => $failures, 'timing' => ['total_s' => round(microtime(true) - $started, 1)]];
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'reasoning' => $verdict->reasoning, 'evidence' => $verdict->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $verdict->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $verdict, $detail, $stack + ['fixture' => $fixture['key']], self::KIND);
    }

    /**
     * The checks, and what the run may be credited with: fancy-map at the
     * candidate's commit, once its bytes are proven and its code was seen to run.
     *
     * @param  array<string,mixed>  $driver
     * @param  array<string,mixed>  $fixture
     * @return array{steps:list<array<string,mixed>>, failures:list<array<string,mixed>>, used:list<array<string,mixed>>}
     */
    public function judge(array $driver, array $fixture): array
    {
        ['steps' => $steps, 'failures' => $failures] = MapChecks::evaluate($driver);
        $used = [];
        try {
            MapFixture::verify($fixture);
            $used = UsedPackages::fromLabNpm((string) $fixture['dir'], array_intersect((array) ($driver['coverage']['packages'] ?? []), [MapPackages::NAME]),
                [MapPackages::REPO => $fixture['candidate']]);
            if (array_column($used, 'repo') !== [MapPackages::REPO] || $used[0]['reference'] !== $fixture['candidate']['commit']) {
                throw new RuntimeException('no fancy-map code was seen to run, so this run measured nothing about it.');
            }
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'provenance', 'step' => null, 'detail' => 'Nothing is credited: '.$e->getMessage()];
        }

        return ['steps' => $steps, 'failures' => $failures, 'used' => $used];
    }

    /** @return array<string,mixed> what the driver recorded, with any failure of the driver itself in `errors` */
    public function drive(string $runDir, string $fixtureDir): array
    {
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/screenshots');
        File::put($runDir.'/map-job.json', json_encode([
            'fixture' => $fixtureDir, 'out' => $runDir, 'node' => (string) config('lab.lanes.node'),
            'playwright' => (string) config('lab.kit_site.playwright'), 'channel' => (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable'), 'wait_ms' => (int) config('lab.map.wait_ms'),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/map/driver.mjs'), $runDir.'/map-job.json', $runDir.'/map-result.json'],
            base_path(), KitProcessEnv::make($runDir.'/unused.sqlite'), null, (int) config('lab.map.timeout'));
        $failed = null;
        try {
            $process->run();
        } catch (RuntimeException $e) {
            $failed = $e->getMessage();
        }
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/map-result.json') ? json_decode((string) file_get_contents($runDir.'/map-result.json'), true) : null;
        if (! is_array($result)) {
            $result = ['observations' => [], 'errors' => ['the driver wrote no result: '.substr($process->getErrorOutput(), -1500)]];
        }
        if ($failed !== null || ! $process->isSuccessful()) {
            $result['errors'][] = $failed ?? 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
