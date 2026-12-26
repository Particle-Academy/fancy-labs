<?php

declare(strict_types=1);

namespace App\Lab\FeaturesPython;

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

class FeaturesRunner
{
    public const KIND = 'features-python';

    public const REFERENCE = 'features-python-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'python', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The features runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid features reference is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $candidate = PythonCandidate::selected(FeaturesPackages::REPO, FeaturesPackages::NAME)
                ?? throw new RuntimeException('Install an exact Python features candidate first.');
            $capture = $this->execute($candidate->python(), $directory);
            $judged = FeaturesChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['run_dir' => $directory, 'driver_exit' => $capture['exit'], 'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = FeaturesUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The selected Python features passed its real metered HTTP consumer controls.')
                : Verdict::fail('The Python features consumer failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The Python features instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(string $python, string $directory): array
    {
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing features run evidence is preserved.');
        }
        $timeout = (int) config('lab.features_python.timeout');
        if ($timeout < 1) {
            throw new RuntimeException('Invalid process deadline: it must be positive.');
        }
        File::ensureDirectoryExists($directory);
        $job = [];
        foreach (['http_timeout', 'max_body_bytes', 'max_requests'] as $key) {
            $job[$key] = (int) config('lab.features_python.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid features driver bound: '.$key);
            }
        }
        File::put($directory.'/features-python-job.json', json_encode($job, JSON_THROW_ON_ERROR));
        $process = new Process([$python, '-I', '-B', base_path('lanes/features-python/host.py'), $directory.'/features-python-job.json', $directory.'/features-python-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $timeout);
        try {
            $process->run();
        } catch (Throwable $error) {
            throw new RuntimeException('The consumer did not finish; see features-python-driver.log.', previous: $error);
        } finally {
            File::put($directory.'/features-python-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        }
        $result = is_file($directory.'/features-python-result.json') ? json_decode(File::get($directory.'/features-python-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The features driver wrote no result; see features-python-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
