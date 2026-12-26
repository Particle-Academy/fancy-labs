<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\DB;

/** A queued pass cannot silently switch guide, model, policy or budget root. */
final readonly class SiteRsiScope
{
    private function __construct(private int $runId, public string $budgetSession) {}

    public static function forRun(int $runId): ?self
    {
        $row = self::row($runId);

        return $row === null ? null : new self($runId, $row->budget_session);
    }

    public function assertReady(SiteGuideVersion $version, ?string $buildModel, string $reviewModel): void
    {
        $row = self::row($this->runId);
        if ($row === null || $row->budget_session !== $this->budgetSession || $row->session_state !== 'active'
            || ! in_array($row->pass_state, ['queuing', 'running'], true)) {
            throw new SiteRefused('rsi_pass_closed');
        }
        if ($row->guide_hash !== $version->guideHash || $row->package_reference !== $version->reference || $row->stack_hash !== $version->stackHash) {
            throw new SiteRefused('rsi_candidate_changed');
        }
        if ($buildModel !== $row->build_model || $reviewModel !== $row->review_model) {
            throw new SiteRefused('rsi_model_changed');
        }
        $dataset = json_decode($row->dataset_json, true, flags: JSON_THROW_ON_ERROR);
        $expected = collect($dataset)->firstWhere('test_id', $row->test_id);
        $laneId = DB::table('lab_lanes')->where('run_id', $this->runId)->value('id');
        if ($expected === null || $laneId === null || ($expected['asset_manifest'] ?? null) !== (new SiteAssets)->forLane((int) $laneId)->hash) {
            throw new SiteRefused('rsi_candidate_changed');
        }
    }

    public function guard(SiteCallBudget $budget, SiteGuideSource $guides, ?string $buildModel, string $reviewModel): SiteCallBudget
    {
        return new GuardedSiteBudget($budget, fn () => $this->assertReady($guides->current(), $buildModel, $reviewModel));
    }

    private static function row(int $runId): ?object
    {
        return DB::table('site_rsi_runs as rr')->join('site_rsi_passes as p', 'p.id', '=', 'rr.pass_id')
            ->join('lab_runs as r', 'r.id', '=', 'rr.run_id')
            ->join('site_rsi_sessions as s', 's.id', '=', 'p.session_id')->where('rr.run_id', $runId)
            ->select(['s.budget_session', 's.build_model', 's.review_model', 's.state as session_state',
                'p.state as pass_state', 'p.guide_hash', 'p.package_reference', 'p.stack_hash', 'r.test_id', 's.dataset_json'])->first();
    }
}
