<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use App\Lab\Certify\CandidateInstaller;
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
 * One lane of the `git-adapter` benchmark: one provider's fancy-git adapter
 * twins (TypeScript and PHP) driven through the same scenarios against the
 * lab's own fake provider server.
 *
 * 1. The provider's Composer host (GitAdapterHost: the PHP adapter candidate)
 *    and Node fixture (GitAdapterFixture: the packed TypeScript adapter
 *    candidate) are prepared. Neither touches the lab's own dependencies.
 * 2. A throwaway certificate is made, and lanes/git-adapter/fake-provider.mjs
 *    starts on loopback over TLS, answering each scenario from its routes in
 *    lanes/git-adapter/scenarios.json and logging every request it receives.
 * 3. lanes/git-adapter/drive.mjs runs every scenario through the TypeScript
 *    twin (V8 coverage on), then lanes/git-adapter/drive.php through the PHP
 *    twin (the recording autoloader on). Each trusts the certificate the way a
 *    consumer's runtime would: NODE_EXTRA_CA_CERTS, and php.ini's curl.cainfo.
 * 4. GitAdapterChecks judges the capture. What the run used is derived from
 *    what LOADED: the PHP class log and the Node coverage. Both adapter repos
 *    are required; the core contracts are credited when they ran.
 *
 * Zero paid: no model is called, and no real provider is contacted. The token
 * the twins send is a fixed fake; provider keys play no part.
 */
class GitAdapterRunner
{
    public const REFERENCE = 'git-adapter-v1';

    public const KIND = 'git-adapter';

    /** Every file a lane writes into its run directory (raw coverage aside). */
    public const FILES = [
        'git-adapter-result.json', 'git-adapter-server-job.json', 'git-adapter-js-job.json', 'git-adapter-php-job.json',
        'git-adapter-js.json', 'git-adapter-php.json', 'git-adapter-requests.log', 'git-adapter-server.log',
        'git-adapter-js.log', 'git-adapter-php.log', 'tls/cert.pem', 'tls/key.pem', 'node-coverage.json', 'node-coverage.log', 'classes.log',
    ];

    public function __construct(private readonly ?GitAdapterHost $host = null, private readonly ?GitAdapterFixture $fixture = null) {}

    /** The repos a provider's run must load, or it measured nothing about them. */
    public static function mustLoad(string $provider): array
    {
        return [GitAdapterPackages::adapter($provider, 'fixture'), GitAdapterPackages::adapter($provider, 'host')];
    }

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $t0 = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $brief = GitAdapterBriefs::find((string) $test->slug);
        $provider = $brief['provider'];
        $stack = ['instrument' => self::KIND, 'builder' => (string) ($lane->builder ?? ''), 'reference' => $lane->reference ?? null, 'runtime' => 'php', 'provider' => $provider];
        $detail = ['brief' => $brief['slug'], 'provider' => $provider];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown($why), $detail, $stack, self::KIND);

        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The git-adapter runner needs its own lane.');
        }
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('Refused: the git-adapter benchmark runs only its zero-paid scripted twins (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('Refused: a git-adapter lane runs with --review-policy=checks, which calls no model.');
        }

        $say = fn (string $m) => $log?->append('git-adapter.host', ['message' => $m]);
        try {
            $host = ($this->host ?? new GitAdapterHost($provider))->ensure($say);
            $fixture = ($this->fixture ?? new GitAdapterFixture($provider))->ensure($say);
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail("The git-adapter {$provider} host or fixture did not build.", [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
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
        $result = $this->capture($provider, $hostDir, $fixtureDir, $runDir, fn (string $m) => $log?->append('git-adapter.capture', ['message' => $m]));
        $timing['capture_s'] = round(microtime(true) - $t, 1);

        $judged = GitAdapterChecks::evaluate($result, $provider);
        $steps = $judged['steps'];
        $failures = $judged['failures'];

        // ---- what it used, at the commit that ran
        $php = LoadedClasses::packages($hostDir, $runDir.'/classes.log');
        $npm = $this->nodeCoverage($runDir);
        try {
            $used = [
                ...UsedPackages::projectUsage($hostDir, $php['loaded'])['used'],
                ...UsedPackages::fromLabNpm($fixtureDir, $npm['packages'], app(CandidateInstaller::class)->state()),
            ];
        } catch (RuntimeException $e) {
            $used = [];
            $failures[] = ['check' => 'lockfile', 'step' => null, 'detail' => 'fails closed: '.$e->getMessage()];
        }
        foreach (self::mustLoad($provider) as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $failures[] = ['check' => 'coverage', 'step' => null, 'detail' => "the run did not load {$repo}, so it measured nothing about it"];
            }
        }

        $timing['total_s'] = round(microtime(true) - $t0, 1);
        $passed = count(array_filter($steps, static fn (array $s): bool => $s['pass']));
        $count = count(GitAdapterScenarios::all($provider));
        $structural = $failures === []
            ? Verdict::pass("All {$passed} checks passed over {$count} {$provider} scenarios on both twins: every value is the contract's, every walk is complete and stops on its last page, no over-cap or hostile Link was returned as a complete list, every HTTP error carries its fancy-git code, a transient GET was retried and no POST was replayed, every hostile input finished inside the time bound, every request stayed under the self-hosted API root, and the TypeScript and PHP twins answered identically.")
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].']'.($f['step'] !== null ? ' step '.$f['step'] : '').' '.$f['detail'], array_slice($failures, 0, 60)));

        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(): the host's PHP packages that LOADED
            // (`loaded`, against `project_dir`), and the npm entries of
            // `used_packages`, credited from the provider's own fixture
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
     * Start the fake provider, drive both twins through every scenario of one
     * provider, stop it. The capture GitAdapterChecks judges; also written to
     * the run directory as git-adapter-result.json.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function capture(string $provider, string $hostDir, string $fixtureDir, string $runDir, ?callable $say = null, string $sabotage = 'none'): array
    {
        $say ??= static fn (string $m) => null;
        File::deleteDirectory($runDir);
        foreach (['tls', 'node-coverage'] as $sub) {
            File::ensureDirectoryExists($runDir.'/'.$sub);
        }
        foreach (['classes.log', 'git-adapter-requests.log'] as $empty) {
            File::put($runDir.'/'.$empty, '');
        }
        GitAdapterCertificate::make($runDir.'/tls');
        $cert = $runDir.'/tls/cert.pem';
        $result = ['sabotage' => $sabotage, 'provider' => $provider, 'scenario_version' => GitAdapterScenarios::load()['version'], 'origin' => null, 'twins' => [], 'requests' => [], 'errors' => []];
        $timeout = (int) config('lab.git_adapter.timeout');

        File::put($runDir.'/git-adapter-server-job.json', json_encode(['scenarios' => GitAdapterScenarios::path(), 'cert' => $cert, 'key' => $runDir.'/tls/key.pem',
            'events' => $runDir.'/git-adapter-requests.log'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $server = null;
        try {
            [$server, $port, $control] = $this->startServer($runDir);
            $result['origin'] = "https://127.0.0.1:{$port}";
            $say("fake provider on {$result['origin']} (control {$control})");

            foreach (['js', 'php'] as $twin) {
                $job = ['scenarios' => GitAdapterScenarios::path(), 'provider' => $provider, 'control' => $control, 'out' => $runDir."/git-adapter-{$twin}.json"]
                    + ($twin === 'js' ? ['fixture' => $fixtureDir] : ['host' => $hostDir]);
                File::put($runDir."/git-adapter-{$twin}-job.json", json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                $process = $twin === 'js'
                    ? new Process([(string) config('lab.lanes.node'), '--max-http-header-size=262144', base_path('lanes/git-adapter/drive.mjs'), $runDir.'/git-adapter-js-job.json'],
                        $fixtureDir, KitProcessEnv::make($runDir.'/unused.sqlite', ['NODE_EXTRA_CA_CERTS' => $cert, 'NODE_V8_COVERAGE' => $runDir.'/node-coverage']), null, $timeout)
                    : new Process([(string) config('lab.kit_site.php'), '-d', 'curl.cainfo='.$cert, '-d', 'openssl.cafile='.$cert,
                        '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), base_path('lanes/git-adapter/drive.php'), $runDir.'/git-adapter-php-job.json'],
                        $hostDir, KitProcessEnv::make($runDir.'/unused.sqlite', ['LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes($hostDir))]), null, $timeout);
                $say("driving the {$twin} twin");
                $process->run();
                File::put($runDir."/git-adapter-{$twin}.log", 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
                if (! $process->isSuccessful()) {
                    $result['errors'][] = "the {$twin} driver failed (exit ".var_export($process->getExitCode(), true).'): '.substr($process->getErrorOutput() ?: $process->getOutput(), -1000);
                }
                $out = is_file($runDir."/git-adapter-{$twin}.json") ? json_decode((string) file_get_contents($runDir."/git-adapter-{$twin}.json"), true) : null;
                if (! is_array($out)) {
                    $result['errors'][] = "the {$twin} driver wrote nothing (exit ".var_export($process->getExitCode(), true).'): '.substr($process->getErrorOutput(), -1000);

                    continue;
                }
                $result['twins'][$twin] = $out;
            }
        } catch (Throwable $e) {
            $result['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            if ($server !== null) {
                $this->stopServer($server, (int) ($control ?? 0), $runDir);
            }
        }

        foreach (preg_split('/\R/', (string) @file_get_contents($runDir.'/git-adapter-requests.log')) ?: [] as $line) {
            $event = trim($line) === '' ? null : json_decode($line, true);
            if (is_array($event) && ($event['kind'] ?? null) === 'request') {
                $result['requests'][] = $event;
            }
        }

        File::put($runDir.'/git-adapter-result.json', json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));

        return $result;
    }

    /** @return array{0: Process, 1: int, 2: int} */
    private function startServer(string $runDir): array
    {
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/git-adapter/fake-provider.mjs'), $runDir.'/git-adapter-server-job.json'],
            base_path(), KitProcessEnv::make($runDir.'/unused.sqlite'), null, null);
        $process->start();
        $deadline = microtime(true) + 30;
        $out = '';
        while (microtime(true) < $deadline) {
            $out .= $process->getIncrementalOutput();
            if (preg_match('/\{"listening":(\d+),"control":(\d+)\}/', $out, $m) === 1) {
                return [$process, (int) $m[1], (int) $m[2]];
            }
            if (! $process->isRunning()) {
                break;
            }
            usleep(50_000);
        }
        $process->stop(3);
        File::put($runDir.'/git-adapter-server.log', $process->getOutput().$process->getErrorOutput());

        throw new RuntimeException('The fake provider did not start listening: '.substr($process->getErrorOutput(), -1500));
    }

    private function stopServer(Process $process, int $control, string $runDir): void
    {
        if ($control > 0) {
            @file_get_contents("http://127.0.0.1:{$control}/stop", false, stream_context_create(['http' => ['method' => 'POST', 'timeout' => 5, 'ignore_errors' => true]]));
        }
        $deadline = microtime(true) + 10;
        while ($process->isRunning() && microtime(true) < $deadline) {
            usleep(50_000);
        }
        if ($process->isRunning()) {
            $process->stop(3);
        }
        File::put($runDir.'/git-adapter-server.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir): array
    {
        $out = $runDir.'/node-coverage.json';
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out], base_path(), null, null, 300);

        return CoverageConverter::run($process, $out, 'driver');
    }
}
