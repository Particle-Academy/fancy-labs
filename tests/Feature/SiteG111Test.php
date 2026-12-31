<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\GuardedSiteBudget;
use App\Lab\Sites\SiteBudgetAccount;
use App\Lab\Sites\SiteBudgetObserver;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteReservationCharges;
use App\Lab\Sites\SiteSpendBudget;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\BudgetedCalls;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

final class SiteG111Test extends TestCase
{
    use RefreshDatabase;

    public function test_stop_guard_blocks_next_admission_while_allowing_the_admitted_bill(): void
    {
        $stopped = false;
        $account = new GuardedSiteBudget(new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5'), function () use (&$stopped): void {
            if ($stopped) {
                throw new SiteRefused('rsi_phase_closed');
            }
        });
        $run = (new SiteHarnessContexts)->forAccount($account);
        $run->observer->reserving(new CallReservation('admitted', 'anthropic', 'claude-sonnet-5-5', 0.1, 'text'), $run);
        $stopped = true;
        $run->observer->settled(new CallSettlement('admitted', 0.01, true, new Usage(1, 1), 'completed'), $run);
        try {
            $run->observer->reserving(new CallReservation('stopped', 'anthropic', 'claude-sonnet-5-5', 0.1, 'text'), $run);
            $this->fail('Stopped RSI account admitted a new call.');
        } catch (CallRefused $error) {
            $this->assertSame('rsi_phase_closed', $error->code());
        }
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_inherited_observer_cannot_be_bypassed_by_an_unbound_context(): void
    {
        $bound = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5'));
        $unbound = new RunContext($bound->ledger, $bound->budget, pricing: $bound->pricing);
        $this->assertSame($bound->observer, $unbound->observer);
        $fake = Prism::fake();
        $loop = new BudgetedCalls(CallBudget::forRun($unbound, 'anthropic', 'claude-sonnet-5-5', []));
        try {
            $loop->text(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]),
                $unbound, static function (): void {}, static function (): void {});
            $this->fail('Unbound context should refuse.');
        } catch (RunNotPermitted $error) {
            $this->assertSame('invalid_scope', $error->code());
        }
        $fake->assertCallCount(0);
        $this->assertSame(0.0, $bound->ledger->reservedCostUsd());
        $this->assertDatabaseCount('site_budget_calls', 0);
    }

    public function test_sdk_success_settles_exactly_once_at_its_authoritative_usd(): void
    {
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5'));
        $fake = Prism::fake([TextResponseFake::make()->withText('done')->withUsage(new Usage(1000, 100, cost: 0.001234))]);
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        $loop->text(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]),
            $run, static function (): void {}, static function (): void {});
        $fake->assertCallCount(1);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertSame(1234, DB::table('site_budget_calls')->value('actual_micros'));
        $this->assertEquals(0.001234, DB::table('spend_ledger')->value('cost_usd'));
        $this->assertSame('completed', json_decode(DB::table('spend_ledger')->value('usage'), true)['outcome']);
        $this->assertSame(0.0, $run->ledger->reservedCostUsd());
    }

    public function test_sdk_provider_failure_settles_the_unknown_maximum_once(): void
    {
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5'));
        // A missing first fixture makes the fake provider throw after entry.
        $fake = Prism::fake([1 => TextResponseFake::make()]);
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        try {
            $loop->text(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]),
                $run, static function (): void {}, static function (): void {});
            $this->fail('The fixture provider should fail.');
        } catch (\Exception $error) {
            $this->assertSame('Could not find a response for the request', $error->getMessage());
        }
        $fake->assertCallCount(1);
        $this->assertUnknownMaximum($run, 'failed');
    }

    public function test_abandoning_the_sdk_stream_settles_the_unknown_maximum_once(): void
    {
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5'));
        $fake = Prism::fake([TextResponseFake::make()->withText('unfinished stream')]);
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        $stream = $loop->stream(Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]),
            $run, static function (): void {}, static function (): void {});
        $this->assertNotNull($stream->current()); // Crosses the provider boundary, before usage exists.
        $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        unset($stream);
        $fake->assertCallCount(1);
        $this->assertUnknownMaximum($run, 'abandoned');
    }

    private function assertUnknownMaximum(RunContext $run, string $outcome): void
    {
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
        $call = DB::table('site_budget_calls')->first();
        $this->assertGreaterThan(0, $call->reserved_micros);
        $this->assertSame($call->reserved_micros, $call->actual_micros);
        $usage = json_decode(DB::table('spend_ledger')->value('usage'), true);
        $this->assertSame($outcome, $usage['outcome']);
        $this->assertFalse($usage['usage_known']);
        $this->assertSame($outcome === 'abandoned' ? 'interrupted_stream_reserved_maximum' : 'reserved_maximum', $usage['settlement']);
        $this->assertSame($outcome === 'abandoned' ? 'stream' : 'text', $usage['kind']);
        $this->assertTrue($usage['cost_estimated']);
        $this->assertSame($call->call_key, $usage['call_id']);
        $this->assertSame(0.0, $run->ledger->reservedCostUsd());
        $bucket = $outcome === 'abandoned' ? 'reading_stopped_usd' : 'provider_error_usd';
        $this->assertEqualsWithDelta($call->actual_micros / 1_000_000, SiteReservationCharges::forSession('g111-root')[$bucket], 0.000001);
    }

    public function test_post_reservation_throw_rolls_back_db_and_observer_state_then_allows_retry(): void
    {
        $account = new class implements SiteBudgetAccount
        {
            private SiteSpendBudget $inner;

            public bool $fail = true;

            public function __construct()
            {
                $this->inner = new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5');
            }

            public function snapshot(): array
            {
                return $this->inner->snapshot();
            }

            public function admit(float $worstCaseUsd): void
            {
                $this->inner->admit($worstCaseUsd);
            }

            public function record(float $actualUsd, array $usage = []): void
            {
                $this->inner->record($actualUsd, $usage);
            }

            public function settleCall(string $callId, float $chargedUsd, array $usage = []): void
            {
                $this->inner->settleCall($callId, $chargedUsd, $usage);
            }

            public function reserveCall(string $callId, float $worstCaseUsd, Closure $onReserved): void
            {
                $this->inner->reserveCall($callId, $worstCaseUsd, function () use ($onReserved): void {
                    $onReserved();
                    if ($this->fail) {
                        throw new RuntimeException('private diagnostic must not escape');
                    }
                });
            }
        };
        $run = RunContext::root('g111-root', new RunBudget(2, maxCostUsd: 10));
        $observer = new SiteBudgetObserver($account, 'g111-root', 'claude-sonnet-5-5');
        $call = new CallReservation('retry', 'anthropic', 'claude-sonnet-5-5', 0.1, 'text');
        try {
            $observer->reserving($call, $run);
            $this->fail('Expected the partial reservation to fail.');
        } catch (CallRefused $error) {
            $this->assertSame('call_refused_by_host', $error->code());
            $this->assertStringNotContainsString('private diagnostic', $error->getMessage());
            $this->assertNull($error->getPrevious());
        }
        $this->assertDatabaseCount('site_budget_calls', 0);
        $this->assertDatabaseCount('spend_ledger', 0);
        $account->fail = false;
        $observer->reserving($call, $run);
        $observer->settled(new CallSettlement('retry', 0.01, true, new Usage(1, 1), 'completed'), $run);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_durable_session_cap_vetoes_a_stale_sdk_account_before_provider_call(): void
    {
        $this->assertDurableVeto('site_review', 9.99, 'session_budget_exceeded');
    }

    public function test_durable_page_cap_vetoes_a_stale_sdk_account_before_provider_call(): void
    {
        $this->assertDurableVeto('site_build', 0.99, 'page_budget_exceeded');
    }

    private function assertDurableVeto(string $purpose, float $spent, string $code): void
    {
        $account = new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5', $purpose);
        $run = (new SiteHarnessContexts)->forAccount($account, maxOutput: 2000);
        // Another worker spends AFTER this SDK context has read the DB totals.
        $other = new SiteSpendBudget('g111-root', 'page', 'claude-sonnet-5-5', $purpose);
        $other->admit($spent);
        $other->record($spent);
        $fake = Prism::fake([TextResponseFake::make()->withText('must not run')]);
        $generation = Prism::text()->using('anthropic', 'claude-sonnet-5-5')->withMessages([new UserMessage('fixture')]);
        $loop = new BudgetedCalls(CallBudget::forRun($run, 'anthropic', 'claude-sonnet-5-5', []));
        try {
            $loop->text($generation, $run, static function (): void {}, static function (): void {});
            $this->fail('The durable cap did not veto a provider request.');
        } catch (RunNotPermitted $error) {
            $this->assertSame($code, $error->code());
        }
        $fake->assertCallCount(0);
        $this->assertSame(0.0, $run->ledger->reservedCostUsd());
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertDatabaseCount('spend_ledger', 1);
    }
}
