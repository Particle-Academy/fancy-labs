<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\ReportZeroLearningJob;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\ToolError;
use RuntimeException;
use Tests\TestCase;
use TypeError;

final class PrismToolFailureContractTest extends TestCase
{
    public function test_default_tool_failures_are_fixed_reported_once_and_do_not_file_issues(): void
    {
        config(['flabs.report_lab_errors' => true]);
        Queue::fake();
        Exceptions::fake();
        $messages = [];
        foreach (['invented-first-detail', 'invented-second-detail'] as $detail) {
            $error = new RuntimeException($detail);
            $result = (new Tool)->as('example_tool')->using(static fn (): never => throw $error)->handle();
            $this->assertInstanceOf(ToolError::class, $result);
            $this->assertStringNotContainsString($detail, $result->message);
            $this->assertStringContainsString('may already have done part of its work', $result->message);
            $messages[] = $result->message;
            Exceptions::assertReported(static fn (RuntimeException $reported): bool => $reported === $error);
        }
        $this->assertSame($messages[0], $messages[1]);
        Exceptions::assertReportedCount(2);
        Queue::assertNotPushed(ReportZeroLearningJob::class);
    }

    public function test_an_authored_failed_handler_still_controls_its_own_message(): void
    {
        Exceptions::fake();
        $result = (new Tool)->as('example_tool')
            ->using(static fn (): never => throw new RuntimeException('invented-detail'))
            ->failed(static fn (): string => 'The example operation was refused.')->handle();
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertSame('The example operation was refused.', $result->message);
        Exceptions::assertNothingReported();
    }

    public function test_an_internal_type_error_is_reported_as_a_tool_failure(): void
    {
        Exceptions::fake();
        $result = (new Tool)->as('example_tool')->withStringParameter('value', 'Example')
            ->using(static function (string $value): string {
                throw new TypeError('invented-internal-detail');
            })->handle(value: 'example');
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertStringNotContainsString('invented-internal-detail', $result->message);
        $this->assertStringContainsString('may already have done part of its work', $result->message);
        Exceptions::assertReported(TypeError::class);
        Exceptions::assertReportedCount(1);
    }

    public function test_a_wrong_parameter_is_an_authored_validation_refusal_not_a_report(): void
    {
        Exceptions::fake();
        $called = false;
        $result = (new Tool)->as('example_tool')->withNumberParameter('value', 'Example')
            ->using(static function (int $value) use (&$called): string {
                $called = true;

                return 'accepted';
            })->handle(value: []);
        $this->assertInstanceOf(ToolError::class, $result);
        $this->assertStringContainsString('Parameter validation error', $result->message);
        $this->assertFalse($called);
        Exceptions::assertNothingReported();
    }

    public function test_the_application_handler_logs_a_tool_failure_without_queuing_an_issue(): void
    {
        config(['flabs.report_lab_errors' => true]);
        Queue::fake();
        Log::spy();
        $failure = new RuntimeException('invented-log-detail');
        $result = (new Tool)->as('example_tool')->using(static fn (): never => throw $failure)->handle();
        $this->assertInstanceOf(ToolError::class, $result);
        Log::shouldHaveReceived('error')->once()->with('invented-log-detail', \Mockery::on(static fn (array $context): bool => ($context['exception'] ?? null) === $failure));
        Queue::assertNotPushed(ReportZeroLearningJob::class);
    }
}
