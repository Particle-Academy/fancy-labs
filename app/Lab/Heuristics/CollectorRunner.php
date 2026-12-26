<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use App\Lab\KitSite\KitSiteReport;
use App\Lab\Pixel\PixelHost;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class CollectorRunner
{
    public const KIND = 'heuristics-collector';

    public const REFERENCE = 'heuristics-collector-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The collector runner needs its own lane.');
        }
        $stack = ['instrument' => self::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($test->kind !== self::KIND || $test->slug !== self::REFERENCE || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: only the named zero-paid collector reference with checks is supported.'), $detail, $stack, self::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            $fixture = (new CollectorFixture)->prepare($directory.'/fixture');
            $host = (new PixelHost(rtrim((string) config('lab.heuristics_collector.root'), '/\\').'/server', (string) config('lab.heuristics_collector.server_version')))->ensure();
            $capture = $this->execute($fixture, $host, $directory);
            $judged = CollectorChecks::evaluate($capture['result'], $fixture, $capture['exit']);
            $summary = ['collector_fixture' => $fixture, 'run_dir' => $directory, 'driver_exit' => $capture['exit'], 'structural' => ['outcome' => $judged['failures'] === [] ? 'pass' : 'fail']];
            $used = CollectorUsage::collect($summary);
            $verdict = $judged['failures'] === [] ? Verdict::pass('Both consumer builds passed all five shared browser rows (ten executions), plus the collector raw-body and stored-state controls.')
                : Verdict::fail('Collector browser controls failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used,
                'conformance' => array_intersect_key($capture['result']['conformance'] ?? [], array_flip(['suite', 'version', 'row_ids', 'row_count']))]);
            unset($detail['structural']);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The collector instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, self::KIND);
    }

    /** The same finite browser path is callable by private native and mutant controls. */
    public function execute(array $fixture, array $host, string $directory): array
    {
        File::ensureDirectoryExists($directory);
        if (file_exists($directory.'/collector-result.json')) {
            throw new RuntimeException('Existing collector evidence is preserved.');
        }
        $fixture['identity'] = array_intersect_key($fixture['candidate'], array_flip(['name', 'version', 'commit', 'integrity']));
        $fixture['script_has_import'] = preg_match('/\bimport\s*(?:\(|[\{\*\x22\x27])/', File::get($fixture['dir'].'/node_modules/'.CollectorPackages::NAME.'/'.CollectorFixture::BUNDLES['script'])) === 1;
        File::put($directory.'/collector-fixture.json', json_encode($fixture, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $job = ['fixture' => $fixture, 'host' => $host['dir'], 'php' => (string) config('lab.kit_site.php'), 'host_script' => base_path('lanes/heuristics/collector-host.php'),
            'out' => $directory, 'playwright' => (string) config('lab.kit_site.playwright'), 'conformance' => CollectorConformance::job()];
        foreach (['ready_timeout', 'poll_timeout', 'quiet_ms', 'shutdown_timeout', 'max_body_bytes'] as $key) {
            $job[$key] = (int) config('lab.heuristics_collector.'.$key);
            if ($job[$key] < 1) {
                throw new RuntimeException('Invalid collector driver bound: '.$key.'.');
            }
        }
        if (config('lab.kit_site.executable')) {
            $job['executablePath'] = (string) config('lab.kit_site.executable');
        }
        File::put($directory.'/collector-job.json', json_encode($job, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return HeuristicsRunner::drive('collector', base_path('lanes/heuristics/collector-driver.mjs'), $directory, (int) config('lab.heuristics_collector.timeout')) + ['fixture' => $fixture];
    }
}
