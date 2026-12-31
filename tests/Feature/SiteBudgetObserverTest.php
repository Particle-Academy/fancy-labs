<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteBudgetObserver;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Streaming\DeadlineStream;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

final class SiteBudgetObserverTest extends TestCase
{
    use RefreshDatabase;

    private function context(string $root = 'observer-root'): RunContext
    {
        return RunContext::root($root, new RunBudget(20, maxCostUsd: 10, maxOutputTokensPerCall: 100));
    }

    public function test_completed_zero_cost_or_usage_without_input_consumes_the_reserved_maximum(): void
    {
        foreach ([[new Usage(0, 1, cost: 0.01), 0.01, 'failed', true], [new Usage(1, 1, cost: 0), 0.0, 'completed', true],
            [new Usage(0, 0), 0.08, 'completed', false]] as $i => [$usage, $charged, $outcome, $known]) {
            $context = $this->context();
            $observer = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'page-'.$i, 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
            $observer->reserving($this->reservation('zero-'.$i, 0.08), $context);
            // The real SDK settles its own ledger before invoking the host.
            $context->ledger->recordCost($charged);
            $observer->settled(new CallSettlement('zero-'.$i, $charged, $known, $usage, $outcome), $context);
            $this->assertEquals(0.08, $context->ledger->costUsd());
        }
        $this->assertDatabaseCount('spend_ledger', 3);
        foreach (DB::table('site_budget_calls')->get() as $call) {
            $this->assertSame($call->reserved_micros, $call->actual_micros);
        }
        foreach (DB::table('spend_ledger')->get() as $bill) {
            $this->assertSame('zero_usage_reserved_maximum', json_decode($bill->usage, true)['settlement']);
        }
    }

    public function test_reservation_expiry_exceeds_the_real_provider_request_timeout_with_margin(): void
    {
        $timeout = config('prism.request_timeout');
        $this->assertIsInt($timeout);
        $this->assertGreaterThan(0, $timeout);
        $this->assertGreaterThan($timeout + 60, SiteSpendBudget::reservationTtlSeconds(),
            'Expiry needs at least 60 seconds beyond Prism request_timeout; queue alarms are unavailable on this host.');
    }

    public function test_configured_stream_deadline_leaves_settlement_margin_before_reservation_expiry(): void
    {
        $deadline = config('prism.stream_deadline');
        $this->assertSame(800, $deadline, 'Long lab generations need a finite deadline beyond the SDK default of 300 seconds.');
        // Core 0.156 may finish a blocking header/read wait after the deadline:
        // its documented conservative bound is twice the deadline plus one second.
        $latestReturn = 2 * $deadline + 1;
        $this->assertGreaterThan($latestReturn + 60, SiteSpendBudget::reservationTtlSeconds(),
            'A still-running stream must not be charged as an abandoned reservation.');
    }

    public function test_stream_deadline_failure_can_settle_once_before_its_reservation_expires(): void
    {
        $this->assertSame(800, config('prism.stream_deadline'));
        $account = new SiteSpendBudget('deadline-root', 'page', 'claude-sonnet-5-5');
        $account->reserveCall('deadline-step', 0.20, static fn () => null);
        $this->travel(2 * config('prism.stream_deadline') + 1)->seconds();
        $this->assertSame(0, $account->expireReservations());
        $this->travel(60)->seconds();
        $this->assertSame(0, $account->expireReservations());
        $account->settleCall('deadline-step', 0.20, ['outcome' => 'failed', 'reason' => 'stream_deadline_exceeded']);
        $this->travel(120)->seconds();
        $this->assertSame(0, $account->expireReservations(), 'A settled failed step must not be charged twice.');
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertSame(200000, DB::table('site_budget_calls')->value('actual_micros'));
    }

    public function test_stream_deadline_allows_a_long_step_then_closes_it_without_a_retry(): void
    {
        $elapsed = 0.0;
        StreamDeadline::useClock(static function () use (&$elapsed): float {
            return $elapsed;
        });
        try {
            $deadline = StreamDeadline::fromOptions([]);
            $this->assertSame(800.0, $deadline->seconds);
            $stream = new DeadlineStream(Utils::streamFor('long response'), $deadline);
            $elapsed = 501.0;
            $this->assertSame('l', $stream->read(1), 'A live long generation is not cut at the old 400-second limit.');
            $elapsed = 801.0;
            try {
                $stream->read(1);
                $this->fail('The configured deadline must stop the stream.');
            } catch (PrismStreamDeadlineExceededException $failure) {
                $this->assertSame('stream_deadline_exceeded', $failure->code());
                $this->assertFalse($stream->isReadable());
                $retry = StreamDeadline::retryArguments([3, 0, static fn () => true]);
                $this->assertFalse($retry[2]($failure), 'A deadline failure cannot start a fresh paid attempt.');
            }
        } finally {
            StreamDeadline::useClock(null);
        }
    }

    public function test_crashed_reservation_expiry_is_registered_with_the_normal_host_scheduler(): void
    {
        $events = array_values(array_filter(app(Schedule::class)->events(), static fn ($event): bool => str_contains($event->command ?? '', 'sites:budget-expire')));
        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events[0]->expression);
        $this->assertTrue($events[0]->withoutOverlapping);
    }

    private function reservation(string $id, float $worst, string $provider = 'anthropic', string $model = 'claude-sonnet-5-5'): CallReservation
    {
        return new CallReservation($id, $provider, $model, $worst, 'text');
    }

    private function settlement(string $id, float $charged, ?Usage $usage): CallSettlement
    {
        return new CallSettlement($id, $charged, $usage !== null, $usage, $usage === null ? 'failed' : 'completed');
    }

    public function test_the_real_published_observer_is_idempotent_for_the_same_call_id(): void
    {
        $observer = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'page', 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
        $this->assertInstanceOf(CallCostObserver::class, $observer);
        $call = $this->reservation('same-call', 0.1);
        $context = $this->context();
        $observer->reserving($call, $context);
        $observer->reserving($call, $context);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $observer->settled($this->settlement('same-call', 0.02, new Usage(1, 1, cost: 0.02)), $context);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_page_cap_refuses_the_next_fake_provider_call_before_it_runs(): void
    {
        config(['lab.budget.sites.per_page_usd.sonnet' => 0.10]);
        $observer = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'page', 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
        $calls = 0;
        $context = $this->context();
        $observer->reserving($this->reservation('first', 0.07), $context);
        $calls++;
        $observer->settled($this->settlement('first', 0.06, new Usage(1, 1, cost: 0.06)), $context);
        try {
            $observer->reserving($this->reservation('second', 0.05), $context);
            $calls++;
            $this->fail('The provider crossed the page ceiling.');
        } catch (CallRefused $error) {
            $this->assertSame('page_budget_exceeded', $error->code());
        }
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
    }

    public function test_shared_root_across_workers_and_purposes_refuses_before_provider(): void
    {
        config(['lab.budget.sites.session_usd' => 0.10]);
        $context = $this->context();
        $first = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'a', 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
        $first->reserving($this->reservation('a', 0.08), $context);
        $first->settled($this->settlement('a', 0.07, new Usage(1, 1, cost: 0.07)), $context);
        $second = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'b', 'claude-sonnet-5-5', 'site_review'), 'observer-root', 'claude-sonnet-5-5');
        $calls = 0;
        try {
            $second->reserving($this->reservation('b', 0.04), $this->context());
            $calls++;
            $this->fail('A fresh worker reset the shared root account.');
        } catch (CallRefused $error) {
            $this->assertSame('session_budget_exceeded', $error->code());
        }
        $this->assertSame(0, $calls);
        $this->assertDatabaseCount('site_budget_calls', 1);
    }

    public function test_unknown_failure_settles_reserved_maximum_with_explicit_provenance(): void
    {
        $context = $this->context();
        $observer = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'a', 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
        $observer->reserving($this->reservation('unknown', 0.08), $context);
        $observer->settled($this->settlement('unknown', 0.08, null), $context);
        $this->assertSame(80000, DB::table('site_budget_calls')->value('actual_micros'));
        $row = DB::table('spend_ledger')->first();
        $this->assertEquals(0.08, $row->cost_usd);
        $this->assertStringContainsString('reserved_maximum', $row->usage);
    }

    public function test_wrong_scope_and_duplicate_settlement_cannot_bill_another_call(): void
    {
        $context = $this->context();
        $observer = new SiteBudgetObserver(new SiteSpendBudget('observer-root', 'a', 'claude-sonnet-5-5'), 'observer-root', 'claude-sonnet-5-5');
        foreach ([['anthropic', 'claude-haiku-5-5', $context], ['other', 'claude-sonnet-5-5', $context], ['openrouter', 'claude-sonnet-5-5', $context], ['anthropic', 'claude-sonnet-5-5', $this->context('wrong')]] as [$provider, $model, $scope]) {
            try {
                $observer->reserving($this->reservation('bad', 0.01, $provider, $model), $scope);
                $this->fail('Wrong scope admitted.');
            } catch (CallRefused $error) {
                $this->assertSame('invalid_scope', $error->code());
            }
        }
        $observer->reserving($this->reservation('good', 0.10), $context);
        $observer->settled($this->settlement('good', 0.012345, new Usage(100000, 10, cost: 0.456)), $context);
        try {
            $observer->settled($this->settlement('good', 0.012345, null), $context);
            $this->fail('Duplicate bill accepted.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('call_not_admitted', $error->code());
        }
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertEquals(0.012345, DB::table('spend_ledger')->value('cost_usd'));
    }

    public function test_expired_crash_reservations_are_charged_at_maximum_once_and_keep_original_scope(): void
    {
        $crashed = new SiteSpendBudget('observer-root', 'old', 'claude-haiku-5-5', 'site_review');
        $crashed->admit(0.20);
        $this->travel(SiteSpendBudget::reservationTtlSeconds() - 1)->seconds();
        $fresh = new SiteSpendBudget('observer-root', 'new', 'claude-sonnet-5-5');
        $this->assertSame(0, $fresh->expireReservations());
        $this->travel(1)->seconds();
        $this->assertSame(1, $fresh->expireReservations());
        $this->assertSame(0, $fresh->expireReservations());
        $this->assertSame(200000, DB::table('site_budget_calls')->value('actual_micros'));
        $row = DB::table('spend_ledger')->first();
        $this->assertSame('site_review', $row->purpose);
        $this->assertSame('claude-haiku-5-5', $row->model);
        $this->assertSame('old', $row->subject);
        $this->assertStringContainsString('expired_reserved_maximum', $row->usage);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_expiry_charge_survives_a_later_admission_refusal(): void
    {
        $crashed = new SiteSpendBudget('observer-root', 'page', 'claude-sonnet-5-5');
        $crashed->admit(0.80);
        $this->travel(SiteSpendBudget::reservationTtlSeconds())->seconds();
        try {
            (new SiteSpendBudget('observer-root', 'page', 'claude-sonnet-5-5'))->admit(0.30);
            $this->fail('Expired maximum was refunded.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('page_budget_exceeded', $error->code());
        }
        $this->assertSame(800000, DB::table('site_budget_calls')->value('actual_micros'));
        $this->assertEquals(0.8, DB::table('spend_ledger')->value('cost_usd'));
        $this->artisan('sites:budget-expire', ['--limit' => '0'])->assertExitCode(2);
        $this->artisan('sites:budget-expire')->assertExitCode(0);
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_expiry_command_reconciles_idle_sessions_with_a_bounded_batch(): void
    {
        (new SiteSpendBudget('idle-a', 'a', 'claude-sonnet-5-5'))->admit(0.1);
        (new SiteSpendBudget('idle-b', 'b', 'claude-sonnet-5-5'))->admit(0.1);
        $this->travel(SiteSpendBudget::reservationTtlSeconds())->seconds();
        $this->artisan('sites:budget-expire', ['--limit' => '1'])->assertExitCode(0);
        $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->artisan('sites:budget-expire')->assertExitCode(0);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertDatabaseCount('spend_ledger', 2);
    }
}
