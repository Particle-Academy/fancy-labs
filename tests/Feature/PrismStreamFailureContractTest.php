<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Feedback\LabBuildError;
use Generator;
use Illuminate\Broadcasting\Channel;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Testing\TestResponse;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Events\Broadcasting\ErrorBroadcast;
use Prism\Prism\Events\Broadcasting\TextDeltaBroadcast;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Text\PendingRequest;
use RuntimeException;
use Tests\TestCase;
use Throwable;

final class PrismStreamFailureContractTest extends TestCase
{
    private function request(RuntimeException $failure): PendingRequest
    {
        return new class($failure) extends PendingRequest
        {
            public function __construct(private readonly RuntimeException $failure) {}

            public function asStream(): Generator
            {
                yield new TextDeltaEvent('text', 1, 'A partial answer.', 'message');

                throw $this->failure;
            }
        };
    }

    public function test_a_failed_event_stream_reports_once_and_its_callback_sees_the_error(): void
    {
        Exceptions::fake();
        $failure = new RuntimeException('invented-stream-detail');
        $callbacks = 0;
        $last = null;
        $response = $this->request($failure)->asEventStreamResponse(function (PendingRequest $request, Collection $events) use (&$callbacks, &$last): void {
            $callbacks++;
            $last = $events->last();
        });
        $level = ob_get_level();
        $thrown = null;
        $content = '';
        try {
            $content = TestResponse::fromBaseResponse($response)->streamedContent();
        } catch (Throwable $error) {
            $thrown = $error;
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
        }
        $this->assertNull($thrown, 'The event-stream adapter must report the failure rather than throw past its callback.');
        $this->assertSame(1, $callbacks);
        $this->assertInstanceOf(ErrorEvent::class, $last);
        $this->assertSame(RuntimeException::class, $last->errorType, 'The application callback receives diagnostic details, not the public event.');
        $this->assertSame($failure->getMessage(), $last->message);
        $this->assertStringContainsString('event: error', $content);
        $this->assertStringContainsString('"error_type":"stream_failed"', $content);
        $this->assertStringNotContainsString('invented-stream-detail', $content);
        Exceptions::assertReported(static fn (RuntimeException $reported): bool => $reported === $failure);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_failed_broadcast_calls_back_with_an_error_and_rethrows_the_original(): void
    {
        Exceptions::fake();
        Event::fake([TextDeltaBroadcast::class, ErrorBroadcast::class]);
        $failure = new RuntimeException('invented-broadcast-detail');
        $callbacks = 0;
        $last = null;
        $thrown = null;
        try {
            $this->request($failure)->asBroadcast(new Channel('example'), function (PendingRequest $request, Collection $events) use (&$callbacks, &$last): void {
                $callbacks++;
                $last = $events->last();
            });
        } catch (Throwable $error) {
            $thrown = $error;
        }
        $this->assertSame($failure, $thrown, 'A queued broadcast must still fail; the original error must survive.');
        $this->assertSame(1, $callbacks);
        $this->assertInstanceOf(ErrorEvent::class, $last);
        $this->assertSame(RuntimeException::class, $last->errorType);
        $this->assertSame($failure->getMessage(), $last->message);
        Event::assertDispatched(ErrorBroadcast::class, static fn (ErrorBroadcast $broadcast): bool => $broadcast->event->id === $last->id
            && $broadcast->event->errorType === 'stream_failed'
            && ! str_contains($broadcast->event->message, 'invented-broadcast-detail')
            && $broadcast->event->metadata === null);
        Exceptions::assertNothingReported();
    }

    public function test_a_content_filtered_build_is_not_a_tool_verdict(): void
    {
        $this->expectException(LabBuildError::class);
        $this->expectExceptionMessage('content-filter');
        LabBuildError::assertProviderFinished(FinishReason::ContentFilter);
    }
}
