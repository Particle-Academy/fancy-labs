<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Prism\Facades\Prism;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Tests\TestCase;

final class SiteTerminalUsageGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_terminal_stop_with_missing_final_usage_does_not_trust_partial_step_usage(): void
    {
        Http::preventStrayRequests();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'missing-final-usage', 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Output without a final usage block.']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_stop'],
        ];
        $body = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events));
        Http::fake(['api.anthropic.test/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('terminal-root', 'page', 'claude-sonnet-5-5'));
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        foreach ($loop->stream(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('offline fixture')]),
            $run, static function (): void {}, static function (): void {}) as $event) {
        }
        Http::assertSentCount(1);
        $call = DB::table('site_budget_calls')->first();
        $this->assertSame($call->reserved_micros, $call->actual_micros);
        $usage = json_decode(DB::table('spend_ledger')->value('usage'), true);
        $this->assertFalse($usage['usage_known']);
        $this->assertSame('failed', $usage['outcome']);
    }
}
