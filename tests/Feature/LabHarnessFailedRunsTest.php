<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Feedback\LabBuildError;
use App\Lab\FlowTools;
use App\Lab\Hermetic;
use App\Lab\LabRunner;
use App\Lab\Outcome;
use App\Lab\Overseer\ReferenceImages;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestDraft;
use App\Lab\WatchedBuild;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\Events\RunFailed;
use Prism\Harness\Events\RunFinished;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

final class LabHarnessFailedRunsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Event::fake([RunFailed::class, RunFinished::class]);
    }

    public static function failedFinishes(): array
    {
        return ['error' => [FinishReason::Error], 'unknown' => [FinishReason::Unknown]];
    }

    #[DataProvider('failedFinishes')]
    public function test_failed_draft_is_not_accepted_even_with_a_valid_payload(FinishReason $finish): void
    {
        $draft = ['title' => 'A valid-looking test', 'brief' => 'Build a workbook.', 'structural' => 'Contains a total.', 'semantic' => 'States the facts.', 'kind' => 'workbook'];
        $fake = Prism::fake([StructuredResponseFake::make()->withStructured($draft)->withText(json_encode($draft))
            ->withFinishReason($finish)->withUsage(new Usage(100, 20))]);
        $result = (new TestDraft)->fromDescription('documents', 'A workbook for supplied facts.');
        $this->assertFalse($result['ok'], 'A failed provider run must never create a draft from its partial output.');
        $this->assertArrayNotHasKey('spec', $result);
        $this->assertNotEmpty($result['message']);
        $fake->assertCallCount(1);
        $this->assertFailedRunSettled();
    }

    #[DataProvider('failedFinishes')]
    public function test_failed_reviewer_is_unknown_even_with_a_valid_pass_verdict(FinishReason $finish): void
    {
        Hermetic::install();
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        $fake = Prism::fake([TextResponseFake::make()->withText('{"outcome":"pass","reasoning":"Plausible partial output.","evidence":["Looks valid."]}')
            ->withFinishReason($finish)->withUsage(new Usage(100, 20))]);
        $report = (new LabRunner)->judge(LabTest::fromRow($row), ['exported' => $row['reference_graph'], 'transcript' => '', 'refused' => false, 'error' => null], $tools, now());
        $this->assertSame(Outcome::Unknown, $report->semantic->outcome, 'A failed reviewer cannot judge the lane result.');
        $this->assertStringContainsString('could not run', $report->semantic->reasoning);
        $fake->assertCallCount(1);
        $this->assertFailedRunSettled();
    }

    #[DataProvider('failedFinishes')]
    public function test_failed_reference_description_remains_an_explicit_error(FinishReason $finish): void
    {
        $images = new ReferenceImages;
        $id = $images->store(base64_decode(self::PNG));
        try {
            $fake = Prism::fake([TextResponseFake::make()->withText('A convincing but incomplete description.')
                ->withFinishReason($finish)->withUsage(new Usage(100, 20))]);
            $images->describe($id);
            $row = DB::table('overseer_references')->find($id);
            $this->assertNull($row->description);
            $this->assertNotEmpty($row->description_error);
            $fake->assertCallCount(1);
            $this->assertFailedRunSettled();
        } finally {
            @unlink(DB::table('overseer_references')->where('id', $id)->value('path'));
        }
    }

    #[DataProvider('failedFinishes')]
    public function test_failed_stream_is_a_provider_crash_not_a_model_refusal(FinishReason $finish): void
    {
        $tools = $this->tools();
        $fake = Prism::fake([TextResponseFake::make()->withText('Provider connection refused.')
            ->withFinishReason($finish)->withUsage(new Usage(100, 20))]);
        $result = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, RunLog::start('failed-harness-stream'));
        $this->assertNotNull($result['exception']);
        $this->assertNull($result['exported']);
        $this->assertFalse($result['refused']);
        $fake->assertCallCount(1);
        $this->assertFailedRunSettled();
    }

    public function test_native_provider_error_containing_refused_is_not_a_model_refusal(): void
    {
        $tools = $this->tools();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg-failure', 'model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 100, 'output_tokens' => 0]]],
            ['type' => 'error', 'error' => ['type' => 'api_error', 'message' => 'Provider connection refused.']],
        ];
        $sse = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
        Http::fake(['api.anthropic.test/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $result = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, RunLog::start('failed-native-stream'));
        $this->assertNotNull($result['exception']);
        $this->assertFalse($result['refused'], 'A provider error that says refused is not a model declining the brief.');
        $this->assertNull($result['exported']);
        Http::assertSentCount(1);
        $this->assertFailedRunSettled();
    }

    public function test_native_thinking_only_max_tokens_is_truncation_not_an_absent_workflow(): void
    {
        $tools = $this->tools();
        config(['lab.max_output_tokens_per_call' => 4096, 'prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg-truncated', 'model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 100, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'thinking', 'thinking' => '']],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 4096]],
            ['type' => 'message_stop'],
        ];
        $sse = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event)."\n\n", $events));
        Http::fake(['api.anthropic.test/*' => Http::response($sse, 200, ['Content-Type' => 'text/event-stream'])]);
        $log = RunLog::start('truncated-native-stream');
        $result = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, $log);
        $this->assertInstanceOf(LabBuildError::class, $result['exception']);
        $this->assertFalse($result['refused']);
        $this->assertNull($result['exported']);
        $this->assertStringContainsString('truncated', $result['error']);
        $this->assertStringContainsString('4096', $result['error']);
        $this->assertStringContainsString('max_tokens', $result['error']);
        $this->assertStringNotContainsString('did not produce a workflow', $result['error']);
        $this->assertStringContainsString('truncated', json_encode($log->entries()));
        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertDatabaseCount('spend_ledger', 1);
    }

    public function test_length_finish_is_rejected_even_when_partial_output_looks_valid(): void
    {
        $draft = ['title' => 'Partial', 'brief' => 'Build a workbook.', 'structural' => 'Contains a total.', 'semantic' => 'States the facts.', 'kind' => 'workbook'];
        config(['lab.max_output_tokens_per_call' => 12288]);
        Prism::fake([StructuredResponseFake::make()->withStructured($draft)->withText(json_encode($draft))
            ->withFinishReason(FinishReason::Length)->withUsage(new Usage(100, 20))]);
        $result = (new TestDraft)->fromDescription('documents', 'A workbook for supplied facts.');
        $this->assertFalse($result['ok']);
        $this->assertArrayNotHasKey('spec', $result);
        $this->assertStringContainsString('truncated', $result['message']);
        $this->assertStringContainsString('12288', $result['message']);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
    }

    public function test_truncated_reviewer_and_reference_cannot_accept_their_partial_outputs(): void
    {
        Hermetic::install();
        config(['lab.max_output_tokens_per_call' => 8192]);
        Prism::fake([TextResponseFake::make()->withText('{"outcome":"pass","reasoning":"Partial pass.","evidence":[]}')
            ->withFinishReason(FinishReason::Length)->withUsage(new Usage(100, 20))]);
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        $report = (new LabRunner)->judge(LabTest::fromRow($row), ['exported' => $row['reference_graph'], 'transcript' => '', 'refused' => false, 'error' => null], $tools, now());
        $this->assertSame(Outcome::Unknown, $report->semantic->outcome);
        $this->assertStringContainsString('truncated', $report->semantic->reasoning);
        $this->assertStringContainsString('8192', $report->semantic->reasoning);

        $images = new ReferenceImages;
        $id = $images->store(base64_decode(self::PNG));
        try {
            Prism::fake([TextResponseFake::make()->withText('Partial description')
                ->withFinishReason(FinishReason::Length)->withUsage(new Usage(100, 20))]);
            $images->describe($id);
            $reference = DB::table('overseer_references')->find($id);
            $this->assertNull($reference->description);
            $this->assertStringContainsString('truncated', $reference->description_error);
            $this->assertStringContainsString('8192', $reference->description_error);
        } finally {
            @unlink(DB::table('overseer_references')->where('id', $id)->value('path'));
        }
    }

    private function tools(): FlowTools
    {
        PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline fixture; native path.'));

        return FlowTools::resolve();
    }

    private function assertFailedRunSettled(): void
    {
        Event::assertDispatchedTimes(RunFailed::class, 1);
        Event::assertNotDispatched(RunFinished::class);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertGreaterThan(0, DB::table('spend_ledger')->value('cost_usd'));
    }
}
