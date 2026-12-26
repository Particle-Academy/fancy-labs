<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use App\Lab\Certify\PythonCandidate;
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

class HeuristicsRunner
{
    public const KIND = 'heuristics-python';

    public const REFERENCE = 'heuristics-python-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'python', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'bridge' => 'small stdlib HTTP test bridge; not a production ASGI server'];
        if ($lane === null || $run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The heuristics runner needs its own lane.');
        }
        $refuse = static fn (string $why): KitSiteReport => new KitSiteReport($test, Verdict::unknown('Refused: '.$why), $detail, $stack, self::KIND);
        if ($test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference' || $lane->model !== null || $lane->reference !== self::REFERENCE
            || $run->review_policy !== 'checks') {
            return $refuse('Only the named zero-paid reference with --review-policy=checks is supported.');
        }
        $candidate = PythonCandidate::selected(HeuristicsPackages::REPO, 'fancy-heuristics');
        if ($candidate === null) {
            return $refuse('Run `php artisan lab:install-candidate fancy-heuristics-py <sha>` first.');
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            // Byte verification happens before any process or fixture is started.
            $python = $candidate->python();
            $result = $this->execute($python, $directory);
            $judged = HeuristicsChecks::evaluate($result);
            [$credit, $measurement] = $candidate->proven([$directory.'/heuristics-python.json']);
            // A second fingerprint check detects a host modifying its environment.
            $candidate->python();
            $used = [$credit];
        } catch (Throwable $error) {
            $log?->append('heuristics.refused', ['reason' => $error->getMessage()]);

            return new KitSiteReport($test, Verdict::fail('The Python heuristics browser instrument did not finish.', [$error->getMessage()]),
                $detail + ['run_dir' => $directory, 'used_packages' => []], $stack, self::KIND);
        }
        $failures = $judged['failures'];
        $verdict = $failures === [] ? Verdict::pass('All 9 cross-origin browser and stored analytics checks passed on the selected Python candidate.')
            : Verdict::fail(count($failures).' heuristics check(s) failed.', array_column($failures, 'detail'));
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail + ['run_dir' => $directory, 'steps' => $judged['steps'], 'failures' => $failures,
            'used_packages' => $used, 'loaded_python' => $measurement, 'coverage' => ['used' => $used, 'python' => $measurement], 'browser' => $result], $stack, self::KIND);
    }

    /** Private native controls use this same finite driver without changing any lab row. */
    public function execute(string $python, string $directory): array
    {
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing heuristics run evidence is preserved; choose a fresh run directory.');
        }
        File::ensureDirectoryExists($directory);
        $fixture = (new HeuristicsFixture)->prepare($directory.'/fixture');
        $job = ['python' => $python, 'host_script' => base_path('lanes/heuristics/python-host.py'), 'fixture' => $fixture, 'out' => $directory,
            'playwright' => (string) config('lab.kit_site.playwright'),
            'ready_timeout' => (int) config('lab.heuristics_python.ready_timeout'), 'poll_timeout' => (int) config('lab.heuristics_python.poll_timeout'),
            'shutdown_timeout' => (int) config('lab.heuristics_python.shutdown_timeout')];
        if ((string) config('lab.kit_site.channel') !== '') {
            $job['channel'] = (string) config('lab.kit_site.channel');
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::put($directory.'/heuristics-job.json', json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $capture = self::drive('heuristics', base_path('lanes/heuristics/driver.mjs'), $directory, (int) config('lab.heuristics_python.timeout'));
        $result = $capture['result'];
        if ($capture['exit'] !== 0) {
            $result['errors'][] = 'The heuristics driver exited '.$capture['exit'].'; see heuristics-driver.log.';
        }

        return $result;
    }

    /** Shared finite process, isolated environment, native exit and retained output for both browser instruments. */
    public static function drive(string $prefix, string $driver, string $directory, int $timeout): array
    {
        $names = match ($prefix) {
            'heuristics' => ['job' => 'heuristics-job.json', 'result' => 'heuristics-result.json', 'log' => 'heuristics-driver.log'],
            'collector' => ['job' => 'collector-job.json', 'result' => 'collector-result.json', 'log' => 'collector-driver.log'],
            default => throw new RuntimeException('Unknown heuristics browser driver.'),
        };
        $process = new Process([(string) config('lab.lanes.node'), $driver, $directory.'/'.$names['job'], $directory.'/'.$names['result']],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $timeout);
        $process->run();
        File::put($directory.'/'.$names['log'], 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/'.$names['result']) ? json_decode(File::get($directory.'/'.$names['result']), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The '.$prefix.' driver wrote no result; see '.$names['log'].'.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
