<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

final class SiteHarnessContextsTest extends TestCase
{
    use RefreshDatabase;

    public function test_context_rehydrates_spend_and_shares_one_root_across_build_and_review(): void
    {
        $account = new SiteSpendBudget('context-root', 'page', 'claude-sonnet-5-5');
        $account->admit(0.9);
        $account->record(0.8);
        $factory = new SiteHarnessContexts;
        $page = $factory->forAccount($account);
        $review = $factory->forAccount(new SiteSpendBudget('context-root', 'page', 'claude-sonnet-5-5', 'site_review'), maxSteps: 1);
        $this->assertSame($page->ledger, $review->ledger);
        $this->assertEquals(0.8, $page->ledger->costUsd());
        $this->assertEquals(1.0, $page->budget->maxCostUsd);
        $this->assertEquals(10.0, $review->budget->maxCostUsd);
        $this->assertSame(2048, $page->budget->maxOutputTokensPerCall);
        $calls = 0;
        try {
            $page->ledger->reserveCost($page->budget, 0.21);
            $calls++;
            $this->fail('Page call crossed cap.');
        } catch (RunNotPermitted) {
            $this->assertSame(0, $calls);
        }
        $this->assertSame(0.0, $page->ledger->reservedCostUsd());
    }

    public function test_crashed_worker_reservations_remain_reserved_and_later_settlement_is_reconciled(): void
    {
        $crashed = new SiteSpendBudget('context-root', 'other-page', 'claude-sonnet-5-5', 'site_review');
        $crashed->admit(8.0);
        $factory = new SiteHarnessContexts;
        $account = new SiteSpendBudget('context-root', 'page', 'claude-sonnet-5-5');
        $before = $factory->forAccount($account);
        $this->assertSame(0.0, $before->ledger->costUsd());
        $this->assertSame(8.0, $before->ledger->reservedCostUsd());
        // Other-page reservations consume the session, without being charged
        // a second time against this page's own one-dollar allowance.
        $this->assertEquals(9.0, $before->budget->maxCostUsd);
        $reservation = $before->ledger->reserveCost($before->budget, 0.5);
        $before->ledger->settleCost($reservation, 0.0); // no provider was run
        $crashed->record(7.0);
        $after = $factory->forAccount($account);
        $this->assertSame($before->ledger, $after->ledger);
        $this->assertSame(7.0, $after->ledger->costUsd());
        $this->assertSame(0.0, $after->ledger->reservedCostUsd());
        $this->assertEquals(8.0, $after->budget->maxCostUsd);
    }

    public function test_same_page_open_reservation_consumes_its_own_cap_exactly_once(): void
    {
        $pending = new SiteSpendBudget('context-root', 'page', 'claude-sonnet-5-5');
        $pending->admit(0.75);
        $context = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('context-root', 'page', 'claude-sonnet-5-5'));
        $context->ledger->reserveCost($context->budget, 0.25);
        $this->assertEquals(1.0, $context->ledger->reservedCostUsd());
        $this->expectException(RunNotPermitted::class);
        $context->ledger->reserveCost($context->budget, 0.000001);
    }

    public function test_new_worker_uses_the_durable_root_total_and_refuses_before_next_session_call(): void
    {
        $account = new SiteSpendBudget('context-root', 'prior', 'claude-sonnet-5-5', 'site_review');
        $account->admit(9.9);
        $account->record(9.9);
        $review = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('context-root', 'new', 'claude-sonnet-5-5', 'site_review'));
        $this->assertSame(9.9, $review->ledger->costUsd());
        $this->expectException(RunNotPermitted::class);
        $review->ledger->reserveCost($review->budget, 0.11);
    }

    public function test_published_harness_loop_refuses_a_continuation_before_the_second_provider_call(): void
    {
        config(['lab.budget.sites.per_page_usd.sonnet' => 0.03]);
        $context = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('sdk-loop', 'page', 'claude-sonnet-5-5'), maxOutput: 2000);
        $first = TextResponseFake::make()->withText('tool')->withFinishReason(FinishReason::ToolCalls)
            ->withToolCalls([new ToolCall('one', 'fixture', [])])->withToolResults([new ToolResult('one', 'fixture', [], 'ok')])
            ->withUsage(new Usage(1, 1, cost: 0.019));
        $fake = Prism::fake([$first, TextResponseFake::make()->withText('must not run')]);
        $generation = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]);
        $loop = new BudgetedCalls(CallBudget::forRun($context, 'anthropic', 'claude-sonnet-5-5', []));
        try {
            $loop->text($generation, $context, static function (): void {}, static function (): void {});
            $this->fail('SDK ran the call crossing its page ceiling.');
        } catch (RunNotPermitted) {
            $fake->assertCallCount(1);
            $this->assertSame(0.019, $context->ledger->costUsd());
            $this->assertSame(0.0, $context->ledger->reservedCostUsd());
        }
    }
}
