<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use App\Lab\Certify\UsedPackages;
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
 * One lane of the `human-plus-copilot` benchmark
 * (.ai/plans/lab-full-kit-site-benchmark.md, section 6), first slice.
 *
 * The golden kit host serves a `-kit-v1` brief's reference site, exactly as a
 * kit site lane does. The lab's scripted MCP client (lanes/node/kit-site/
 * copilot.mjs) then hosts agent-integrations' OWN relay
 * (`@particle-academy/agent-integrations/relay-server`, from the host's
 * node_modules), opens the page in one headless browser with the relay named,
 * and drives the bridges the page mounts through it: the path an external
 * consumer agent takes to a page. Each step's result, the rendered page and the
 * AgentActivity stream are checked.
 *
 * Zero paid: no model is called, so this is a control that certifies packages,
 * like the kit reference lane. What it used is what it LOADED: browser V8
 * coverage of the page, the relay's node coverage, the SSR process's coverage
 * and the PHP class log, intersected with the host's lockfiles. Nothing is
 * declared, so agent-integrations is credited only because its code ran.
 */
class KitCopilotRunner
{
    public const REFERENCE = 'copilot-v1';

    public function __construct(private readonly KitSiteHost $host = new KitSiteHost) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = CopilotBriefs::find((string) $test->slug);
        $stack = ['instrument' => 'kit-copilot', 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug'], 'site' => $brief['site'], 'page' => $brief['page'], 'bridges' => $brief['bridges'],
            'steps_digest' => hash('sha256', json_encode($brief['steps'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))];
        $log?->append('brief', ['brief' => $test->brief]);

        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, 'kit-copilot');
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The copilot runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the copilot benchmark runs only its zero-paid scripted client (reference '.self::REFERENCE.'). A model copilot lane needs the owner\'s approval of each paid session.');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a copilot lane runs with --review-policy=checks, which calls no model.');
        }
        foreach ($brief['steps'] as $i => $step) {
            if (($errors = CopilotBriefs::stepErrors($step)) !== []) {
                return $refuse("Refused: step {$i} is malformed: ".implode(' ', $errors));
            }
        }

        $site = KitReferenceSites::site(KitBriefs::find((string) $brief['site']));
        foreach ([...array_column($site['pages'], 'doc'), $site['header'], $site['footer'], $site['notFound']] as $doc) {
            PageDoc::assert($doc, KitReferenceSites::nodeTypes());
        }

        try {
            $log?->append('kit.host', ['message' => 'Preparing the golden kit host']);
            $host = $this->host->ensure(fn (string $m) => $log?->append('kit.host', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The kit site host did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, 'kit-copilot');
        }
        $hostDir = (string) $host['dir'];
        $stack += ['host' => $host['key'], 'starter' => $host['starter_commit'], 'browser' => BrowserLabel::current()];
        $detail += ['project_dir' => $hostDir, 'host' => ['key' => $host['key'], 'starter_commit' => $host['starter_commit'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']]];

        $runDir = $this->host->root().'/runs/lane-'.$laneId;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/relay-coverage');
        $server = new KitSiteServer($hostDir, $runDir);
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $held = $this->host->hold($hostDir);
        $result = null;

        try {
            $t = microtime(true);
            $origin = $server->start(array_diff_key($site, ['media' => true]), $site['media']);
            $timing['serve_s'] = round(microtime(true) - $t, 1);
            $log?->append('kit.served', ['origin' => $origin]);

            $t = microtime(true);
            $result = $this->drive($origin, $hostDir, $runDir, $brief, $server);
            $timing['drive_s'] = round(microtime(true) - $t, 1);
        } catch (Throwable $e) {
            $result = ['errors' => [$e::class.': '.$e->getMessage()]];
        } finally {
            $serverLog = $server->stop();
            $this->host->release($held);
        }

        $ssr = KitSiteRunner::nodeCoverage($runDir.'/ssr-coverage', $runDir.'/ssr-coverage.json', 'ssr');
        $relay = KitSiteRunner::nodeCoverage($runDir.'/relay-coverage', $runDir.'/relay-coverage.json', 'relay');
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $npmLoaded = array_values(array_unique([...($result['coverage']['packages'] ?? []), ...$ssr['packages'], ...$relay['packages']]));
        sort($npmLoaded);
        $loaded = [...$npmLoaded, ...$php['loaded']];

        $failures = self::failures($result);
        if (($serverLog['ssr_exit'] ?? null) !== 0) {
            $failures[] = ['check' => 'ssr', 'step' => null, 'detail' => 'the SSR process did not exit cleanly ('.var_export($serverLog['ssr_exit'] ?? null, true).'), so its coverage may be missing'];
        }

        try {
            $usage = UsedPackages::projectUsage($hostDir, $loaded);
        } catch (RuntimeException $e) {
            $usage = ['used' => [], 'installed_not_loaded' => []];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($result['steps'] ?? [], static fn (array $s): bool => ($s['pass'] ?? false) === true));
        $structural = $failures === []
            ? Verdict::pass("The client connected through the relay and all {$passed} steps passed: every result, every rendered state and every AgentActivity expectation held, with no page error and no undeclared request.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'loaded' => $loaded,
            'coverage' => [
                'npm_browser' => $result['coverage']['packages'] ?? [],
                'npm_ssr' => $ssr['packages'],
                'npm_relay' => $relay['packages'],
                'php' => $php['loaded'],
                'php_booted_only' => $php['booted_only'],
                'scripts' => ($result['coverage']['scripts'] ?? 0) + $ssr['scripts'] + $relay['scripts'],
                'unmapped' => [...($result['coverage']['unmapped'] ?? []), ...$ssr['unmapped'], ...$relay['unmapped']],
                'used' => $usage['used'],
                'installed_not_loaded' => $usage['installed_not_loaded'],
            ],
            'steps' => $result['steps'] ?? [],
            'activity' => $result['activity'] ?? null,
            'failures' => $failures,
            'timing' => $timing + ['driver_ms' => $result['timing']['total_ms'] ?? null],
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('kit.coverage', ['loaded' => $loaded, 'installed_not_loaded' => array_column($usage['installed_not_loaded'], 'name')]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, 'kit-copilot');
    }

    /**
     * The failing checks of a driver result.
     *
     * @param  array<string,mixed>|null  $result
     * @return list<array{check:string, step:?int, detail:string}>
     */
    public static function failures(?array $result): array
    {
        $out = [];
        foreach ($result['errors'] ?? [] as $error) {
            $out[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }
        if ($result !== null && ($result['connected'] ?? false) !== true) {
            $out[] = ['check' => 'connect', 'step' => null, 'detail' => 'the page never opened its relay channel, so no step could run'.(isset($result['copilot']) ? ' (page reported: '.json_encode($result['copilot']).')' : '')];
        }
        foreach ($result['steps'] ?? [] as $i => $step) {
            if (($step['pass'] ?? false) !== true) {
                $out[] = ['check' => 'step', 'step' => $i, 'detail' => implode('; ', (array) ($step['problems'] ?? ['failed']))];
            }
        }
        $console = $result['console'] ?? [];
        foreach ($console['pageErrors'] ?? [] as $e) {
            $out[] = ['check' => 'console', 'step' => null, 'detail' => 'page error: '.$e];
        }
        foreach ($console['errors'] ?? [] as $e) {
            $out[] = ['check' => 'console', 'step' => null, 'detail' => 'console error: '.$e];
        }
        foreach ($console['failed'] ?? [] as $e) {
            $out[] = ['check' => 'network', 'step' => null, 'detail' => 'failed request: '.$e];
        }
        foreach ($console['offOrigin'] ?? [] as $e) {
            $out[] = ['check' => 'network', 'step' => null, 'detail' => 'undeclared off-origin request: '.$e];
        }

        return $out;
    }

    /** @return array<string,mixed> */
    private function drive(string $origin, string $hostDir, string $runDir, array $brief, KitSiteServer $server): array
    {
        $job = [
            'origin' => $origin,
            'hostDir' => $hostDir,
            'page' => $brief['page'],
            'bridges' => $brief['bridges'],
            'steps' => $brief['steps'],
            'playwright' => (string) config('lab.kit_site.playwright'),
            'channel' => config('lab.kit_site.executable') ? null : (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable') ?: null,
            'screenshots' => $runDir.'/screenshots',
        ];
        File::put($runDir.'/copilot-job.json', json_encode($job, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

        // The relay runs inside the driver; its coverage is the driver
        // process's, written on exit. The lab's own scripts are filtered out of
        // it (ssr-coverage.mjs), so only the relay's package can be credited.
        $env = ['NODE_V8_COVERAGE' => $runDir.'/relay-coverage'];
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/node/kit-site/copilot.mjs'), $runDir.'/copilot-job.json', $runDir.'/copilot-result.json'],
            base_path(), $env, null, (int) config('lab.kit_site.inspect_timeout'));
        $server->run($process);
        File::put($runDir.'/copilot.log', $process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/copilot-result.json') ? json_decode((string) file_get_contents($runDir.'/copilot-result.json'), true) : null;
        if (! is_array($result)) {
            return ['errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
