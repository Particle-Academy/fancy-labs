<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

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

class TradingCoreRunner
{
    public const KIND = 'trading-core';

    public const REFERENCE = 'trading-core-reference-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'consumer_runtime' => 'node', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The trading runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid trading reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new TradingCoreFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($laneId, $fixture, $directory);
            $identityError = null;
            try {
                TradingCoreFixture::verify($fixture);
                TradingCoreUsage::execution($capture['result'], $fixture);
            } catch (Throwable $error) {
                $identityError = $error->getMessage();
            }
            $judged = TradingCoreChecks::evaluate($capture['result'], $capture['exit'], $identityError);
            $summary = ['lane_id' => $laneId, 'trading_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = [];
            if ($judged['failures'] === []) {
                try {
                    $used = TradingCoreUsage::collect($summary);
                } catch (Throwable $error) {
                    $judged = TradingCoreChecks::evaluate($capture['result'], $capture['exit'], $error->getMessage());
                }
            }
            $verdict = $judged['failures'] === [] ? Verdict::pass('The selected trading core passed the finite decimal, approval, lifecycle and position consumer checks.')
                : Verdict::fail('The trading consumer checks failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The trading core instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory, 'lane_id' => $laneId];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(int $laneId, array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        $jobFile = $directory.'/trading-core-job.json';
        $resultFile = $directory.'/trading-core-result.json';
        foreach (['job.json', 'result.json', 'driver-exit.json', 'driver.log', 'network.log'] as $suffix) {
            $path = $directory.'/trading-core-'.$suffix;
            if (file_exists($path) || is_link($path)) {
                throw new RuntimeException('Existing trading consumer receipts are preserved.');
            }
        }
        $bounds = [];
        foreach (['max_result_bytes', 'max_error_chars', 'timeout'] as $key) {
            $bounds[$key] = (int) config('lab.trading_core.'.$key);
            if ($bounds[$key] < 1) {
                throw new RuntimeException('Invalid trading consumer bound: '.$key);
            }
        }
        File::put($jobFile, json_encode(['lane_id' => $laneId, 'fixture' => $fixture, 'bounds' => $bounds], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/trading-core/driver.mjs'), $jobFile, $resultFile],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $bounds['timeout']);
        $process->run();
        File::put($directory.'/trading-core-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $exit = $process->getExitCode() ?? -1;
        File::put($directory.'/trading-core-driver-exit.json', json_encode(['exit' => $exit,
            'result_sha256' => is_file($resultFile) ? hash_file('sha256', $resultFile) : null], JSON_THROW_ON_ERROR));
        if (! is_file($resultFile) || is_link($resultFile) || filesize($resultFile) > $bounds['max_result_bytes']) {
            throw new RuntimeException('The trading driver wrote no bounded result; see trading-core-driver.log.');
        }
        $result = json_decode(File::get($resultFile), true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($result)) {
            throw new RuntimeException('The trading result is not an object; see trading-core-driver.log.');
        }

        return ['result' => $result, 'exit' => $exit];
    }
}
