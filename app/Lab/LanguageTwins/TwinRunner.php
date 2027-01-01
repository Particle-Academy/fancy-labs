<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureRuntime;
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
 * One lane of the `language-twins` benchmark: one family of packages that
 * promise the same behaviour in several languages.
 *
 * 1. Each runtime gets a consumer's own project holding its package
 *    (TwinHost; Python's candidate environment is its project).
 * 2. lanes/language-twins/<family>/drive.{php,mjs,py} does the same small job
 *    through each package's public API, from the family's input.json. The
 *    drivers never see an expected value.
 * 3. TwinChecks holds EVERY runtime to the family's expected.json, which was
 *    worked out by hand. Agreement between runtimes proves nothing by itself.
 * 4. TwinProvenance proves the files that ran are the candidate commit's, and
 *    what ran is credited from measurement: the PHP class log, Node's V8
 *    coverage, and the Python behaviour report.
 *
 * A family that talks to a Git host is given the lab's own, on loopback
 * (TwinGitHost), and reaches nothing else.
 *
 * Zero paid: no model is called and nothing is fetched while the drivers run.
 */
class TwinRunner
{
    public const KIND = 'language-twins';

    public const REFERENCE = 'language-twins-v1';

    /** Every file a lane writes into its run directory (raw coverage aside). */
    public const FILES = ['twins-result.json', 'twins-provenance.json',
        'twins-php-job.json', 'twins-node-job.json', 'twins-python-job.json',
        'twins-php-input.json', 'twins-node-input.json', 'twins-python-input.json', 'twins-php.json', 'twins-node.json', 'twins-python.json',
        'twins-php.log', 'twins-node.log', 'twins-python.log', 'twins-python-loaded.json', 'node-coverage.json', 'node-coverage.log', 'classes.log',
        'twins-host-job.json', 'twins-host-requests.log', 'twins-host.log', 'tls/cert.pem', 'tls/key.pem'];

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $started = microtime(true);
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The language-twins runner needs its own lane.');
        }
        $family = TwinBriefs::find((string) $test->slug)['family'];
        $stack = ['instrument' => self::KIND, 'builder' => (string) $lane->builder, 'reference' => $lane->reference, 'runtime' => 'php', 'family' => $family];
        $detail = ['brief' => $test->slug, 'family' => $family, 'cost_usd' => 0];
        $log?->append('brief', ['brief' => $test->brief]);
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$why), $detail, $stack, self::KIND);

        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE) {
            return $refuse('the language-twins benchmark runs only its zero-paid scripted drivers (reference '.self::REFERENCE.').');
        }
        if ((string) $run->review_policy !== 'checks') {
            return $refuse('a language-twins lane runs with --review-policy=checks, which calls no model.');
        }
        $state = (new CandidateInstaller)->state();
        foreach (TwinPackages::targets($family) as $repo) {
            if (! TwinPackages::installed($family, $repo, $state)) {
                return $refuse("no {$repo} candidate is installed: run `php artisan lab:install-candidate {$repo} <sha>`.");
            }
        }

        $say = static fn (string $m) => $log?->append('language-twins', ['message' => $m]);
        try {
            $projects = [];
            foreach (array_diff(array_keys(TwinPackages::legs($family)), ['python']) as $runtime) {
                $projects[$runtime] = (new TwinHost($family, $runtime))->ensure($say);
            }
        } catch (KitHostBuildFailed $e) {
            return new KitSiteReport($test, Verdict::fail("A {$family} project did not build.", [$e->getMessage()]), $detail + ['build_log' => $e->log], $stack, self::KIND);
        }
        $built = round(microtime(true) - $started, 1);

        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        $capture = $this->capture($family, array_map(static fn (array $p): string => $p['dir'], $projects), $runDir, $say);
        $judged = TwinChecks::evaluate(TwinCases::load($family), $capture);
        $failures = $judged['failures'];
        $steps = $judged['steps'];

        $proof = ['used' => [], 'loaded' => null, 'loaded_python' => null, 'runtimes' => []];
        $provenance = null;
        try {
            $proof = $this->prove($family, $projects, $runDir);
        } catch (Throwable $e) {
            $provenance = $e->getMessage();
            $failures[] = ['check' => 'provenance', 'step' => count($steps) + 1, 'detail' => $provenance];
        }
        $steps[] = ['index' => count($steps) + 1, 'call' => 'provenance', 'by' => implode(', ', array_keys(TwinPackages::legs($family))), 'pass' => $provenance === null,
            'problems' => $provenance === null ? [] : [$provenance], 'text' => 'every package file that ran is the installed candidate\'s (or, for an original with no candidate, the release\'s)'];
        File::put($runDir.'/twins-provenance.json', json_encode($proof + ['problem' => $provenance], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $verdict = $failures === []
            ? Verdict::pass(count($steps).' checks passed: every '.implode(', ', array_keys(TwinPackages::legs($family))).' answer is the expected one, and the code that ran is the code installed.')
            : Verdict::fail(count($failures).' check(s) failed.', array_map(static fn (array $f): string => '['.$f['check'].'] '.$f['detail'], array_slice($failures, 0, 60)));
        $detail += [
            'run_dir' => $runDir,
            // Read by RunLaneJob::used(). A run whose code is not proven credits nothing.
            'project_dir' => $provenance === null ? $projects['php']['dir'] : null,
            'fixture_dir' => $projects['node']['dir'],
            'loaded' => $proof['loaded'],
            'loaded_python' => $proof['loaded_python'],
            'used_packages' => $proof['used'],
            'coverage' => ['runtimes' => $proof['runtimes'], 'used' => $proof['used']],
            'projects' => array_map(static fn (array $p): array => ['key' => $p['key'], 'built_at' => $p['built_at'], 'candidates' => $p['candidates']], $projects),
            'steps' => $steps,
            'failures' => $failures,
            'timing' => ['host_s' => $built, 'total_s' => round(microtime(true) - $started, 1)],
        ];
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'reasoning' => $verdict->reasoning, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    /**
     * Run every runtime's driver once and collect its answers.
     *
     * @param  array<string,string>  $projects  runtime => project directory (php, node)
     * @param  callable(string):mixed|null  $say
     * @return array{errors: list<string>, runtimes: array<string, array{exit:?int, answers:list<mixed>}>}
     */
    public function capture(string $family, array $projects, string $runDir, ?callable $say = null): array
    {
        File::deleteDirectory($runDir);
        File::ensureDirectoryExists($runDir.'/node-coverage');
        File::put($runDir.'/classes.log', '');
        $capture = ['errors' => [], 'runtimes' => []];
        $workspace = null;

        try {
            $workspace = match (true) {
                $family === 'git' => new TwinGitWorkspace(array_keys(TwinPackages::legs($family))),
                isset(TwinPackages::GIT_HOSTS[$family]) => new TwinGitHost($family, $runDir),
                default => null,
            };
            foreach (array_keys(TwinPackages::legs($family)) as $runtime) {
                $say === null || $say("driving {$family} in {$runtime}");
                $answered = $this->drive($family, $runtime, $projects[$runtime] ?? null, $runDir, $workspace?->paths($runtime) ?? []);
                if ($answered !== null) {
                    $capture['runtimes'][$runtime] = $answered;
                }
            }
        } catch (Throwable $e) {
            $capture['errors'][] = $e::class.': '.$e->getMessage();
        } finally {
            $workspace?->remove();
        }
        File::put($runDir.'/twins-result.json', json_encode(['family' => $family] + $capture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));

        return $capture;
    }

    /**
     * @param  array<string,string>  $workspace
     * @return array{exit:?int, answers:list<mixed>}|null null when the driver wrote nothing readable
     */
    private function drive(string $family, string $runtime, ?string $project, string $runDir, array $workspace): ?array
    {
        $lane = base_path('lanes/language-twins');
        $out = $runDir."/twins-{$runtime}.json";
        // Only the cases this runtime has, and never what is expected of them.
        $input = $runDir."/twins-{$runtime}-input.json";
        File::put($input, json_encode(['cases' => TwinCases::load($family)->asked($runtime)], JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR));
        $job = ['family' => $family, 'input' => $input, 'driver' => $lane.'/'.$family.'/drive.'.['php' => 'php', 'node' => 'mjs', 'python' => 'py'][$runtime],
            'project' => $project, 'package' => TwinPackages::legs($family)[$runtime]['name'], 'out' => $out, 'workspace' => (object) $workspace]
            + ($runtime === 'python' ? ['loaded' => $runDir.'/twins-python-loaded.json', 'measure' => base_path('lanes/python/behaviour_coverage.py')] : []);
        $jobFile = $runDir."/twins-{$runtime}-job.json";
        File::put($jobFile, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        // The fake Git host's certificate, trusted where a consumer's runtime looks for one.
        $trust = $workspace['certificate'] ?? null;
        [$command, $env] = match ($runtime) {
            'php' => [[(string) config('lab.kit_site.php'), ...($trust === null ? [] : ['-d', 'curl.cainfo='.$trust, '-d', 'openssl.cafile='.$trust]), '-d', 'auto_prepend_file='.resource_path('kit-site/record-classes.php'), $lane.'/harness.php', $jobFile],
                ['LAB_CLASS_LOG' => $runDir.'/classes.log', 'LAB_CLASS_PREFIXES' => implode(',', LoadedClasses::prefixes((string) $project))]],
            'node' => [[(string) config('lab.lanes.node'), $lane.'/harness.mjs', $jobFile], ['NODE_V8_COVERAGE' => $runDir.'/node-coverage'] + ($trust === null ? [] : ['NODE_EXTRA_CA_CERTS' => $trust])],
            'python' => [[(new FixtureRuntime)->python(TwinPackages::legs($family)['python']['repo']), '-I', '-B', $lane.'/harness.py', $jobFile],
                ['PYTHONDONTWRITEBYTECODE' => '1', 'PYTHONIOENCODING' => 'utf-8'] + ($trust === null ? [] : ['SSL_CERT_FILE' => $trust])],
        };
        $process = new Process($command, $project ?? $runDir, KitProcessEnv::make($runDir.'/unused.sqlite', $env), null, (int) config('lab.language_twins.timeout'));
        $process->run();
        File::put($runDir."/twins-{$runtime}.log", 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());

        $answers = is_file($out) ? json_decode((string) file_get_contents($out)) : null;

        return $answers instanceof \stdClass && is_array($answers->answers ?? null) ? ['exit' => $process->getExitCode(), 'answers' => $answers->answers] : null;
    }

    /**
     * What ran, proven to be what is installed, and the packages to credit for it.
     *
     * @param  array<string, array<string,mixed>>  $projects
     * @return array{used: list<array<string,mixed>>, loaded: ?list<string>, loaded_python: ?array<string,mixed>, runtimes: array<string, array<string,mixed>>}
     */
    public function prove(string $family, array $projects, string $runDir): array
    {
        $state = (new CandidateInstaller)->state();
        $read = static fn (string $file): array => json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        $used = [];
        $loadedPhp = null;
        $loadedPython = null;
        $runtimes = [];

        foreach (TwinPackages::legs($family) as $runtime => $leg) {
            $candidate = TwinPackages::candidate($family, $runtime, $state);
            if ($runtime === 'python') {
                if ($candidate === null) {
                    throw new RuntimeException("No {$leg['repo']} candidate environment is installed.");
                }
                $loadedPython = $read($runDir.'/twins-python-loaded.json');
                (new FixtureRuntime)->verifyPythonReport($leg['repo'], $loadedPython);
                $mine = UsedPackages::fromPythonReport($loadedPython);
                $files = [];
            } else {
                $dir = (string) $projects[$runtime]['dir'];
                $loaded = $runtime === 'php' ? $read($runDir.'/twins-php.json')['loaded_files'] : TwinProvenance::nodeFiles($runDir.'/node-coverage');
                $files = TwinProvenance::verify($dir, $leg['name'], $runtime, $candidate, $loaded);
                $core = TwinPackages::core($family, $runtime, $state);
                if ($core !== null) {
                    TwinProvenance::verify($dir, $core['name'], $runtime, $core, $loaded);
                }
                if ($runtime === 'php') {
                    $loadedPhp = LoadedClasses::packages($dir, $runDir.'/classes.log')['loaded'];
                    $mine = UsedPackages::projectUsage($dir, $loadedPhp)['used'];
                } else {
                    $entry = array_map(static fn (array $c): array => ['ecosystem' => 'npm', 'name' => $c['name'], 'integrity' => $c['integrity'], 'commit' => $c['commit']],
                        array_column(array_filter([$candidate, $core]), null, 'repo'));
                    $mine = UsedPackages::fromLabNpm($dir, $this->nodeCoverage($runDir, $dir)['packages'], $entry);
                }
            }

            $own = array_values(array_filter($mine, static fn (array $u): bool => $u['repo'] === $leg['repo'] && strtolower($u['name']) === strtolower($leg['name'])));
            if (count($own) !== 1) {
                throw new RuntimeException("The {$runtime} run executed no code of {$leg['repo']}, so it measured nothing about it.");
            }
            if ($candidate !== null && $own[0]['reference'] !== $candidate['commit']) {
                throw new RuntimeException("The {$runtime} run measured {$leg['repo']} at ".($own[0]['reference'] ?? 'no commit').", not its candidate {$candidate['commit']}.");
            }
            if ($runtime !== 'python' && $core !== null) {
                $ran = array_column($mine, 'reference', 'repo')[$core['repo']] ?? null;
                if ($ran !== $core['commit']) {
                    throw new RuntimeException("The {$runtime} run measured {$core['repo']} at ".($ran ?? 'no commit').", not its candidate {$core['commit']}.");
                }
            }
            $used = [...$used, ...$mine];
            $runtimes[$runtime] = ['repo' => $leg['repo'], 'version' => $own[0]['version'], 'reference' => $own[0]['reference'], 'candidate' => $candidate !== null, 'files' => $files];
        }

        return ['used' => $used, 'loaded' => $loadedPhp, 'loaded_python' => $loadedPython, 'runtimes' => $runtimes];
    }

    /** @return array{packages: list<string>, scripts: int, unmapped: list<string>} */
    private function nodeCoverage(string $runDir, string $fixture): array
    {
        $out = $runDir.'/node-coverage.json';

        return CoverageConverter::run(new Process([(string) config('lab.lanes.node'), base_path('lanes/sidecar/node/coverage.mjs'), $runDir.'/node-coverage', $out, $fixture],
            base_path(), null, null, 300), $out, 'driver');
    }
}
