<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteReservationCharges;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class SiteReservationChargesTest extends TestCase
{
    use RefreshDatabase;

    private function bill(string $root, string $subject, string $id, float $cost, array $usage): void
    {
        $budget = new SiteSpendBudget($root, $subject, 'claude-sonnet-5-5');
        $budget->reserveCall($id, $cost, static function (): void {});
        $budget->settleCall($id, $cost, $usage);
    }

    public function test_early_reading_stop_is_distinct_from_provider_errors_and_missing_usage(): void
    {
        $this->bill('stopped-root', 'page', 'abandoned', 0.04, ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'abandoned', 'settlement' => 'reserved_maximum']);
        $this->bill('stopped-root', 'page', 'already-final', 0.01, ['usage_known' => true, 'kind' => 'stream', 'outcome' => 'abandoned', 'settlement' => 'priced_usage']);
        $this->assertSame(['provider_error_usd' => 0.0, 'unknown_usage_usd' => 0.0, 'reading_stopped_usd' => 0.04], SiteReservationCharges::forSession('stopped-root'));
    }

    public function test_only_settled_unknown_reservations_are_categorized_without_repricing(): void
    {
        $this->bill('charge-root', 'page', 'failed', 0.2, ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'reserved_maximum']);
        $this->bill('charge-root', 'page', 'known', 0.01, ['usage_known' => true, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'priced_usage']);
        $this->bill('charge-root', 'page', 'expired', 0.05, ['usage_known' => false, 'settlement' => 'expired_reserved_maximum']);
        $this->bill('charge-root', 'other-page', 'other', 0.03, ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'reserved_maximum']);
        $this->bill('other-root', 'page', 'private', 0.1, ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'reserved_maximum']);
        (new SiteSpendBudget('charge-root', 'page', 'claude-sonnet-5-5'))->reserveCall('pending', 0.1, static function (): void {});
        $this->assertSame(['provider_error_usd' => 0.2, 'unknown_usage_usd' => 0.05, 'reading_stopped_usd' => 0.0], SiteReservationCharges::forSession('charge-root', 'page'));
        $this->assertSame(['provider_error_usd' => 0.23, 'unknown_usage_usd' => 0.05, 'reading_stopped_usd' => 0.0], SiteReservationCharges::forSession('charge-root'));
    }

    public function test_interrupted_stream_estimates_remain_visible_under_their_original_outcome(): void
    {
        foreach (['failed' => 0.2, 'abandoned' => 0.04] as $outcome => $cost) {
            $this->bill('interrupted-root', 'page', $outcome, $cost, [
                'usage_known' => false, 'cost_estimated' => true, 'kind' => 'stream',
                'outcome' => $outcome, 'settlement' => 'interrupted_stream_reserved_maximum',
            ]);
        }
        $this->assertSame(['provider_error_usd' => 0.2, 'unknown_usage_usd' => 0.0, 'reading_stopped_usd' => 0.04], SiteReservationCharges::forSession('interrupted-root'));
    }

    public function test_failed_lane_without_a_report_still_exposes_its_reservation_charge(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        DB::table('lab_lanes')->where('id', $id)->update(['status' => 'failed', 'error' => 'Synthetic provider failure.']);
        $this->bill('sites-run:'.$run['id'], 'lane-'.$id, 'provider-error', 0.2,
            ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'reserved_maximum']);
        $lane = (new LabRuns)->find($run['id'])['lanes'][0];
        $this->assertNull($lane['report']);
        $this->assertSame(['provider_error_usd' => 0.2, 'unknown_usage_usd' => 0.0, 'reading_stopped_usd' => 0.0], $lane['reservation_charges'] ?? null);
    }
}
