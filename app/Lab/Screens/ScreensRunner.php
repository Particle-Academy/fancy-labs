<?php

declare(strict_types=1);

namespace App\Lab\Screens;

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

class ScreensRunner
{
    public const KIND = 'screens';

    public const REFERENCE = 'screens-v1';

    public const MUST_LOAD = ['fancy-screens'];

    public const BROWSER_PACKAGES = ['@particle-academy/fancy-screens', '@particle-academy/fancy-doc-commons'];

    public function __construct(private readonly ?ScreensFixture $fixture = null) {}

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The screens runner needs its own lane.');
        }
        $stack = ['instrument' => self::KIND, 'builder' => (string) $lane->builder, 'reference' => $lane->reference,
            'runtime' => 'php', 'browser' => BrowserLabel::current()];
        $detail = ['cost_usd' => 0];
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$why), $detail, $stack, self::KIND);
        if ($lane->builder !== 'reference' || $lane->reference !== self::REFERENCE || $run->review_policy !== 'checks') {
            return $refuse('screens runs only its zero-paid screens-v1 reference with --review-policy=checks.');
        }
        if ($test->slug !== ScreensBriefs::SLUG) {
            return $refuse('No screens corpus is defined for this brief.');
        }
        try {
            ScreensPackages::config();
            $fixture = ($this->fixture ?? new ScreensFixture)->ensure(static fn (string $message) => $log?->append('screens.fixture', ['message' => $message]));
        } catch (KitHostBuildFailed $error) {
            return new KitSiteReport($test, Verdict::fail('The screens fixture did not build.', [$error->getMessage()]),
                $detail + ['build_log' => $error->log], $stack, self::KIND);
        } catch (RuntimeException $error) {
            return $refuse($error->getMessage());
        }
        $runDir = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId.'/screens-'.bin2hex(random_bytes(6));
        $driver = $this->execute($fixture['dir'], $runDir);
        $judged = $this->judge($driver, $fixture);
        $failures = $judged['failures'];
        $verdict = $failures === [] ? Verdict::pass('All twenty-six screens consumer checks passed with measured candidate execution.')
            : Verdict::fail(count($failures).' screens check(s) failed.', array_column($failures, 'detail'));
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'reasoning' => $verdict->reasoning, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail + $judged + ['driver' => $driver, 'run_dir' => $runDir,
            'project_dir' => $fixture['dir'], 'fixture' => $fixture], $stack + ['fixture' => $fixture['key']], self::KIND);
    }

    public function judge(array $driver, array $fixture): array
    {
        $judged = ScreensChecks::evaluate($driver);
        $used = [];
        try {
            if (! is_string($fixture['dir'] ?? null) || ! is_array($fixture['candidate'] ?? null)) {
                throw new RuntimeException('The screens execution omitted its captured fixture identity.');
            }
            ScreensSources::verify($fixture['dir']);
            $candidate = ScreensCandidate::verify($fixture['candidate']);
            ScreensCandidate::verifyInstalled($fixture['dir'], $candidate);
            ScreensCandidate::verifyInstalled($fixture['dir'].'/adapter', $candidate);
            if (($driver['version'] ?? null) !== $candidate['version']) {
                throw new RuntimeException('The browser package version differs from the selected screens artifact.');
            }
            $loaded = $driver['coverage']['packages'] ?? null;
            if (! is_array($loaded) || count(array_filter($loaded, 'is_string')) !== count($loaded)) {
                throw new RuntimeException('The screens browser supplied no valid native execution measurements.');
            }
            $unexpected = array_values(array_diff($loaded, self::BROWSER_PACKAGES));
            if ($unexpected !== []) {
                throw new RuntimeException('The screens consumer measured an unexpected package: '.implode(', ', $unexpected).'.');
            }
            $used = UsedPackages::fromLabNpm($fixture['dir'], $loaded,
                [ScreensPackages::REPO => $candidate], true);
        } catch (RuntimeException $error) {
            $judged['failures'][] = ['check' => 'coverage', 'step' => null, 'detail' => 'Candidate credit refused: '.$error->getMessage()];
        }
        foreach (self::MUST_LOAD as $repo) {
            if (! in_array($repo, array_column($used, 'repo'), true)) {
                $judged['failures'][] = ['check' => 'coverage', 'step' => null, 'detail' => "The run did not load {$repo} at its selected commit."];
            }
        }

        return $judged + ['used_packages' => $used];
    }

    public function execute(string $fixtureDir, string $runDir): array
    {
        if (file_exists($runDir) || is_link($runDir)) {
            throw new RuntimeException('A screens run directory already exists; previous evidence was preserved.');
        }
        File::ensureDirectoryExists($runDir);
        $limits = ScreensPackages::config();
        $job = ['fixture' => $fixtureDir, 'out' => $runDir, 'node' => (string) config('lab.lanes.node'),
            'playwright' => (string) config('lab.kit_site.playwright'), 'channel' => (string) config('lab.kit_site.channel'),
            'executablePath' => config('lab.kit_site.executable'), ...array_diff_key($limits, ['root' => true, 'timeout' => true])];
        $jobFile = $runDir.'/screens-job.json';
        $output = $runDir.'/screens-result.json';
        File::put($jobFile, json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $process = new Process($this->driverCommand($jobFile, $output), base_path(), KitProcessEnv::make($runDir.'/unused.sqlite'), null, $limits['timeout']);
        $error = null;
        try {
            $process->run();
        } catch (Throwable $failure) {
            $error = 'Screens driver failed: '.$failure->getMessage();
        } finally {
            if ($process->isRunning()) {
                $process->stop(1);
            }
        }
        File::put($runDir.'/driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $driver = is_file($output) ? json_decode((string) file_get_contents($output), true) : null;
        if (! is_array($driver)) {
            return ['errors' => ['The screens driver produced no valid result.', ...($error === null ? [] : [$error])]];
        }
        if ($error !== null || ! $process->isSuccessful()) {
            if (! is_array($driver['errors'] ?? null)) {
                $driver['errors'] = ['The screens result omitted its diagnostics.'];
            }
            $driver['errors'][] = $error ?? 'The screens driver exited '.$process->getExitCode().'.';
        }
        $driver['native_exit'] = $process->getExitCode();

        return $driver;
    }

    protected function driverCommand(string $job, string $output): array
    {
        return [(string) config('lab.lanes.node'), base_path('lanes/screens/driver.mjs'), $job, $output];
    }
}
