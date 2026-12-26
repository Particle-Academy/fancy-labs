<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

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
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The `connector-forward` benchmark: fancy-connector-core's forward parser,
 * used by an Inbox host in each of its two runtimes, over the same scenarios.
 *
 * 1. The PHP host (ConnectorForwardHost: the candidate tree through a Composer
 *    path repository, plus the PHP Inbox overlay) and the Node host
 *    (ConnectorForwardFixture: the npm package packed from the same tree, plus
 *    the Node Inbox overlay) are prepared. Neither touches the lab's own
 *    dependencies.
 * 2. lanes/connector-forward/drive.mjs runs every scenario through the Node
 *    Inbox (V8 coverage on), then lanes/connector-forward/drive.php through
 *    the PHP Inbox (the recording autoloader on). A driver that exits non-zero
 *    is a capture error even when it wrote plausible JSON.
 * 3. ConnectorForwardChecks judges the capture. What the run used is derived
 *    from what LOADED: the PHP class log and the Node coverage. BOTH packages
 *    must have loaded, each credited to the one repo at the candidate's commit.
 *
 * Zero paid: no model is called and nothing leaves the machine.
 */
class ConnectorForwardRunner
{
    public const REFERENCE = 'connector-forward-v1';

    public const KIND = 'connector-forward';

    public const SLUG = 'connector-core-forward-v1';

    /** Every file a lane writes into its run directory (raw coverage aside). */
    public const FILES = [
        'connector-forward-result.json', 'connector-forward-js-job.json', 'connector-forward-php-job.json',
        'connector-forward-js.json', 'connector-forward-php.json', 'connector-forward-js.log', 'connector-forward-php.log',
        'node-coverage.json', 'node-coverage.log', 'classes.log',
    ];

    /** The packages a run must load, as ecosystem:name, all from REPO. */
    public const MUST_LOAD = ['npm:'.ConnectorForwardPackages::NPM_NAME, 'packagist:'.ConnectorForwardPackages::COMPOSER_NAME];

    public function __construct(private readonly ?ConnectorForwardHost $host = null, private readonly ?ConnectorForwardFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = ConnectorForwardBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The connector-forward runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the connector-forward benchmark runs only its zero-paid scripted hosts (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a connector-forward lane runs with --review-policy=checks, which calls no model.');
        }

        $say = fn (string $m) => $log?->append('connector-forward.host', ['message' => $m]);
        try {
            $host = ($this->host ?? new ConnectorForwardHost)->ensure($say);
            $fixture = ($this->fixture ?? new ConnectorForwardFixture)->ensure($say);
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The connector-forward host or fixture did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $hostDir = (string) $host['dir'];
        $fixtureDir = (string) $fixture['dir'];
        $stack += ['host' => $host['key'], 'fixture' => $fixture['key']];
        $detail += ['project_dir' => $hostDir, 'fixture_dir' => $fixtureDir,
            'host' => ['key' => $host['key'], 'built_at' => $host['built_at'], 'candidates' => $host['candidates']],
            'fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidates' => $fixture['candidates']]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $timing = ['host_s' => round(microtime(true) - $t0, 1)];
        $t = microtime(true);
        $result = $this->capture($hostDir, $fixtureDir, $runDir, fn (string $m) => $log?->append('connector-forward.capture', ['message' => $m]));
        $timing['capture_s'] = round(microtime(true) - $t, 1);

        $judged = ConnectorForwardChecks::evaluate($result);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $npm = $this->nodeCoverage($runDir);
        try {
            $used = [...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'], ...self::npmUsed($fixtureDir, $npm['packages'], (array) $fixture['candidates'])];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::missingLoads($used, (string) ($host['candidates'][ConnectorForwardPackages::REPO]['commit'] ?? '')) as $missing) {
            $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => $missing];
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $count = count(ConnectorForwardScenarios::all());
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed over {$count} inbound messages on both Inbox hosts: every hand-forward from a user's alias recorded the client as the sender, every non-forward kept its envelope sender and invented nothing, no forward from an unknown sender was re-attributed, the TypeScript and PHP hosts stored the same record and parse for every message, every hostile input finished inside the bound, and both twins ran the same release.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED
            // (`loaded`, against `project_dir`), and the npm entries of
            // `used_packages`, credited from the benchmark's own fixture
            // (RunLaneJob::SELF_CREDITING_NPM), never the lab's node_modules.
            'loaded' => $php['loaded'],
            'coverage' => ['php' => $php['loaded'], 'php_booted_only' => $php['booted_only'], 'npm' => $npm, 'used' => $used],
            'used_packages' => $used,
            'candidate_versions' => ['js' => $result['twins']['js']['versions'] ?? [], 'php' => $result['twins']['php']['versions'] ?? []],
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
     * The npm entry for the packed candidate, through UsedPackages::fromLabNpm,
     * with the fixture's own record (commit and packed integrity) as the
     * candidate it must match: one repo, so the lab's candidate state holds
     * only the Composer record.
     *
     * @param  list<string>  $loaded
     * @param  array<string, array<string,mixed>>  $candidates  the fixture's `.fixture.json` candidates
     * @return list<array<string,mixed>>
     */
    public static function npmUsed(string $fixtureDir, array $loaded, array $candidates): array
    {
        $records = [];
        foreach ($candidates as $repo => $c) {
            $records[$repo] = ['ecosystem' => 'npm', 'name' => (string) ($c['name'] ?? ''), 'commit' => (string) ($c['commit'] ?? ''), 'integrity' => $c['integrity'] ?? null];
        }

        return UsedPackages::fromLabNpm($fixtureDir, $loaded, $records);
    }

    /**
     * What a run failed to load: each MUST_LOAD package, credited to the repo
     * at the candidate's commit.
     *
     * @param  list<array<string,mixed>>  $used
     * @return list<string>
     */
    public static function missingLoads(array $used, string $commit): array
    {
        $out = [];
        foreach (self::MUST_LOAD as $want) {
            [$ecosystem, $name] = explode(':', $want, 2);
            $hit = array_filter($used, static fn (array $u): bool => ($u['ecosystem'] ?? null) === $ecosystem && ($u['name'] ?? null) === $name);
            $entry = $hit === [] ? null : array_values($hit)[0];
            if ($entry === null) {
                $out[] = "the run did not load {$name} ({$ecosystem}), so it measured nothing about it";
            } elseif (($entry['repo'] ?? null) !== ConnectorForwardPackages::REPO || $commit === '' || ($entry['reference'] ?? null) !== strtolower($commit)) {
                $out[] = "{$name} ({$ecosystem}) loaded as ".($entry['repo'] ?? '?').' at '.($entry['reference'] ?? 'no commit').', not '.ConnectorForwardPackages::REPO." at the candidate's {$commit}";
            }
        }

        return $out;
    }

    /**
     * Drive both Inbox hosts through every scenario. The capture
     * ConnectorForwardChecks judges; also written to the run directory as
     * connector-forward-result.json. Each host's SQLite file is deleted after
     * its driver exits: the capture holds what it stored.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function capture(string $hostDir, string $fixtureDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
    {
        $say ??= static fn (string $m) => null;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/node-coverage');
        File::put($runDir.'/classes.log', '');
        $result = ['sabotage' => $sabotage, 'scenario_version' => ConnectorForwardScenarios::CURRENT, 'twins' => [], 'errors' => []];
        $timeout = (int) config('lab.connector_forward.timeout');

        try {
            foreach (['js', 'php'] as $twin) {
                $database = $runDir."/inbox-{$twin}.sqlite";
                $job = ['scenarios' => ConnectorForwardScenarios::path(), 'corpus' => ConnectorForwardScenarios::corpus(), 'database' => $database,
                    'out' => $runDir."/connector-forward-{$twin}.json"] + ($twin === 'js' ? ['fixture' => $fixtureDir] : ['host' => $hostDir]);
                File::put($runDir."/connector-forward-{$twin}-job.json", json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $process = $twin === 'js'
                    ? new Process([(string) config('lab.lanes.node'), base_path('lanes/connector-forward/drive.mjs'), $runDir.'/connector-forward-js-job.json'],
                        $fixtureDir, KitProcessEnv::make($runDir.'/unused.sqlite', ['NODE_V8_COVERAGE' => $runDir.'/node-coverage']), null, $timeout)
                    : new Process([(string) config('lab.kit_site.php'), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'),
                        base_path('lanes/connector-forward/drive.php'), $runDir.'/connector-forward-php-job.json'],
                        $hostDir, KitProcessEnv::make($runDir.'/unused.sqlite', ['LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir))]), null, $timeout);
                $say("driving the {$twin} Inbox host");
                try {
                    $process->run();
                } finally {
                    @unlink($database);
                }
                File::put($runDir."/connector-forward-{$twin}.log", 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
                if (! $process->isSuccessful()) {
                    $result['errors'][] = "the {$twin} driver failed (exit ".var_export($process->getExitCode(), true).'): '.substr($process->getErrorOutput() ?: $process->getOutput(), -1000);
                }
                $out = is_file($runDir."/connector-forward-{$twin}.json") ? json_decode((string) file_get_contents($runDir."/connector-forward-{$twin}.json"), true) : null;
                if (! is_array($out)) {
                    $result['errors'][] = "the {$twin} driver wrote nothing (exit ".var_export($process->getExitCode(), true).'): '.substr($process->getErrorOutput(), -1000);

                    continue;
                }
                $result['twins'][$twin] = $out;
            }
        } catch (Throwable $e) {
            $result['errors'][] = $e::class.': '.$e->getMessage();
        }

        File::put($runDir.'/connector-forward-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));

        return $result;
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out], base_path(), null, null, 300);

        return CoverageConverter::run($process, $out, 'driver');
    }
}
