<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\SpendLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

/**
 * The spend ledger and the owner's hard budget (document-builder plan 1.8).
 */
final class SpendLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_records_the_cost_it_computed_and_totals_a_session(): void
    {
        $ledger = new SpendLedger;

        $first = $ledger->record('s1', 'review', 'claude-sonnet-5-5', ['prompt_tokens' => 100_000, 'completion_tokens' => 20_000]);
        $ledger->record('s1', 'build', 'claude-haiku-5-5', ['prompt_tokens' => 100_000, 'completion_tokens' => 20_000]);
        $ledger->record('other', 'build', 'claude-sonnet-5-5', ['prompt_tokens' => 1_000_000]);

        $this->assertSame(0.4, $first);
        $this->assertSame(0.42, $ledger->total('s1'), 'sessions must not bleed into each other');
    }

    public function test_an_unpriced_call_is_counted_as_a_gap_not_as_free(): void
    {
        $ledger = new SpendLedger;
        $ledger->record('s2', 'build', 'mystery-model', ['prompt_tokens' => 5]);

        $this->assertSame(1, $ledger->unpriced('s2'));
    }

    public function test_the_session_budget_stops_a_call_that_would_exceed_it(): void
    {
        config(['lab.budget.session_usd' => 1.0]);
        $ledger = new SpendLedger;
        $ledger->record('s3', 'build', 'claude-sonnet-5-5', ['prompt_tokens' => 400_000]); // $0.80

        $ledger->assertRoomFor('s3', 0.15); // fits: $0.20 left

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('would exceed it');
        $ledger->assertRoomFor('s3', 0.25);
    }

    public function test_per_document_ceilings_follow_the_model_family(): void
    {
        $this->assertSame(1.0, SpendLedger::ceilingFor('claude-sonnet-5-5'));
        $this->assertSame(0.25, SpendLedger::ceilingFor('claude-haiku-5-5'));
        $this->assertSame(1.5, SpendLedger::ceilingFor('claude-opus-5-5'));
        $this->assertNull(SpendLedger::ceilingFor('gpt-something'));
    }
}
