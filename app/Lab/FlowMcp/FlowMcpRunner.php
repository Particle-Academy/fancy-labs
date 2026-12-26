<?php

declare(strict_types=1);

namespace App\Lab\FlowMcp;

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

class FlowMcpRunner
{
    public const KIND = 'flow-mcp-node';

    public const REFERENCE = 'flow-mcp-node-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The flow-mcp runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid flow-mcp reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new FlowMcpFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = FlowMcpChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['flow_mcp_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = FlowMcpUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The external MCP consumer built, validated, executed and read back the selected server workflow.')
                : Verdict::fail('The MCP transport or workflow controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The flow-mcp instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/flow-mcp-result.json')) {
            throw new RuntimeException('Existing flow-mcp capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'bounds' => []];
        foreach (['timeout_ms', 'total_timeout_ms', 'stop_timeout_ms', 'max_frame_bytes', 'max_exchanges'] as $key) {
            $job['bounds'][$key] = (int) config('lab.flow_mcp.'.$key);
            if ($job['bounds'][$key] < 1) {
                throw new RuntimeException('Invalid flow-mcp driver bound: '.$key);
            }
        }
        if ($job['bounds']['total_timeout_ms'] + $job['bounds']['stop_timeout_ms'] >= (int) config('lab.flow_mcp.timeout') * 1000) {
            throw new RuntimeException('The MCP driver deadline must leave time to stop its server before the outer timeout.');
        }
        File::put($directory.'/flow-mcp-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/flow-mcp-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/flow-mcp-node/driver.mjs'), $directory.'/flow-mcp-job.json', $directory.'/flow-mcp-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.flow_mcp.timeout'));
        $process->run();
        File::put($directory.'/flow-mcp-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/flow-mcp-result.json') ? json_decode(File::get($directory.'/flow-mcp-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The flow-mcp driver wrote no result; see flow-mcp-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
