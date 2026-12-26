<?php

declare(strict_types=1);

namespace App\Lab\Tui;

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

class TuiRunner
{
    public const KIND = 'tui-consumer';

    public const REFERENCE = 'tui-consumer-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The tui runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid tui reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.tui.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new TuiFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = TuiChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['tui_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = TuiUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The real terminal consumer exercised keyboard, committed output, themes and its MCP bridge.')
                : Verdict::fail('The TUI keyboard, output or MCP controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The tui instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (glob($directory.'/tui-*.json') !== []) {
            throw new RuntimeException('Existing tui capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'run_dir' => $directory, 'bounds' => []];
        foreach (['step_timeout_ms', 'total_timeout_ms', 'call_timeout_ms', 'stop_timeout_ms', 'poll_ms', 'max_frame_bytes', 'max_total_bytes', 'max_exchanges', 'max_connections', 'max_error_chars', 'max_output_bytes'] as $key) {
            $job['bounds'][$key] = (int) config('lab.tui.'.$key);
            if ($job['bounds'][$key] < 1) {
                throw new RuntimeException('Invalid tui driver bound: '.$key);
            }
        }
        if ($job['bounds']['total_timeout_ms'] + $job['bounds']['stop_timeout_ms'] >= (int) config('lab.tui.timeout') * 1000) {
            throw new RuntimeException('The TUI driver deadline must leave time to stop its app and bridge before the outer timeout.');
        }
        File::put($directory.'/tui-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/tui-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/tui-consumer/driver.mjs'), $directory.'/tui-job.json', $directory.'/tui-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.tui.timeout'));
        $process->run();
        File::put($directory.'/tui-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/tui-result.json') ? json_decode(File::get($directory.'/tui-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The tui driver wrote no result; see tui-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
