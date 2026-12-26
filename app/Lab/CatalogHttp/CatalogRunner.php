<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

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

class CatalogRunner
{
    public const NODE_KIND = 'catalog-node';

    public const PHP_KIND = 'catalog-laravel';

    public const REFERENCES = [self::NODE_KIND => 'catalog-node-v1', self::PHP_KIND => 'catalog-laravel-v1'];

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => $test->kind, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCES[$test->kind] ?? null];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The catalog HTTP runner needs its own lane.');
        }
        $reference = self::REFERENCES[$test->kind] ?? null;
        if ($reference === null || $test->slug !== $reference || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== $reference || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid catalog reference with checks is supported.'), $detail, $stack, $test->kind);
        }
        $directory = rtrim((string) config('lab.catalog_http.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $runtime = $test->kind === self::NODE_KIND ? 'node' : 'php';
            $fixture = $runtime === 'node' ? (new CatalogNodeFixture)->prepare($directory.'/fixture') : (new CatalogPhpHost)->prepare($directory.'/fixture');
            $capture = $this->execute($fixture, $directory, $runtime);
            $judged = CatalogChecks::evaluate($capture['result'], $capture['exit'], $runtime);
            $summary = ['catalog_fixture' => $fixture, 'catalog_runtime' => $runtime, 'run_dir' => $directory, 'driver_exit' => $capture['exit'],
                'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = CatalogUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('The selected catalog ran through a real isolated consumer and HTTP Stripe stand-in.')
                : Verdict::fail('The catalog HTTP consumer failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The catalog HTTP instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, $test->kind);
    }

    public function execute(array $fixture, string $directory, string $runtime): array
    {
        if (! in_array($runtime, ['node', 'php'], true)) {
            throw new RuntimeException('Unknown catalog consumer runtime.');
        }
        if (glob($directory.'/catalog-http-*.json') !== [] || is_file($directory.'/consumer-job.json') || is_file($directory.'/consumer-result.json')) {
            throw new RuntimeException('Existing catalog HTTP capture evidence is preserved.');
        }
        $bounds = [];
        foreach (['timeout_ms', 'stop_timeout_ms', 'http_timeout_ms', 'max_body_bytes', 'max_requests', 'max_log_bytes', 'poll_ms'] as $key) {
            $bounds[$key] = (int) config('lab.catalog_http.'.$key);
            if ($bounds[$key] < 1) {
                throw new RuntimeException('Invalid catalog HTTP bound: '.$key);
            }
        }
        $timeout = (int) config('lab.catalog_http.timeout');
        if ($timeout < 1 || $timeout * 1000 <= $bounds['timeout_ms'] + $bounds['stop_timeout_ms']) {
            throw new RuntimeException('The catalog deadline must leave time to stop its owned consumer.');
        }
        File::ensureDirectoryExists($directory);
        $job = ['fixture' => $fixture, 'runtime' => $runtime, 'run_dir' => $directory, 'bounds' => $bounds, 'php' => (string) config('lab.catalog_http.php')];
        File::put($directory.'/catalog-http-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $process = new Process([(string) config('lab.lanes.node'), base_path('lanes/catalog-http/driver.mjs'), $directory.'/catalog-http-job.json', $directory.'/catalog-http-result.json'],
            base_path(), KitProcessEnv::make($directory.'/unused.sqlite'), null, $timeout);
        $process->run();
        File::put($directory.'/catalog-http-driver.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        $result = is_file($directory.'/catalog-http-result.json') ? json_decode(File::get($directory.'/catalog-http-result.json'), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($result)) {
            throw new RuntimeException('The catalog HTTP driver wrote no result; see catalog-http-driver.log.');
        }

        return ['result' => $result, 'exit' => $process->getExitCode() ?? -1];
    }
}
