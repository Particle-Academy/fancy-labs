<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\SpendLedger;
use App\Lab\FlowTools;
use App\Lab\LabHarnessSessions;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Mcp\Facades\PrismMcp;
use RuntimeException;
use Tests\TestCase;

final class FlowRunBudgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_flow_build_harness_uses_its_own_run_cap_instead_of_the_document_cap(): void
    {
        Http::preventStrayRequests();
        config(['lab.budget.per_document_usd.sonnet' => 0.01, 'lab.budget.flows.per_run_usd.sonnet' => 2.50]);
        PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline native tools fixture.'));
        [, $context] = (new LabHarnessSessions)->open('flow_build', 'claude-sonnet-5', 'flow-budget', tools: FlowTools::resolve());
        $this->assertSame(2.50, $context->budget->maxCostUsd);
        $context->ledger->reserveCost($context->budget, 1.01);
        $this->expectException(RunNotPermitted::class);
        $context->ledger->reserveCost($context->budget, 1.50);
    }

    public static function tiers(): array
    {
        return [
            ['claude-haiku-5-5', 0.75],
            ['claude-haiku-4-5-20251001', 0.75],
            ['claude-sonnet-5', 2.50],
            ['claude-sonnet-5-5', 2.50],
            ['claude-opus-5', 5.00],
            ['claude-opus-5-5', 5.00],
            ['claude-fable-5-2', 10.00],
        ];
    }

    #[DataProvider('tiers')]
    public function test_flow_tier_defaults_keep_the_existing_session_and_document_caps(string $model, float $cap): void
    {
        $flow = (new SiteSpendBudget('flow-default', 'run', $model, 'flow_build'))->snapshot();
        $this->assertSame($cap, $flow['page_cap']);
        $this->assertSame(15.0, $flow['session_cap']);
        $this->assertSame(['sonnet' => 1.0, 'haiku' => 0.25, 'opus' => 1.5], config('lab.budget.per_document_usd'));
        $this->assertSame(1.0, SpendLedger::ceilingFor('claude-sonnet-5'));
        $this->assertSame(0.25, SpendLedger::ceilingFor('claude-haiku-5-5'));
        $this->assertSame(1.5, SpendLedger::ceilingFor('claude-opus-5'));
    }

    public function test_flow_runs_and_reviews_still_share_the_fifteen_dollar_session_cap(): void
    {
        $review = new SiteSpendBudget('shared-flow-budget', 'review', 'claude-sonnet-5', 'flow_review');
        $review->admit(14.0);
        $review->record(14.0);
        $first = new SiteSpendBudget('shared-flow-budget', 'run-1', 'claude-sonnet-5', 'flow_build');
        $first->admit(1.0);
        $first->record(0.50);
        $next = new SiteSpendBudget('shared-flow-budget', 'run-2', 'claude-sonnet-5', 'flow_build');
        try {
            $next->admit(0.500001);
            $this->fail('The flow allowance must not raise the shared session cap.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('session_budget_exceeded', $error->code());
        }
        $this->assertSame(14.5, (new SpendLedger)->total('shared-flow-budget'));
    }

    public function test_missing_or_invalid_flow_caps_refuse_without_document_fallback(): void
    {
        foreach ([null, 0, -1, NAN, INF, '2.50'] as $cap) {
            config(['lab.budget.flows.per_run_usd.sonnet' => $cap]);
            try {
                (new SiteSpendBudget('invalid-flow-cap', 'run', 'claude-sonnet-5', 'flow_build'))->assertConfigured();
                $this->fail('A malformed flow cap must not fall back to the document cap.');
            } catch (SiteBudgetRefused $error) {
                $this->assertSame('model_budget_unavailable', $error->code());
            }
        }
        $this->assertSame(0, DB::table('site_budget_calls')->count());
    }

    public function test_environment_overrides_change_only_the_selected_flow_caps(): void
    {
        $values = ['HAIKU' => '0.80', 'SONNET' => '3.25', 'OPUS' => '6.00', 'FABLE' => '11.00'];
        $saved = [];
        try {
            foreach ($values as $tier => $value) {
                $name = 'FLABS_FLOW_RUN_BUDGET_'.$tier;
                $saved[$name] = [getenv($name), array_key_exists($name, $_ENV), $_ENV[$name] ?? null,
                    array_key_exists($name, $_SERVER), $_SERVER[$name] ?? null];
                putenv($name.'='.$value);
                $_ENV[$name] = $_SERVER[$name] = $value;
            }
            $loaded = require config_path('lab.php');
            $this->assertSame(['haiku' => 0.80, 'sonnet' => 3.25, 'opus' => 6.00, 'fable' => 11.00], $loaded['budget']['flows']['per_run_usd']);
            $this->assertSame(['sonnet' => 1.0, 'haiku' => 0.25, 'opus' => 1.5], $loaded['budget']['per_document_usd']);
            $this->assertSame(15.0, $loaded['budget']['session_usd']);
            config(['lab.budget.flows' => $loaded['budget']['flows']]);
            $this->assertSame(3.25, (new SiteSpendBudget('override-flow-cap', 'run', 'claude-sonnet-5', 'flow_build'))->snapshot()['page_cap']);
        } finally {
            foreach ($saved as $name => [$process, $hadEnv, $env, $hadServer, $server]) {
                $process === false ? putenv($name) : putenv($name.'='.$process);
                if ($hadEnv) {
                    $_ENV[$name] = $env;
                } else {
                    unset($_ENV[$name]);
                }
                if ($hadServer) {
                    $_SERVER[$name] = $server;
                } else {
                    unset($_SERVER[$name]);
                }
            }
        }
    }
}
