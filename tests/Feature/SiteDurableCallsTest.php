<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

final class SiteDurableCallsTest extends TestCase
{
    use RefreshDatabase;

    public function test_sdk_call_id_is_idempotent_across_fresh_host_accounts(): void
    {
        $first = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        $first->reserveCall('sdk-first', 0.1, static function (): void {});
        $second = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        $second->reserveCall('sdk-first', 0.1, static function (): void {});
        $this->assertDatabaseCount('site_budget_calls', 1);
        $second->settleCall('sdk-first', 0.02, ['outcome' => 'completed']);
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertEquals(0.02, DB::table('spend_ledger')->value('cost_usd'));
    }

    public function test_reusing_an_id_with_another_scope_or_amount_is_refused(): void
    {
        $account = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        $account->reserveCall('sdk-first', 0.1, static function (): void {});
        foreach ([['other-page', 0.1], ['page', 0.2]] as [$subject, $worst]) {
            try {
                (new SiteSpendBudget('durable-root', $subject, 'claude-sonnet-5-5'))->reserveCall('sdk-first', $worst, static function (): void {});
                $this->fail('A reused call identity changed its scope.');
            } catch (SiteBudgetRefused $error) {
                $this->assertSame('budget_account_mismatch', $error->code());
            }
        }
        $this->assertDatabaseCount('site_budget_calls', 1);
    }

    public function test_any_throw_after_reservation_rolls_back_the_partial_admission(): void
    {
        $account = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        try {
            $account->reserveCall('sdk-first', 0.1, static function (): void {
                throw new RuntimeException('synthetic callback failure');
            });
            $this->fail('The tentative callback should have failed.');
        } catch (RuntimeException $error) {
            $this->assertSame('synthetic callback failure', $error->getMessage());
        }
        $this->assertDatabaseCount('site_budget_calls', 0);
        $this->assertDatabaseCount('spend_ledger', 0);
        $account->reserveCall('sdk-first', 0.1, static function (): void {});
        $this->assertDatabaseCount('site_budget_calls', 1);
    }

    public function test_expiry_charge_survives_a_new_admission_callback_rollback(): void
    {
        $account = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        $account->reserveCall('crashed', 0.8, static function (): void {});
        $this->travel(SiteSpendBudget::reservationTtlSeconds())->seconds();
        try {
            $account->reserveCall('refused', 0.1, static function (): void {
                throw new RuntimeException('synthetic failure');
            });
            $this->fail('The tentative callback should have failed.');
        } catch (RuntimeException) {
        }
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertSame(800000, DB::table('site_budget_calls')->value('actual_micros'));
        $this->assertEquals(0.8, DB::table('spend_ledger')->value('cost_usd'));
        $this->assertSame('crashed', json_decode(DB::table('spend_ledger')->value('usage'), true)['call_id']);
    }

    public function test_duplicate_settlement_never_records_a_second_bill(): void
    {
        $account = new SiteSpendBudget('durable-root', 'page', 'claude-sonnet-5-5');
        $account->reserveCall('sdk-first', 0.1, static function (): void {});
        $account->settleCall('sdk-first', 0.02);
        try {
            $account->settleCall('sdk-first', 0.02);
            $this->fail('A duplicate settlement was accepted.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('call_not_admitted', $error->code());
        }
        $this->assertDatabaseCount('spend_ledger', 1);
    }
}
