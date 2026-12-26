<?php

declare(strict_types=1);

namespace App\Lab\Cli;

use App\Lab\Certify\UsedPackages;
use App\Lab\KitSite\KitHostBuildFailed;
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
 * One lane of the `cli` benchmark: fancy-cli doing what it exists for, vendoring
 * Fancy source into a consumer's project.
 *
 * 1. The fixture project (CliFixture) holds the fancy-cli candidate, installed
 *    from the tarball packed from its commit.
 * 2. The driver (lanes/cli/driver.mjs) serves the committed registry snapshot
 *    (lanes/cli/registry) on loopback, and runs that CLI in a scratch Vite +
 *    React project under the lab's root: init, five adds, a re-run, an
 *    --overwrite, an unknown slug, then a Vite build of what was vendored.
 * 3. CliChecks judges. What the run used is the CLI it RAN: credited only when
 *    the version it printed is the installed tarball's and that tarball's
 *    integrity is the one packed from the commit (credit()).
 *
 * Zero paid: no model is called and nothing leaves the machine (the update
 * check is off; every add is --no-install). The run directory lives beside the
 * kit runs, so the run page lists it (KitRunArtifacts); the scratch app is kept
 * under the cli root, one per lane, for whoever wants to look at it.
 */
class CliRunner
{
    public const REFERENCE = 'cli-v1';

    public const KIND = 'cli';

    /** Every file a lane writes into its run directory. */
    public const FILES = ['cli-job.json', 'cli-result.json', 'driver.log'];

    /** Strings the build step must find in the bundle: one per vendored component, and the node's kind id. */
    public const BUNDLE_MARKERS = ['SkipLink', 'Select', 'Button', 'ChannelGuide', '@particle-academy/ui_effect'];

    public function __construct(private readonly ?CliFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = CliBriefs::find((string) $test->slug);
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php',
            'registry' => 'lanes/cli/registry'];
        $detail = ['brief' => $brief['slug']];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The cli runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the cli benchmark runs only its zero-paid scripted CLI (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a cli lane runs with --review-policy=checks, which calls no model.');
        }

        $fixtureBuilder = $this->fixture ?? new CliFixture;
        try {
            $log?->append('cli.fixture', ['message' => 'Preparing the fixture project']);
            $fixture = $fixtureBuilder->ensure(fn (string $m) => $log?->append('cli.fixture', ['message' => $m]));
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail('The cli fixture did not build.', [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        } catch (RuntimeException $e) {
            return $refuse('Refused: '.$e->getMessage());
        }
        $fixtureDir = (string) $fixture['dir'];
        $candidate = (array) $fixture['candidate'];
        $stack += ['fixture' => $fixture['key']];
        $detail += ['fixture' => ['key' => $fixture['key'], 'built_at' => $fixture['built_at'], 'candidate' => $candidate]];

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $appDir = rtrim((string) config('lab.cli.root'), '/\\').'/apps/lane-'.$laneId;
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir);
        $timing = ['prepare_s' => round(microtime(true) - $t0, 1)];

        $job = [
            'node' => (string) config('lab.lanes.node'),
            'cli' => $fixtureDir.'/node_modules/'.$candidate['name'].'/dist/index.js',
            'expected_version' => $candidate['version'],
            'registry_dir' => base_path('lanes/cli/registry'),
            'app_dir' => $appDir,
            'app_template' => base_path('lanes/cli/app'),
            'vite' => base_path('node_modules/vite/bin/vite.js'),
            'vite_config' => base_path('lanes/cli/vite.config.mjs'),
            'bundle_markers' => self::BUNDLE_MARKERS,
        ];
        $t = microtime(true);
        try {
            $driver = $this->drive($runDir, $job);
        } catch (Throwable $e) {
            $driver = ['steps' => [], 'errors' => [$e::class.': '.$e->getMessage()]];
        }
        $timing['drive_s'] = round(microtime(true) - $t, 1);

        $judged = CliChecks::evaluate($driver);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        try {
            $used = self::credit($fixtureDir, $candidate, (string) ($driver['version']['value'] ?? ''));
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed: fancy-cli {$candidate['version']} named the Fancy Dev Kit, initialised a Vite + React project, vendored a simple component, shared lib files, npm dependencies, a media Channel component and a flow node with the right files and counts, kept a local edit, restored it with --overwrite, refused an unknown slug cleanly, and the project built.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            'app_dir' => $appDir,
            'coverage' => ['used' => $used],
            // Read by RunLaneJob::used(): the CLI this lane ran, at its packed commit.
            'used_packages' => $used,
            'steps' => $steps,
            'failures' => $failures,
            'served' => count((array) ($driver['served'] ?? [])),
            'timing' => $timing,
            'cost_usd' => 0,
        ];

        $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
        $log?->append('verdict', ['structural' => ['outcome' => $structural->outcome->value], 'control' => true]);

        return new KitSiteReport($test, $structural, $detail, $stack, self::KIND);
    }

    /**
     * The fancy-cli a lane RAN, as a `used` entry: credited to the repo its
     * manifest names, at the commit its tarball was packed from. Refused when
     * the version the CLI printed is not the installed one, or the installed
     * tarball is not the packed one: either way the run measured code nothing
     * describes.
     *
     * @param  array{name:string, commit:string, integrity:string, version:?string}  $candidate
     * @return list<array{repo:string, name:string, ecosystem:string, version:?string, reference:?string}>
     */
    public static function credit(string $fixtureDir, array $candidate, string $ranVersion): array
    {
        $name = (string) $candidate['name'];
        $record = json_decode((string) @file_get_contents($fixtureDir.'/package-lock.json'), true)['packages']['node_modules/'.$name] ?? null;
        $manifest = json_decode((string) @file_get_contents($fixtureDir.'/node_modules/'.$name.'/package.json'), true);
        if (! is_array($record) || ! is_array($manifest)) {
            throw new RuntimeException("{$name} ran, but the fixture's lockfile or node_modules does not hold it.");
        }
        if (($record['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException("{$name} is installed, but its integrity is not the one packed from commit {$candidate['commit']}.");
        }
        $version = (string) ($manifest['version'] ?? '');
        if ($version !== (string) ($record['version'] ?? '') || $ranVersion !== $version) {
            throw new RuntimeException("the CLI that ran printed {$ranVersion}, but the fixture installed {$name} {$version}.");
        }
        $repository = $manifest['repository'] ?? null;
        $url = is_array($repository) ? (string) ($repository['url'] ?? '') : (string) $repository;

        return [[
            'repo' => UsedPackages::repoFor($name, 'npm', $url),
            'name' => $name,
            'ecosystem' => 'npm',
            'version' => $version,
            'reference' => strtolower((string) $candidate['commit']),
        ]];
    }

    /** @param array<string,mixed> $job
     * @return array<string,mixed> */
    private function drive(string $runDir, array $job): array
    {
        File::put($runDir.'/cli-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/cli/driver.mjs'), $runDir.'/cli-job.json', $runDir.'/cli-result.json'],
            base_path(), null, null, (int) config('lab.cli.timeout'));
        $process->run();
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $result = is_file($runDir.'/cli-result.json') ? json_decode((string) file_get_contents($runDir.'/cli-result.json'), true) : null;
        if (! is_array($result)) {
            return ['steps' => [], 'errors' => ['the driver wrote no result (exit '.$process->getExitCode().'): '.substr($process->getErrorOutput().$process->getOutput(), -1500)]];
        }
        if (! $process->isSuccessful()) {
            $result['errors'][] = 'the driver exited '.$process->getExitCode();
        }

        return $result;
    }
}
