<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\DB;

/** Host-only context attached INSIDE LabRuns' transaction, before any dispatch. */
final readonly class SiteRunContext
{
    public function __construct(private int $passId) {}

    public function attach(int $runId, array $test, array $lanes): void
    {
        $parent = DB::table('site_rsi_passes')->where('id', $this->passId)->value('session_id');
        $session = DB::table('site_rsi_sessions')->where('id', $parent)->lockForUpdate()->first();
        $pass = DB::table('site_rsi_passes')->where('id', $this->passId)->lockForUpdate()->first();
        if ($session === null || $pass === null || $session->state !== 'active' || $pass->state !== 'queuing') {
            throw new SiteRefused('rsi_pass_closed');
        }
        $dataset = json_decode($session->dataset_json, true, flags: JSON_THROW_ON_ERROR);
        $expected = collect($dataset)->firstWhere('test_id', $test['id']);
        if ($test['lab'] !== 'sites' || $expected === null || $test['digest'] !== $expected['digest'] || count($lanes) !== 1
            || $lanes[0]['runtime'] !== 'php' || $lanes[0]['builder'] !== 'model' || $lanes[0]['model'] !== $session->build_model
            || ($expected['asset_manifest'] ?? null) !== DB::table('site_asset_sets')->where('brief_digest', $test['digest'])->value('sha256')) {
            throw new SiteRefused('rsi_context_mismatch');
        }
        DB::table('site_rsi_runs')->insert(['run_id' => $runId, 'pass_id' => $this->passId, 'test_id' => $test['id'], 'split' => $expected['split']]);
    }
}
