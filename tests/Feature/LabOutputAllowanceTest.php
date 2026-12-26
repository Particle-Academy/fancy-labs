<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\LabHarnessSessions;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

final class LabOutputAllowanceTest extends TestCase
{
    use RefreshDatabase;

    public static function models(): array
    {
        return array_map(static fn (string $model): array => [$model], [
            'claude-sonnet-5', 'claude-sonnet-5-5', 'claude-haiku-5-5',
            'claude-haiku-4-5-20251001', 'claude-opus-5', 'claude-opus-5-5', 'claude-fable-5-2',
        ]);
    }

    #[DataProvider('models')]
    public function test_default_leaves_room_for_thinking_and_a_reply_without_changing_spend_caps(string $model): void
    {
        Http::preventStrayRequests();
        [$session, $context] = (new LabHarnessSessions)->open('reference_describer', $model, 'output-default');
        $this->assertSame(16384, $context->budget->maxOutputTokensPerCall);
        $this->assertSame(15.0, $context->budget->maxCostUsd);
        $fake = Prism::fake([TextResponseFake::make()->withText('done')->withUsage(new Usage(10, 10))]);
        app(AgentRuntime::class)->send($session, 'offline fixture', toolNames: [], context: $context);
        $fake->assertRequest(fn (array $requests) => $this->assertSame(16384, $requests[0]->maxTokens()));
    }

    public function test_configuration_reaches_the_provider_through_the_parent_budget(): void
    {
        config(['lab.max_output_tokens_per_call' => 24576]);
        [$session, $context] = (new LabHarnessSessions)->open('reference_describer', 'claude-sonnet-5', 'output-override');
        $this->assertSame(24576, $context->budget->maxOutputTokensPerCall);
        $fake = Prism::fake([TextResponseFake::make()->withText('done')->withUsage(new Usage(10, 10))]);
        app(AgentRuntime::class)->send($session, 'offline fixture', toolNames: [], context: $context);
        $fake->assertRequest(fn (array $requests) => $this->assertSame(24576, $requests[0]->maxTokens()));
    }

    public function test_output_allowance_never_exceeds_the_models_actual_output_limit(): void
    {
        config(['lab.max_output_tokens_per_call' => 200000]);
        foreach (['claude-sonnet-5' => 128000, 'claude-haiku-4-5-20251001' => 64000] as $model => $maximum) {
            [, $context] = (new LabHarnessSessions)->open('reference_describer', $model, 'model-maximum');
            $this->assertSame($maximum, $context->budget->maxOutputTokensPerCall);
        }
    }

    public function test_child_can_request_less_but_cannot_evade_the_configured_parent_output_bound(): void
    {
        config(['lab.max_output_tokens_per_call' => 8192]);
        $factory = new SiteHarnessContexts;
        $account = new SiteSpendBudget('output-root', 'page', 'claude-sonnet-5');
        $small = $factory->forAccount($account, maxOutput: 1024);
        $large = $factory->forAccount($account, maxOutput: 16384);
        $this->assertSame(1024, $small->budget->maxOutputTokensPerCall);
        $this->assertSame(8192, $large->budget->maxOutputTokensPerCall);
        $this->assertSame($small->ledger, $large->ledger);
        $this->assertSame(1.0, $large->budget->maxCostUsd);
    }

    public function test_invalid_output_configuration_refuses_before_a_provider_call(): void
    {
        config(['lab.max_output_tokens_per_call' => 0]);
        $fake = Prism::fake();
        try {
            (new LabHarnessSessions)->open('reference_describer', 'claude-sonnet-5', 'invalid-output');
            $this->fail('An invalid output allowance must fail closed.');
        } catch (SiteBudgetRefused $e) {
            $this->assertSame('invalid_scope', $e->code());
            $fake->assertCallCount(0);
        }
    }

    public function test_larger_output_reservation_still_refuses_before_crossing_the_original_cash_cap(): void
    {
        config(['lab.budget.session_usd' => 0.10]);
        [$session, $context] = (new LabHarnessSessions)->open('reference_describer', 'claude-sonnet-5', 'cash-cap');
        $this->assertSame(0.10, $context->budget->maxCostUsd);
        $fake = Prism::fake([TextResponseFake::make()->withText('must not run')]);
        try {
            app(AgentRuntime::class)->send($session, 'offline fixture', toolNames: [], context: $context);
            $this->fail('A 16K output reservation cannot fit the unchanged ten-cent cash cap.');
        } catch (RunNotPermitted) {
            $fake->assertCallCount(0);
        }
    }
}
