<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Feedback\LabBuildError;
use App\Lab\FlowTools;
use App\Lab\Outcome;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\WatchedBuild;
use Closure;
use Generator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\AgentRuntime;
use Prism\Harness\Facades\PrismHarness;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StepFinishEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

final class ProviderFinishVerdictsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public static function badEnds(): array
    {
        return array_combine(
            array_map(static fn (FinishReason $reason): string => $reason->value, self::badReasons()),
            array_map(static fn (FinishReason $reason): array => [$reason], self::badReasons()),
        );
    }

    private static function badReasons(): array
    {
        return [FinishReason::Refusal, FinishReason::Pause, FinishReason::Other, FinishReason::ContentFilter, FinishReason::Error, FinishReason::Unknown, FinishReason::Length];
    }

    public static function goodEnds(): array
    {
        return ['normal stop' => [FinishReason::Stop], 'tool step' => [FinishReason::ToolCalls]];
    }

    #[DataProvider('goodEnds')]
    public function test_a_judgeable_flow_end_keeps_its_existing_behaviour(FinishReason $reason): void
    {
        $drained = false;
        $this->stream($this->ending($reason), $drained);
        $result = (new WatchedBuild)->run($this->flow(), $this->tools(), RunLog::start('good-flow-ending'));
        $this->assertNull($result['exception']);
        $this->assertTrue($drained);
    }

    #[DataProvider('badEnds')]
    public function test_a_bad_flow_end_has_no_build_verdict_and_drains_the_sdk(FinishReason $reason): void
    {
        $drained = false;
        $this->stream($this->ending($reason), $drained);
        $result = (new WatchedBuild)->run($this->flow(), $this->tools(), RunLog::start('bad-flow-ending'));
        $this->assertInstanceOf(LabBuildError::class, $result['exception']);
        $this->assertNull($result['exported']);
        $this->assertFalse($result['refused'], 'A provider ending is not a verdict about the brief or its tools.');
        $this->assertTrue($drained, 'Drain the runtime before surfacing a failure.');
    }

    #[DataProvider('badEnds')]
    public function test_a_bad_document_end_is_not_a_finished_document_build(FinishReason $reason): void
    {
        $drained = false;
        $this->stream($this->ending($reason), $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertInstanceOf(LabBuildError::class, $report->labError);
            $this->assertSame(Outcome::Unknown, $report->semantic->outcome);
            $this->assertStringContainsString('did not complete', $report->structural->reasoning);
            $this->assertNull($report->artifactPath);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    public function test_a_filtered_flow_end_cannot_be_overwritten_by_a_later_stop(): void
    {
        $drained = false;
        $this->stream([
            new StreamEndEvent('filtered', 0, FinishReason::ContentFilter, new Usage(10, 2)),
            new StreamEndEvent('later', 0, FinishReason::Stop, new Usage(10, 2)),
        ], $drained);
        $result = (new WatchedBuild)->run($this->flow(), $this->tools(), RunLog::start('sticky-filter'));
        $this->assertInstanceOf(LabBuildError::class, $result['exception']);
        $this->assertStringContainsString('content-filter', $result['error']);
        $this->assertTrue($drained);
    }

    public function test_a_document_error_drains_and_is_not_overwritten_by_a_stop(): void
    {
        $drained = false;
        $this->stream([
            new ErrorEvent('error', 0, 'invented-error', 'Invented provider error.', true),
            new StepFinishEvent('step', 0, new Usage(10, 2), finishReason: FinishReason::Stop),
            new StreamEndEvent('end', 0, FinishReason::Stop, new Usage(10, 2)),
        ], $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertInstanceOf(LabBuildError::class, $report->labError);
            $this->assertStringContainsString('invented-error', $report->labError->getMessage());
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    public function test_a_filtered_document_end_cannot_be_overwritten_by_a_later_stop(): void
    {
        $drained = false;
        $this->stream([
            new StreamEndEvent('filtered', 0, FinishReason::ContentFilter, new Usage(10, 2)),
            new StreamEndEvent('later', 0, FinishReason::Stop, new Usage(10, 2)),
        ], $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertInstanceOf(LabBuildError::class, $report->labError);
            $this->assertStringContainsString('content-filter', $report->labError->getMessage());
            $this->assertSame(Outcome::Unknown, $report->semantic->outcome);
            $this->assertNull($report->artifactPath);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    #[DataProvider('goodEnds')]
    public function test_a_normal_flow_end_without_usage_is_unknown(FinishReason $reason): void
    {
        $drained = false;
        $this->stream([
            new StepFinishEvent('step', 0, new Usage(10, 2), finishReason: $reason),
            new StreamEndEvent('end', 0, $reason),
        ], $drained);
        $result = (new WatchedBuild)->run($this->flow(), $this->tools(), RunLog::start('flow-missing-usage'));
        $this->assertInstanceOf(LabBuildError::class, $result['exception']);
        $this->assertStringContainsString('unknown', $result['exception']->getMessage());
        $this->assertNull($result['exported']);
        $this->assertFalse($result['refused']);
        $this->assertTrue($drained);
    }

    #[DataProvider('goodEnds')]
    public function test_a_normal_document_end_without_usage_is_unknown(FinishReason $reason): void
    {
        $drained = false;
        $this->stream([
            new StepFinishEvent('step', 0, new Usage(10, 2), finishReason: $reason),
            new StreamEndEvent('end', 0, $reason),
        ], $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertInstanceOf(LabBuildError::class, $report->labError);
            $this->assertStringContainsString('unknown', $report->labError->getMessage());
            $this->assertSame(Outcome::Unknown, $report->semantic->outcome);
            $this->assertNull($report->artifactPath);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    public function test_an_intermediate_pause_can_continue_to_a_normal_finish(): void
    {
        $drained = false;
        $this->stream([
            new StepFinishEvent('pause-step', 0, new Usage(10, 2), finishReason: FinishReason::Pause),
            new StreamEndEvent('pause', 0, FinishReason::Pause, new Usage(10, 2)),
            ...$this->ending(FinishReason::Stop),
        ], $drained);
        $result = (new WatchedBuild)->run($this->flow(), $this->tools(), RunLog::start('continued-pause'));
        $this->assertNull($result['exception']);
        $this->assertTrue($drained);
    }

    #[DataProvider('goodEnds')]
    public function test_a_normal_document_finish_still_reaches_the_writer_check(FinishReason $reason): void
    {
        $drained = false;
        $this->stream($this->ending($reason), $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertNull($report->labError);
            $this->assertStringContainsString('finished without ever calling the writer', $report->structural->reasoning);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    public function test_a_document_pause_can_continue_to_stop(): void
    {
        $drained = false;
        $this->stream([new StreamEndEvent('pause', 0, FinishReason::Pause, new Usage(10, 2)), ...$this->ending(FinishReason::Stop)], $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertNull($report->labError);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    public function test_a_document_stream_without_a_final_event_is_unjudged(): void
    {
        $drained = false;
        $this->stream([new TextDeltaEvent('text', 0, 'Partial output.', 'message')], $drained);
        $artifacts = new Artifacts(storage_path('framework/testing/finish-'.bin2hex(random_bytes(4))));
        try {
            $report = (new DocLabRunner($artifacts))->run($this->document(), now());
            $this->assertInstanceOf(LabBuildError::class, $report->labError);
            $this->assertSame(Outcome::Unknown, $report->semantic->outcome);
            $this->assertTrue($drained);
        } finally {
            @rmdir($artifacts->directory());
        }
    }

    private function ending(FinishReason $reason): array
    {
        return [new TextDeltaEvent('text', 0, 'Partial output.', 'message'),
            new StepFinishEvent('step', 0, new Usage(10, 2), finishReason: $reason),
            new StreamEndEvent('end', 0, $reason, new Usage(10, 2))];
    }

    private function stream(array $events, bool &$drained): void
    {
        // Resolve the real session manager first. Only the consumers' runtime
        // boundary is replaced; the final SDK class is never subclassed.
        PrismHarness::getFacadeRoot();
        $this->app->instance(AgentRuntime::class, new class($events, static function () use (&$drained): void {
            $drained = true;
        })
        {

            public function __construct(private readonly array $events, private readonly Closure $drained) {}

            public function stream(mixed $session, string $prompt, ?array $toolNames = null, mixed $context = null): Generator
            {
                yield from $this->events;
                ($this->drained)();
            }
        });
    }

    private function tools(): FlowTools
    {
        PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline fixture.'));

        return FlowTools::resolve();
    }

    private function flow(): LabTest
    {
        return LabTest::fromRow((new LabTests)->findBySlug('batch-scoring'));
    }

    private function document(): LabTest
    {
        return new LabTest(testId: 0, id: 'finish-document', slug: null, lab: 'documents', title: 'An ending fixture',
            brief: 'Write a document.', structural: 'A valid document.', semantic: 'Supplied facts.', kind: 'document',
            mustUseKinds: [], expectsPause: false, input: [], referenceGraph: null, referenceIds: [], digest: '', status: 'approved');
    }
}
