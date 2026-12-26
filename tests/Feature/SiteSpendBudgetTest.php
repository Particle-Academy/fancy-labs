<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\SpendLedger;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SiteSpendBudgetTest extends TestCase
{
    use RefreshDatabase;

    private function budget(string $page = 'page-1', string $model = 'claude-sonnet-5-5', string $purpose = 'site_build', string $session = 'sites:test'): SiteSpendBudget
    {
        return new SiteSpendBudget($session, $page, $model, $purpose);
    }

    private function refuses(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected budget refusal '.$code);
        } catch (SiteBudgetRefused $error) {
            $this->assertSame($code, $error->code());
        }
    }

    public function test_admission_reserves_shared_room_before_any_call_and_settlement_releases_only_the_difference(): void
    {
        $first = $this->budget();
        $second = $this->budget();
        $first->admit(0.6);
        $this->refuses('page_budget_exceeded', fn () => $second->admit(0.5));
        $this->assertSame(0.0, (new SpendLedger)->total('sites:test'));

        $first->record(0.4, ['prompt_tokens' => 123, 'tool_overhead_tokens' => 286, 'inference_geo' => 'us']);
        $second->admit(0.6);
        $this->refuses('page_budget_exceeded', fn () => $this->budget()->admit(0.000001));
        $second->record(0.2);
        $this->assertSame(0.6, (new SpendLedger)->total('sites:test'));
        $this->assertSame(2, DB::table('spend_ledger')->where('purpose', 'site_build')->count());
        $usage = json_decode(DB::table('spend_ledger')->orderBy('id')->value('usage'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(286, $usage['tool_overhead_tokens']);
        $this->assertSame('us', $usage['inference_geo']);
    }

    public function test_session_cap_is_ten_dollars_including_reviewer_cost_and_pending_other_pages(): void
    {
        config(['lab.budget.session_usd' => 1000]);
        $review = $this->budget(purpose: 'site_review');
        $review->admit(9.5);
        $page = $this->budget('page-2');
        $this->refuses('session_budget_exceeded', fn () => $page->admit(0.6));
        $review->record(9.0);
        $page->admit(1.0);
        $this->refuses('session_budget_exceeded', fn () => $this->budget('page-3')->admit(0.000001));
        $page->record(1.0);
        $this->assertSame(10.0, (new SpendLedger)->total('sites:test'));
        $this->assertSame(1, DB::table('spend_ledger')->where('purpose', 'site_review')->count());
        $otherSession = $this->budget(session: 'sites:other');
        $otherSession->admit(1.0);
        $otherSession->record(0.1);
        $this->assertSame(0.1, (new SpendLedger)->total('sites:other'));
    }

    public function test_haiku_build_cap_is_a_quarter_and_reviewer_has_a_separate_purpose(): void
    {
        $build = $this->budget(model: 'claude-haiku-5-5');
        $this->refuses('page_budget_exceeded', fn () => $build->admit(0.250001));
        $build->admit(0.25);
        $build->record(0.25);
        $this->refuses('page_budget_exceeded', fn () => $this->budget(model: 'claude-haiku-5-5')->admit(0.01));
        $review = $this->budget(model: 'claude-haiku-5-5', purpose: 'site_review');
        $review->admit(0.3);
        $review->record(0.3);
        $this->assertSame(0.55, (new SpendLedger)->total('sites:test'));
    }

    public function test_a_crash_or_unknown_usage_never_refunds_an_admitted_call(): void
    {
        $this->budget()->admit(1.0);
        $this->refuses('page_budget_exceeded', fn () => $this->budget()->admit(0.01));
        $this->assertSame(1_000_000, DB::table('site_budget_calls')->sum('reserved_micros'));
        $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
    }

    public function test_costs_round_up_to_micros_and_overruns_are_recorded_before_refusal(): void
    {
        $budget = $this->budget();
        $budget->admit(0.0000011);
        $this->assertSame(2, DB::table('site_budget_calls')->value('reserved_micros'));
        $this->refuses('cost_exceeded_reservation', fn () => $budget->record(1.1));
        $this->assertSame(1.1, (new SpendLedger)->total('sites:test'));
        $this->refuses('page_budget_exceeded', fn () => $this->budget()->admit(0.01));
    }

    public function test_invalid_costs_unpriced_models_and_invalid_lifecycle_fail_closed(): void
    {
        $budget = $this->budget();
        foreach ([-1.0, NAN, INF] as $cost) {
            $this->refuses('invalid_cost', fn () => $budget->admit($cost));
        }
        $this->refuses('call_not_admitted', fn () => $budget->record(0.1));
        $this->refuses('model_price_unavailable', fn () => $this->budget(model: 'unknown')->admit(0.1));
        // A priced model whose family has no per-page cap still fails closed.
        // (Opus has one since 2026-11-13; the gap is made here, not assumed.)
        $opusCap = config('lab.budget.sites.per_page_usd.opus');
        config(['lab.budget.sites.per_page_usd.opus' => null]);
        $this->refuses('model_budget_unavailable', fn () => $this->budget(model: 'claude-opus-5-5')->admit(0.1));
        config(['lab.budget.sites.per_page_usd.opus' => $opusCap]);
        $budget->admit(0.5);
        $this->refuses('call_already_admitted', fn () => $budget->admit(0.1));
        $this->refuses('invalid_cost', fn () => $budget->record(NAN));
        $budget->record(0.1);
        $this->refuses('call_not_admitted', fn () => $budget->record(0.1));
        $this->assertSame(1, DB::table('spend_ledger')->count());
    }

    public function test_existing_ledger_costs_count_and_unpriced_history_blocks_admission(): void
    {
        $ledger = new SpendLedger;
        $ledger->record('sites:test', 'site_review', 'unknown', []);
        $this->refuses('unpriced_session', fn () => $this->budget()->admit(0.1));
        $ledger->recordCost('sites:other', 'site_review', 'claude-sonnet-5-5', 9.9, [], 'old-page');
        $this->refuses('session_budget_exceeded', fn () => $this->budget(session: 'sites:other')->admit(0.2));
    }

    public function test_failed_settlement_keeps_the_reservation_and_never_writes_half_a_bill(): void
    {
        $budget = $this->budget();
        $budget->admit(1.0);
        try {
            $budget->record(0.5, ['malformed' => NAN]);
            $this->fail('Invalid usage was persisted.');
        } catch (\JsonException) {
            $this->assertSame(0, DB::table('spend_ledger')->count());
        }
        $this->refuses('page_budget_exceeded', fn () => $this->budget()->admit(0.01));
        $budget->record(0.5, []);
        $this->assertSame(0.5, (new SpendLedger)->total('sites:test'));
    }

    public function test_empty_or_malformed_pricing_and_truncated_scope_keys_are_refused(): void
    {
        config(['lab.prices.models.claude-sonnet-5-5' => []]);
        $this->refuses('model_price_unavailable', fn () => $this->budget()->admit(0.1));
        $long = str_repeat('x', 65);
        $this->refuses('invalid_scope', fn () => new SiteSpendBudget($long, $long, 'claude-sonnet-5-5'));
        $this->refuses('invalid_scope', fn () => $this->budget(session: ''));
        $this->assertSame(0, DB::table('site_budget_calls')->count());
    }

    public function test_missing_or_invalid_site_caps_refuse_without_document_budget_fallback(): void
    {
        foreach ([[], ['session_usd' => '10'], ['session_usd' => 0], ['session_usd' => NAN],
            ['session_usd' => 10, 'per_page_usd' => []],
            ['session_usd' => 10, 'per_page_usd' => ['sonnet' => -1]],
            ['session_usd' => 10, 'per_page_usd' => ['sonnet' => INF]],
        ] as $caps) {
            config(['lab.budget.sites' => $caps]);
            $this->refuses('model_budget_unavailable', fn () => $this->budget()->admit(0.1));
        }
        $this->assertSame(0, DB::table('site_budget_calls')->count());
    }

    public function test_site_caps_have_one_authoritative_configuration(): void
    {
        config(['lab.budget.sites' => ['session_usd' => 0.5, 'per_page_usd' => ['sonnet' => 0.4]]]);
        $first = $this->budget();
        $this->refuses('page_budget_exceeded', fn () => $first->admit(0.5));
        $first->admit(0.4);
        $first->record(0.3);
        $this->refuses('session_budget_exceeded', fn () => $this->budget('page-2')->admit(0.3));
    }
}
