<?php

declare(strict_types=1);

namespace App\Lab\Devtools;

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

class DevtoolsRunner
{
    public const KIND = 'devtools-panel';

    public const REFERENCE = 'devtools-panel-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The devtools runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid devtools reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.devtools.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new DevtoolsFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = DevtoolsChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['devtools_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = DevtoolsUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The real devtools panel passed its consumer controls in both host themes.')
                : Verdict::fail('Devtools browser controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The devtools instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/devtools-result.json')) {
            throw new RuntimeException('Existing devtools capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'playwright' => (string) config('lab.kit_site.playwright'), 'scenarios' => base_path('lanes/devtools/scenarios.json')];
        foreach (['ready_timeout', 'width', 'height', 'max_console_entries'] as $key) {
            $job[$key] = (int) config('lab.devtools.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid devtools driver bound: '.$key);
            }
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::put($directory.'/devtools-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/devtools-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/devtools/driver.mjs'), $directory.'/devtools-job.json', $directory.'/devtools-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.devtools.timeout'));
        $process->run();
        File::put($directory.'/devtools-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/devtools-result.json') ? json_decode(File::get($directory.'/devtools-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The devtools driver wrote no result; see devtools-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
