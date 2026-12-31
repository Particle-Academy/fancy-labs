<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteReservationCharges;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Tests\TestCase;

final class SiteTruncatedStreamTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_input_usage_without_message_stop_is_charged_at_the_reservation(): void
    {
        $this->assertMaximumForIncompleteStream(false);
    }

    public function test_provider_error_after_partial_input_usage_is_charged_at_the_reservation(): void
    {
        $this->assertMaximumForIncompleteStream(true);
    }

    private function assertMaximumForIncompleteStream(bool $providerError): void
    {
        Http::preventStrayRequests();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'partial', 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Interrupted before terminal usage.']],
        ];
        if ($providerError) {
            $events[] = ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Synthetic provider failure.']];
        }
        $body = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events));
        Http::fake(['api.anthropic.test/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('truncated-root', 'page', 'claude-sonnet-5-5'));
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        foreach ($loop->stream(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('offline fixture')]),
            $run, static function (): void {}, static function (): void {}) as $event) {
            // Consume the real handler's entire stream, including its error/end.
        }
        Http::assertSentCount(1);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
        $call = DB::table('site_budget_calls')->first();
        $this->assertGreaterThan(0, $call->reserved_micros);
        $this->assertSame($call->reserved_micros, $call->actual_micros);
        $usage = json_decode(DB::table('spend_ledger')->value('usage'), true);
        $this->assertFalse($usage['usage_known']);
        $this->assertSame('failed', $usage['outcome']);
        $this->assertSame('interrupted_stream_reserved_maximum', $usage['settlement']);
        $this->assertTrue($usage['cost_estimated']);
        $this->assertSame(0.0, $run->ledger->reservedCostUsd());
        $this->assertEqualsWithDelta($call->actual_micros / 1_000_000, SiteReservationCharges::forSession('truncated-root')['provider_error_usd'], 0.000001);
    }
}
