<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\KitSite\KitSiteReport;
use App\Lab\RunLog;
use App\Lab\Sidecar\SidecarHost;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class FmsHttpRunner
{
    public const REFERENCE = 'fms-http-v1';

    public const SLUG = 'fms-laravel-http-v1';

    public function run(int $laneId, LabTest $test, ?RunLog $log = null): KitSiteReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        $stack = ['instrument' => LaravelHostRunner::KIND, 'runtime' => 'php', 'builder' => 'reference', 'reference' => self::REFERENCE];
        $detail = ['package' => FmsHttpChecks::REPO, 'cost_usd' => 0, 'external_model_calls' => 0, 'used_packages' => []];
        if ($run === null || (int) $run->test_id !== $test->testId) {
            throw new RuntimeException('The FMS runner requires its own lane.');
        }
        if ($test->kind !== LaravelHostRunner::KIND || $test->slug !== self::SLUG || $lane->runtime !== 'php' || $lane->builder !== 'reference'
            || $lane->reference !== self::REFERENCE || $lane->model !== null || $run->review_policy !== 'checks') {
            return new KitSiteReport($test, Verdict::unknown('Refused: FMS accepts only its named zero-paid HTTP reference with checks.'), $detail, $stack, LaravelHostRunner::KIND);
        }
        $directory = rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$laneId;
        try {
            FmsHttpCandidate::selected();
            $host = SidecarHost::forLaravelHost(FmsHttpChecks::REPO)->ensure(fn (string $message) => $log?->append('fms.host', ['message' => $message]));
            $capture = (new FmsHttpCapture)->execute($laneId, $host['dir'], $directory);
            $judged = FmsHttpChecks::evaluate($capture['result']);
            $summary = ['lane_id' => $laneId, 'run_dir' => $directory, 'project_dir' => $host['dir'], 'driver_exit' => $capture['exit']];
            $used = [];
            if ($judged['failures'] === []) {
                try {
                    $used = FmsHttpUsage::collect($summary);
                } catch (Throwable $error) {
                    $judged = FmsHttpChecks::evaluate($capture['result'], $error->getMessage());
                }
            }
            $verdict = $judged['failures'] === [] ? Verdict::pass('All eight FMS HTTP consumer checks passed.')
                : Verdict::fail('The FMS HTTP consumer checks failed.', array_column($judged['failures'], 'detail'));
            $detail = array_replace($detail, $summary, ['steps' => $judged['steps'], 'failures' => $judged['failures'], 'used_packages' => $used,
                'execution' => $capture['result']['execution'] ?? [], 'candidate_versions' => [FmsHttpChecks::REPO => $capture['result']['versions']['version'] ?? null]]);
        } catch (Throwable $error) {
            $verdict = Verdict::fail('The FMS HTTP instrument did not finish.', [$error->getMessage()]);
            $detail += ['run_dir' => $directory, 'lane_id' => $laneId];
        }
        $log?->append('structural', ['outcome' => $verdict->outcome->value, 'evidence' => $verdict->evidence]);

        return new KitSiteReport($test, $verdict, $detail, $stack, LaravelHostRunner::KIND);
    }
}
