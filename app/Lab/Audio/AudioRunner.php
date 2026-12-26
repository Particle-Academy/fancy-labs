<?php

declare(strict_types=1);

namespace App\Lab\Audio;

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

class AudioRunner
{
    public const KIND = 'audio-consumer';

    public const REFERENCE = 'audio-consumer-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The audio runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid audio reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.audio.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new AudioFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = AudioChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['audio_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = AudioUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The generated-audio browser consumer exercised worklet, analysis, graph refusals and resource release.')
                : Verdict::fail('The audio browser or analysis controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The audio instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (glob($directory.'/audio-*.json') !== []) {
            throw new RuntimeException('Existing audio capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'run_dir' => $directory, 'playwright' => (string) config('lab.kit_site.playwright'), 'bounds' => []];
        foreach (['step_timeout_ms', 'total_timeout_ms', 'stop_timeout_ms', 'poll_ms', 'max_error_chars', 'max_coverage_bytes', 'max_requests', 'max_response_bytes'] as $key) {
            $job['bounds'][$key] = (int) config('lab.audio.'.$key);
            if ($job['bounds'][$key] < 1) {
                throw new RuntimeException('Invalid audio driver bound: '.$key);
            }
        }
        if ($job['bounds']['total_timeout_ms'] + $job['bounds']['stop_timeout_ms'] >= (int) config('lab.audio.timeout') * 1000) {
            throw new RuntimeException('The audio driver deadline must leave time to close its browser and server before the outer timeout.');
        }
        File::put($directory.'/audio-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/audio-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/audio-consumer/driver.mjs'), $directory.'/audio-job.json', $directory.'/audio-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.audio.timeout'));
        $process->run();
        File::put($directory.'/audio-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/audio-result.json') ? json_decode(File::get($directory.'/audio-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The audio driver wrote no result; see audio-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
