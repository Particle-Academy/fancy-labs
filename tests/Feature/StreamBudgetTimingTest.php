<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\AdvanceSiteRsiJob;
use App\Jobs\RunLaneJob;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Docs\TokenCost;
use App\Lab\Feedback\LabBuildError;
use App\Lab\Sites\SiteBudgetObserver;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Spend\StreamTiming;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Exceptions\PrismStreamDeadlineExceededException;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\StreamDeadline;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;

final class StreamBudgetTimingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_long_stream_limit_is_eight_hundred_seconds(): void
    {
        $this->assertSame(800, config('prism.stream_deadline'));
    }

    public static function deadlines(): array
    {
        return [[0.5], [1], [400], [800], [1200], [86400]];
    }

    #[DataProvider('deadlines')]
    public function test_all_transport_and_worker_bounds_follow_the_configured_limit(float|int $deadline): void
    {
        config(['prism.stream_deadline' => $deadline]);
        $ttl = (int) ceil(max(2 * $deadline + 1, (float) config('prism.request_timeout'))) + 99;
        $this->assertSame($ttl, SiteSpendBudget::reservationTtlSeconds());
        $this->assertSame($ttl, (new RunLaneJob(1))->timeout);
        $this->assertSame($ttl, (new AdvanceSiteRsiJob('fixture'))->timeout);
        $this->assertSame($ttl + 1, StreamTiming::retryAfterSeconds());
        $this->assertSame($ttl + 1, StreamTiming::staleAfterSeconds(0));
        $queue = require base_path('config/queue.php');
        foreach (['database', 'redis', 'beanstalkd'] as $connection) {
            $this->assertGreaterThan($ttl, $queue['connections'][$connection]['retry_after']);
        }
        $harness = require base_path('config/prism-harness.php');
        $this->assertGreaterThanOrEqual($ttl + 1, $harness['agent']['lock_ttl']);
        $account = new SiteSpendBudget('timing-'.str_replace('.', '-', (string) $deadline), 'page', 'claude-sonnet-5-5');
        $account->reserveCall('call', 0.20, static fn () => null);
        $this->travel($ttl - 1)->seconds();
        $this->assertSame(0, $account->expireReservations());
        $this->travel(1)->seconds();
        $this->assertSame(1, $account->expireReservations());
        $this->assertSame(0, $account->expireReservations());
    }

    public static function interruptedOutcomes(): array
    {
        return [['failed'], ['abandoned']];
    }

    public static function disabledDeadlines(): array
    {
        return [[0], ['0']];
    }

    #[DataProvider('disabledDeadlines')]
    public function test_disabled_deadlines_keep_sdk_syntax_but_refuse_paid_admission(int|string $deadline): void
    {
        config(['prism.stream_deadline' => $deadline]);
        $this->assertNull(StreamDeadline::secondsFrom([]));
        $this->assertGreaterThan(0, (new RunLaneJob(1))->timeout, 'Free references remain runnable.');
        try {
            (new SiteSpendBudget('disabled', 'page', 'claude-sonnet-5-5'))->reserveCall('call', 0.20, static fn () => null);
            $this->fail('An unbounded paid transfer cannot have a safe reservation.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('finite_stream_deadline_required', $error->code());
            $this->assertStringContainsString('reservation cannot expire during an unbounded stream', $error->getMessage());
        }
        $this->assertDatabaseCount('site_budget_calls', 0);
    }

    #[DataProvider('interruptedOutcomes')]
    public function test_partial_stream_usage_consumes_the_reserved_maximum_once(string $outcome): void
    {
        config(['lab.budget.sites.per_page_usd.sonnet' => 0.25]);
        $context = RunContext::root('partial-root', new RunBudget(20, maxCostUsd: 10, maxOutputTokensPerCall: 100));
        $observer = new SiteBudgetObserver(new SiteSpendBudget('partial-root', 'page', 'claude-sonnet-5-5'), 'partial-root', 'claude-sonnet-5-5');
        $observer->reserving(new CallReservation('partial', 'anthropic', 'claude-sonnet-5-5', 0.20, 'stream'), $context);
        $context->ledger->recordCost(0.017);
        $observer->settled(new CallSettlement('partial', 0.017, true, new Usage(1000, 1, cost: 0.017), $outcome), $context);
        $row = DB::table('spend_ledger')->first();
        $this->assertEquals(0.20, $row->cost_usd);
        $this->assertEquals(0.20, $context->ledger->costUsd());
        $this->assertSame(200000, DB::table('site_budget_calls')->value('actual_micros'));
        $usage = json_decode($row->usage, true);
        $this->assertTrue($usage['cost_estimated']);
        $this->assertFalse($usage['usage_known']);
        $this->assertSame('interrupted_stream_reserved_maximum', $usage['settlement']);
        $this->assertSame(0.017, $usage['sdk_charged_usd']);
        try {
            $observer->reserving(new CallReservation('next', 'anthropic', 'claude-sonnet-5-5', 0.10, 'stream'), $context);
            $this->fail('The partial bill must not free room for another paid call.');
        } catch (CallRefused $error) {
            $this->assertSame('page_budget_exceeded', $error->code());
        }
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_completed_streams_keep_actual_usage(): void
    {
        $context = RunContext::root('completed-root', new RunBudget(20, maxCostUsd: 10, maxOutputTokensPerCall: 100));
        $observer = new SiteBudgetObserver(new SiteSpendBudget('completed-root', 'page', 'claude-sonnet-5-5'), 'completed-root', 'claude-sonnet-5-5');
        $observer->reserving(new CallReservation('complete', 'anthropic', 'claude-sonnet-5-5', 0.20, 'stream'), $context);
        $context->ledger->recordCost(0.017);
        $observer->settled(new CallSettlement('complete', 0.017, true, new Usage(1000, 1, cost: 0.017), 'completed'), $context);
        $this->assertEquals(0.017, DB::table('spend_ledger')->value('cost_usd'));
        $this->assertEquals(0.017, $context->ledger->costUsd());
    }

    public function test_a_larger_partial_bill_is_never_reduced_to_the_reservation(): void
    {
        $context = RunContext::root('overrun-root', new RunBudget(20, maxCostUsd: 10, maxOutputTokensPerCall: 100));
        $observer = new SiteBudgetObserver(new SiteSpendBudget('overrun-root', 'page', 'claude-sonnet-5-5'), 'overrun-root', 'claude-sonnet-5-5');
        $observer->reserving(new CallReservation('overrun', 'anthropic', 'claude-sonnet-5-5', 0.20, 'stream'), $context);
        $context->ledger->recordCost(0.25);
        try {
            $observer->settled(new CallSettlement('overrun', 0.25, true, new Usage(1000, 1, cost: 0.25), 'failed'), $context);
            $this->fail('A bill above the reservation must refuse continuation.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('cost_exceeded_reservation', $error->code());
        }
        $this->assertEquals(0.25, DB::table('spend_ledger')->value('cost_usd'));
        $this->assertEquals(0.25, $context->ledger->costUsd());
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public static function documentCases(): array
    {
        return [['partial'], ['missing'], ['exception'], ['completed']];
    }

    #[DataProvider('documentCases')]
    public function test_document_streams_book_their_admitted_worst_case_when_interrupted(string $case): void
    {
        config(['lab.budget.per_document_usd.sonnet' => 0.50]);
        PrismHarness::getFacadeRoot();
        $events = $case === 'missing' ? [] : [new StepFinishEvent('step', 0, new Usage(1000, 1, cost: 0.017), finishReason: FinishReason::Stop)];
        if ($case !== 'exception') {
            $events[] = $case === 'completed'
                ? new StreamEndEvent('end', 0, FinishReason::Stop, new Usage(1000, 1, cost: 0.017))
                : new ErrorEvent('deadline', 0, 'stream_deadline_exceeded', 'Fixture stream deadline exceeded.', false);
        }
        $this->app->instance(AgentRuntime::class, new class($events, $case === 'exception')
        {
            public function __construct(private readonly array $events, private readonly bool $throwDeadline) {}

            public function stream(mixed $session, string $prompt, ?array $toolNames = null, mixed $context = null): Generator
            {
                yield from $this->events;
                if ($this->throwDeadline) {
                    throw new PrismStreamDeadlineExceededException(800, 801);
                }
            }
        });
        $artifacts = new Artifacts(storage_path('framework/testing/stream-budget-'.bin2hex(random_bytes(4))));
        try {
            $runner = new DocLabRunner($artifacts);
            (new \ReflectionProperty($runner, 'model'))->setValue($runner, 'claude-sonnet-5-5');
            $test = LabTest::fromRow((new LabTests)->findBySlug('quarterly-revenue-workbook'));
            try {
                (new \ReflectionMethod($runner, 'build'))->invoke($runner, $test);
                $this->assertSame('completed', $case);
            } catch (LabBuildError|PrismStreamDeadlineExceededException $error) {
                $this->assertNotSame('completed', $case);
                if ($error instanceof PrismStreamDeadlineExceededException) {
                    $this->assertSame('stream_deadline_exceeded', $error->code());
                } else {
                    $this->assertStringContainsString('stream_deadline_exceeded', $error->getMessage());
                }
            }
            $this->assertDatabaseCount('spend_ledger', 1);
            $row = DB::table('spend_ledger')->first();
            $usage = json_decode($row->usage, true);
            if ($case === 'completed') {
                $this->assertEquals(TokenCost::of('claude-sonnet-5-5', (new Usage(1000, 1, cost: 0.017))->toArray()), (float) $row->cost_usd);
                $this->assertFalse($usage['cost_estimated'] ?? false);
            } else {
                $this->assertEquals(0.50, $row->cost_usd);
                $this->assertEquals(0.50, $row->reserved_usd);
                $this->assertTrue($usage['cost_estimated']);
                $this->assertSame('interrupted_stream_reserved_maximum', $usage['settlement']);
            }
        } finally {
            @rmdir($artifacts->directory());
        }
    }
}
