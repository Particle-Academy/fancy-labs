<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\UsedPackages;
use App\Lab\Lanes\CoverageConverter;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use FancyCms\Document\PageDoc;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * One lane of the full-kit site benchmark (.ai/plans/lab-full-kit-site-benchmark.md).
 *
 * Phase 1 runs the ZERO-PAID reference lane only: the brief's committed
 * reference site (KitReferenceSites), served by the golden host with the whole
 * kit installed, inspected in one headless browser, judged by deterministic
 * checks. It calls no model, so it costs nothing and it is the lane that
 * certifies packages (owner, 2026-11-10, decision 1). A model lane is refused
 * here: charlotte composing kit sites is Phase 2.
 *
 * What the run LOADED becomes what it used: browser V8 coverage and SSR V8
 * coverage mapped through source maps, and the PHP class log, intersected with
 * the host's lockfiles (UsedPackages::projectUsage). A lockfile that disagrees
 * with the install fails the run closed.
 */
class KitSiteRunner
{
    public const REFERENCE = 'kit-v1';

    public function __construct(private readonly KitSiteHost $host = new KitSiteHost) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = KitBriefs::find((string) $test->slug);
        $stack = ['instrument' => 'kit-site', 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['acceptance_digest' => KitBriefs::acceptanceDigest($brief), 'brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);

        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The kit site runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: Phase 1 runs only the zero-paid reference lane (reference '.self::REFERENCE.'). A model lane is Phase 2 and needs the owner\'s approval of each paid session.');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a kit reference lane runs with --review-policy=checks, which calls no model.');
        }

        $site = KitReferenceSites::site($brief);
        foreach ([...array_column($site['pages'], 'doc'), $site['header'], $site['footer'], $site['notFound']] as $doc) {
            PageDoc::assert($doc, KitReferenceSites::nodeTypes());
        }

        // The golden host: built once per key. A build that fails is a
        // structural fail of this lane, with its log.
        try {
            $log?->append('kit.host', ['message' => 'Preparing the golden kit host']);
            $host = $this->host->ensure(fn (string $m) => $log?->append('kit.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The kit site host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack);
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit'], 'browser' => BrowserLabel::current(), 'axe' => '4.14.0'];
        $detail += ['project_dir' => $hostDir, 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']]];

        $runDir = $this->host->root().'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir);
        $server = new KitSiteServer($hostDir, $runDir);
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $inspection = null;
        $serverLog = null;
        $held = $this->host->hold($hostDir);

        try {
            $t = microtime(true);
            $origin = $server->start(array_diff_key($site, ['media' => true]), $site['media']);
            $timing['serve_s'] = round(microtime(true) - $t, 1);
            $log?->append('kit.served', ['origin' => $origin]);

            $t = microtime(true);
            $inspection = $this->inspect($origin, $hostDir, $runDir, $site, $brief, $server);
            $timing['inspect_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $inspection = ['errors' => [$e::class.': '.$e->getMessage()]];
        } finally {
            $serverLog = $server->stop();
            $this->host->release($held);
        }

        // Loaded: browser + SSR (npm), and the PHP class log (Composer).
        $ssr = $this->ssrCoverage($runDir);
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $npmLoaded = array_values(array_unique([...($inspection['coverage']['packages'] ?? []), ...$ssr['packages']]));
        sort($npmLoaded);
        $loaded = [...$npmLoaded, ...$php['loaded']];

        $failures = KitSiteVerdict::failures($inspection);
        if (($serverLog['ssr_exit'] ?? null) !== 0) {
            $failures[] = ['check' => 'ssr', 'page' => null, 'width' => null, 'detail' => 'the SSR process did not exit cleanly ('.var_export($serverLog['ssr_exit'] ?? null, true).'), so its coverage may be missing'];
        }

        try {
            $usage = UsedPackages::projectUsage($hostDir, $loaded);
        } catch (RuntimeException $e) {
            $usage = ['used' => [], 'installed_not_loaded' => []];
            $failures[] = ['check' => 'lockfile', 'page' => null, 'width' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }

        $docs = array_column($site['pages'], 'doc', 'route');
        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $structural = $failures === []
            ? Verdict::pass('Every page rendered, hydrated and passed the console, network, axe, contrast and keyboard checks at every width, and every acceptance item passed.')
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].'] '.($f['page'] ?? '').($f['width'] ? " @{$f['width']}" : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'loaded' => $loaded,
            'coverage' => [
                'npm_browser' => $inspection['coverage']['packages'] ?? [],
                'npm_ssr' => $ssr['packages'],
                'php' => $php['loaded'],
                'php_booted_only' => $php['booted_only'],
                'scripts' => ($inspection['coverage']['scripts'] ?? 0) + $ssr['scripts'],
                'unmapped' => [...($inspection['coverage']['unmapped'] ?? []), ...$ssr['unmapped']],
                'used' => $usage['used'],
                'installed_not_loaded' => $usage['installed_not_loaded'],
            ],
            'acceptance' => $inspection['acceptance'] ?? [],
            'failures' => $failures,
            'contrast_crosscheck' => $inspection === null ? [] : KitSiteVerdict::contrastDisagreements($inspection, $docs),
            'pages' => array_map(static fn (array $p): array => ['route' => $p['route'], 'width' => $p['width'], 'ms' => $p['ms'] ?? null, 'screenshot' => $p['screenshot'] ?? null,
                'readiness' => $p['checks']['render']['readiness'] ?? null], $inspection['pages'] ?? []),
            'readiness' => $inspection['readiness'] ?? [],
            'timing' => $timing + ['inspector_ms' => $inspection['timing']['total_ms'] ?? null],
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('kit.coverage', ['loaded' => $loaded, 'installed_not_loaded' => array_column($usage['installed_not_loaded'], 'name')]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack);
    }

    /** @return array<string,mixed> */
    private function inspect(string $origin, string $hostDir, string $runDir, array $site, array $brief, KitSiteServer $server): array
    {
        $acceptance = KitBriefs::acceptance($brief);
        $facts = [];
        foreach ($acceptance as $item) {
            if ($item['type'] === 'fact') {
                $facts[$item['page']][] = $item['text'];
            }
        }

        $job = [
            'origin' => $origin,
            'hostDir' => $hostDir,
            'playwright' => (string) config('lab.kit_site.playwright'),
            'channel' => config('lab.kit_site.executable') ? null : (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable') ?: null,
            'axe' => resource_path('kit-site/axe/axe.min.js'),
            'widths' => (array) config('lab.kit_site.widths'),
            'screenshots' => $runDir.'/screenshots',
            'pages' => array_map(static fn (array $p): array => ['route' => $p['route'], 'facts' => $facts[$p['route']] ?? [], 'islands' => KitReferenceSites::islands($p['doc'])], $site['pages']),
            'acceptance' => $acceptance,
            // Islands invisible on purpose, each with the rule it must prove.
            'hiddenIslands' => HiddenIslands::all(),
            'diagnostics' => (array) config('lab.kit_site.diagnostics'),
        ];
        File::put($runDir.'/inspect-job.json', json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/kit-site/inspect.mjs'), $runDir.'/inspect-job.json', $runDir.'/inspect-result.json'],
            base_path(), null, null, (int) config('lab.kit_site.inspect_timeout'));
        $server->run($process);
        File::put($runDir.'/inspect.log', $process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/inspect-result.json') ? json_decode((string) file_get_contents($runDir.'/inspect-result.json'), true) : null;
        if (! is_array($result)) {
            return ['errors' => ['the inspector wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the inspector exited '.$process->getExitCode();
        }

        return $result;
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function ssrCoverage(string $runDir): array
    {
        return self::nodeCoverage($runDir.'/ssr-coverage', $runDir.'/ssr-coverage.json', 'ssr');
    }

    /**
     * Which first-party packages a node process EXECUTED, from the directory
     * its NODE_V8_COVERAGE wrote on exit.
     *
     * @return array{packages: list<string>, scripts: int, unmapped: list<string>}
     */
    public static function nodeCoverage(string $dir, string $out, string $what): array
    {
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/kit-site/ssr-coverage.mjs'), $dir, $out], base_path(), null, null, 300);

        return CoverageConverter::run($process, $out, $what);
    }
}
