<?php

declare(strict_types=1);

namespace App\Lab\Pixel;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\BrowserLabel;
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
 * One lane of the `pixel` benchmark: the Fancy badge and beacon on a host page
 * in a real browser, and the detector a host verifies them with.
 *
 * 1. The fixture (PixelFixture) holds the packed fancy-pixel candidate, as a
 *    consumer's project installs it.
 * 2. The driver (lanes/pixel/driver.mjs) serves three host pages that embed
 *    the package's own global build, and a collector in place of the ingestion
 *    host, and drives them in the sidecar's headless browser.
 * 3. The host (PixelHost: a Composer project with the fancy-heuristics
 *    candidate) runs lanes/pixel/detect.php on what the browser rendered.
 * 4. PixelChecks judges; what the run used is derived from what LOADED: the
 *    host's PHP class log and the browser's V8 coverage.
 *
 * Zero paid: no model is called.
 */
class PixelRunner
{
    public const REFERENCE = 'pixel-v1';

    public const KIND = 'pixel';

    public const HOST = 'pixel.localhost';

    public const FILES = [
        'pixel-job.json', 'pixel-result.json', 'detect-job.json', 'detect-result.json', 'embed.html', 'driver.log', 'detect.log', 'classes.log',
        'coverage/fancy-pixel.global.min.js', 'coverage/fancy-pixel.global.min.js.map',
    ];

    public const MUST_LOAD = ['fancy-pixel', 'fancy-heuristics'];

    public function __construct(private readonly ?PixelHost $host = null, private readonly ?PixelFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = PixelBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php',
            'browser' => BrowserLabel::current()];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The pixel runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the pixel benchmark runs only its zero-paid scripted browser (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a pixel lane runs with --review-policy=checks, which calls no model.');
        }

        try {
            $log?->append('pixel.fixture', ['message' => 'Preparing the fancy-pixel fixture']);
            $fixture = ($this->fixture ?? new PixelFixture)->ensure(fn (string $m) => $log?->append('pixel.fixture', ['message' => $m]));
            $log?->append('pixel.host', ['message' => 'Preparing the Composer host']);
            $host = ($this->host ?? new PixelHost)->ensure(fn (string $m) => $log?->append('pixel.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The pixel fixture or host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $stack += ['host' => $host['key'], 'fixture' => $fixture['key']];
        $detail += ['project_dir' => (string) $host['dir'],
            'host' => ['key' => $host['key'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $fixture['candidate']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];
        ['driver' => $driver, 'detection' => $detection, 'timing' => $driven] = $this->execute((string) $fixture['dir'], (string) $host['dir'], $runDir);
        $timing += $driven;

        $judged = PixelChecks::evaluate($driver, $detection);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, each at the commit that ran
        $php = LoadedClasses::packages((string) $host['dir'], $runDir.'/classes.log');
        // Only fancy-pixel is credited from the browser. fancy-heuristics-js is
        // compiled INTO its bundle, at whatever version the candidate was built
        // with, so the copy npm put beside it in the fixture is not the code that
        // ran, and crediting it would name the wrong version.
        $browser = array_values(array_intersect(array_map('strval', (array) ($driver['coverage']['packages'] ?? [])), ['@particle-academy/fancy-pixel']));
        try {
            $used = [...UsedPackages::projectUsage((string) $host['dir'], $php['loaded'])['used'],
                ...UsedPackages::fromLabNpm((string) $fixture['dir'], $browser, app(CandidateInstaller::class)->state())];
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
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed: the script-tag embed mounted one floating badge in an open shadow root reading exactly \"Powered by Fancy\", with that accessible name in every style; the badge, mark and beacon styles rendered in their slots; the shown event fired once per pixel; the liveness beacon reached the collector as the frozen wire contract, first unconfirmed then visible; with consent the collector sent a view and the click, without it nothing reached /collect; a badge-only pixel sent nothing; and fancy-heuristics' detector accepted the current, the rendered and the legacy wordmark and rejected other Fancy brands.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'browser' => $driver['coverage'] ?? null, 'used' => $used],
            'used_packages' => $used,
            'bundled' => ['@particle-academy/fancy-heuristics-js' => 'compiled into the fancy-pixel bundle; not credited apart'],
            'candidate_versions' => ['fancy-pixel' => $driver['version'] ?? null, 'fancy-heuristics' => $detection['version'] ?? null],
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
     * Drive the browser, then the detector, in a fresh run directory. No
     * database: what a lane needs from the lab is resolved by run().
     *
     * @return array{driver: array<string,mixed>, detection: array<string,mixed>, timing: array<string,float>}
     */
    public function execute(string $fixtureDir, string $hostDir, string $runDir): array
    {
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/screenshots');
        File::ensureDirectoryExists($runDir.'/coverage');
        File::put($runDir.'/classes.log', '');
        $timing = [];

        $t = microtime(true);
        try {
            $driver = $this->drive($runDir, $fixtureDir);
        } catch (Throwable $e) {
            $driver = ['observations' => [], 'errors' => [$e::class.': '.$e->getMessage()]];
        }
        $timing['browser_s'] = round(microtime(true) - $t, 1);

        $t = microtime(true);
        try {
            $detection = $this->detect($runDir, $hostDir, $driver);
        } catch (Throwable $e) {
            $detection = ['errors' => [$e::class.': '.$e->getMessage()]];
        }
        $timing['php_s'] = round(microtime(true) - $t, 1);

        return ['driver' => $driver, 'detection' => $detection, 'timing' => $timing];
    }

    /** @return array<string,mixed> */
    private function drive(string $runDir, string $fixtureDir): array
    {
        $package = $fixtureDir.'/node_modules/@particle-academy/fancy-pixel';
        $job = [
            'playwright' => (string) config('lab.kit_site.playwright'),
            ...((string) config('lab.kit_site.channel') !== '' ? ['channel' => (string) config('lab.kit_site.channel')] : []),
            ...(config('lab.kit_site.executable') ? ['executablePath' => (string) config('lab.kit_site.executable')] : []),
            'out' => $runDir,
            'host' => self::HOST,
            'package' => $package,
            'bundle' => $package.'/'.PixelFixture::BUNDLE,
        ];
        File::put($runDir.'/pixel-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/pixel/driver.mjs'), $runDir.'/pixel-job.json', $runDir.'/pixel-result.json'],
            base_path(), KitProcessEnv::make($runDir.'/driver-unused.sqlite'), null, (int) config('lab.pixel.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/pixel-result.json') ? json_decode((string) file_get_contents($runDir.'/pixel-result.json'), true) : null;
        if (! is_array($result)) {
            return ['observations' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }

    /**
     * @param  array<string,mixed>  $driver
     * @return array<string,mixed>
     */
    private function detect(string $runDir, string $hostDir, array $driver): array
    {
        $env = KitProcessEnv::make($runDir.'/unused.sqlite', [
            'LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir)),
        ]);
        File::put($runDir.'/detect-job.json', json_encode([
            'host_dir' => $hostDir,
            'rendered_wordmark' => $driver['observations']['wordmark']['text'] ?? null,
            'page_html' => is_file($runDir.'/embed.html') ? $runDir.'/embed.html' : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
            base_path('lanes/pixel/detect.php'), $runDir.'/detect-job.json', $runDir.'/detect-result.json'], $hostDir, $env, null, 120);
        $process->run();
        File::put($runDir.'/detect.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/detect-result.json') ? json_decode((string) file_get_contents($runDir.'/detect-result.json'), true) : null;
        if (! is_array($result)) {
            return ['errors' => ['the detector wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the detector exited '.$process->getExitCode();
        }

        return $result;
    }
}
