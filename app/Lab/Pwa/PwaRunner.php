<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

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

class PwaRunner
{
    public const KIND = 'pwa-lifecycle';

    public const REFERENCE = 'pwa-lifecycle-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The pwa runner needs its own lane.');
        }
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid pwa reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.pwa.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new PwaFixture)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory);
            $judged = PwaChecks::evaluate($capture['result'], $capture['exit']);
            $summary = ['pwa_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = PwaUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The production PWA passed first control, accepted updates, two-tab reload and offline controls.')
                : Verdict::fail('Pwa browser controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The pwa instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    public function execute(array $fixture, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/pwa-result.json')) {
            throw new RuntimeException('Existing pwa capture evidence is preserved.');
        }
        $job = ['fixture' => $fixture, 'playwright' => (string) config('lab.kit_site.playwright'), 'scenarios' => base_path('lanes/pwa/scenarios.json')];
        foreach (['ready_timeout', 'settle_ms', 'width', 'height', 'max_console_entries', 'max_requests'] as $key) {
            $job[$key] = (int) config('lab.pwa.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid pwa driver bound: '.$key);
            }
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::put($directory.'/pwa-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        File::put($directory.'/pwa-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/pwa/driver.mjs'), $directory.'/pwa-job.json', $directory.'/pwa-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.pwa.timeout'));
        $process->run();
        File::put($directory.'/pwa-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/pwa-result.json') ? json_decode(File::get($directory.'/pwa-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The pwa driver wrote no result; see pwa-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
