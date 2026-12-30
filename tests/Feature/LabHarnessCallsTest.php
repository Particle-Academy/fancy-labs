<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\SpendLedger;
use App\Lab\FlowTools;
use App\Lab\Hermetic;
use App\Lab\LabRunner;
use App\Lab\Overseer\ReferenceImages;
use App\Lab\RunLog;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestDraft;
use App\Lab\WatchedBuild;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Models\Thread;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\Support\FlowToolIdentity;
use Tests\TestCase;

final class LabHarnessCallsTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['prism-harness.agent.provider' => 'openrouter']);
    }

    public function test_drafts_are_isolated_structured_harness_runs_for_each_lab(): void
    {
        foreach (['flow', 'documents', 'sites'] as $lab) {
            $draft = ['title' => 'A test', 'brief' => 'Build the result.', 'structural' => 'Contains a title.', 'semantic' => 'States the supplied fact.'];
            $draft += match ($lab) {
                'flow' => ['mustUseKinds' => ['manual_trigger'], 'expectsPause' => false, 'inputJson' => '{"amount":7}'],
                'documents' => ['kind' => 'workbook'],
                default => [],
            };
            $fake = Prism::fake([StructuredResponseFake::make()->withStructured($draft)->withText(json_encode($draft))->withUsage(new Usage(100, 50))]);
            $result = (new TestDraft)->fromDescription($lab, 'A fresh brief for '.$lab, ['manual_trigger']);
            $this->assertTrue($result['ok'], $result['message'] ?? '');
            $this->assertSame($lab, $result['spec']->lab);
            $this->assertSame($lab === 'flow' ? ['amount' => 7] : [], $result['spec']->input);
            $this->assertHarnessRun('test_draft', 'draft');
            $fake->assertRequest(function (array $requests): void {
                $this->assertSame('anthropic', $requests[0]->provider());
                $this->assertSame(config('lab.model'), $requests[0]->model());
                $this->assertSame([], $requests[0]->tools());
            });
        }
        $this->assertDatabaseCount('harness_threads', 3);
        $this->assertSame(3, Thread::query()->distinct()->count('scope'));
    }

    public function test_reference_description_keeps_the_image_in_its_own_harness_thread(): void
    {
        $images = new ReferenceImages;
        $id = $images->store(base64_decode(self::PNG));
        try {
            $fake = Prism::fake([TextResponseFake::make()->withText('  Banded table and right aligned figures.  ')->withUsage(new Usage(100, 20))]);
            $images->describe($id);
            $this->assertSame('Banded table and right aligned figures.', DB::table('overseer_references')->where('id', $id)->value('description'), DB::table('overseer_references')->where('id', $id)->value('description_error') ?? '');
            $this->assertHarnessRun('reference_describe', 'reference');
            $fake->assertRequest(function (array $requests): void {
                $request = $requests[0];
                $this->assertSame('anthropic', $request->provider());
                $this->assertSame(config('lab.overseer_vision_model', 'claude-opus-5'), $request->model());
                $messages = $request->messages();
                $this->assertInstanceOf(Image::class, end($messages)->additionalContent[0]);
                $this->assertSame([], $request->tools());
            });
        } finally {
            @unlink(DB::table('overseer_references')->where('id', $id)->value('path'));
        }
    }

    public function test_watched_build_keeps_live_text_and_the_supplied_tool_transport(): void
    {
        $tools = $this->tools();
        $test = LabTest::fromRow((new LabTests)->findBySlug('batch-scoring'));
        $fake = Prism::fake([TextResponseFake::make()->withText('Checking the available kinds.')->withUsage(new Usage(100, 20))]);
        $log = RunLog::start('harness-flow');
        $result = (new WatchedBuild)->run($test, $tools, $log, 'Keep the supplied facts.');
        $this->assertNull($result['error']);
        $this->assertSame(['started', 'expectation', 'thought'], array_column($log->entries(), 'type'));
        $this->assertSame('Checking the available kinds.', $log->entries()[2]['text']);
        $this->assertHarnessRun('flow_build', 'flow');
        $fake->assertRequest(function (array $requests) use ($tools): void {
            $this->assertSame('anthropic', $requests[0]->provider());
            $this->assertSame(FlowToolIdentity::ids($tools->tools), FlowToolIdentity::ids(array_values($requests[0]->tools())), 'Use the original transport objects beneath the SDK authorization guards; never resolve a second tool path.');
            $this->assertStringContainsString('PORTS ARE NOT FIELDS', $requests[0]->systemPrompts()[0]->content);
        });
    }

    public function test_semantic_review_has_its_own_thread_and_never_reads_builder_reasoning(): void
    {
        Hermetic::install();
        config(['lab.reviewer_model' => 'claude-opus-5']);
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        $fake = Prism::fake([TextResponseFake::make()->withText('{"outcome":"pass","reasoning":"Matches the facts.","evidence":["The result is supplied."]}')->withUsage(new Usage(100, 20))]);
        $report = (new LabRunner)->judge(LabTest::fromRow($row), ['exported' => $row['reference_graph'], 'transcript' => 'SECRET BUILDER REASONING', 'refused' => false, 'error' => null], $tools, now());
        $this->assertTrue($report->semantic->passed(), $report->semantic->reasoning);
        $this->assertHarnessRun('flow_review', 'flow');
        $fake->assertRequest(function (array $requests): void {
            $request = $requests[0];
            $this->assertSame('anthropic', $request->provider());
            $this->assertSame('claude-opus-5', $request->model());
            $this->assertStringNotContainsString('SECRET BUILDER REASONING', json_encode($request->messages()));
            $this->assertSame([], $request->tools());
        });
    }

    public function test_budget_refusal_precedes_the_provider_and_is_visible_on_the_reference(): void
    {
        config(['lab.budget.session_usd' => 0.000001]);
        $images = new ReferenceImages;
        $id = $images->store(base64_decode(self::PNG));
        try {
            $fake = Prism::fake([TextResponseFake::make()->withText('Must not be called.')]);
            $images->describe($id);
            $fake->assertCallCount(0);
            $this->assertNull(DB::table('overseer_references')->where('id', $id)->value('description'));
            $this->assertNotEmpty(DB::table('overseer_references')->where('id', $id)->value('description_error'));
            $this->assertDatabaseCount('spend_ledger', 0);
        } finally {
            @unlink(DB::table('overseer_references')->where('id', $id)->value('path'));
        }
    }

    private function tools(): FlowTools
    {
        PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline fixture; native path.'));

        return FlowTools::resolve();
    }

    public function test_real_stream_executes_flow_tools_snapshots_and_settles_each_continuation(): void
    {
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        $log = RunLog::start('native-harness-flow');
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $calls = 0;
        Http::fake(function ($request) use (&$calls, $row, $log) {
            $this->assertSame('https://api.anthropic.test/v1/messages', $request->url());
            $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
            $calls++;
            if ($calls === 2) {
                $this->assertContains('graph', array_column($log->entries(), 'type'), 'The mutation snapshot is visible before the next provider call.');
            }
            [$tool, $args] = match ($calls) {
                1 => ['import_workflow', ['workflow_id' => 'sdk-flow', 'schema' => $row['reference_graph']]],
                2 => ['export_workflow', ['workflow_id' => 'sdk-flow']],
                3 => [null, null],
                default => throw new RuntimeException('Unexpected provider retry.'),
            };

            return Http::response($this->sse($calls, $tool, $args), 200, ['Content-Type' => 'text/event-stream']);
        });
        $build = (new WatchedBuild)->run(LabTest::fromRow($row), $tools, $log);
        $this->assertNull($build['error']);
        $this->assertNotNull($build['exported']);
        $this->assertSame(3, $calls);
        $types = array_column($log->entries(), 'type');
        $this->assertSame(['started', 'expectation', 'tool_call', 'tool_result', 'graph', 'tool_call', 'tool_result', 'thought'], $types);
        $this->assertStringContainsString('→ import_workflow', $build['transcript']);
        $this->assertStringContainsString('→ export_workflow', $build['transcript']);
        $this->assertDatabaseCount('spend_ledger', 3);
        $this->assertHarnessRun('flow_build', 'flow');
        foreach (DB::table('spend_ledger')->get() as $bill) {
            $this->assertSame($build['budgetSession'], $bill->session);
            $this->assertSame('completed', json_decode($bill->usage, true)['outcome']);
        }
    }

    public function test_incomplete_stream_settles_unknown_usage_before_build_failure_is_returned(): void
    {
        $tools = $this->tools();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        Http::fake(['api.anthropic.test/*' => Http::response('', 200, ['Content-Type' => 'text/event-stream'])]);
        $log = RunLog::start('broken-harness-flow');
        $build = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, $log);
        $this->assertNotNull($build['exception']);
        $this->assertNull($build['exported']);
        $this->assertContains('error', array_column($log->entries(), 'type'));
        $this->assertDatabaseCount('spend_ledger', 1);
        $call = DB::table('site_budget_calls')->first();
        $this->assertGreaterThan(0, $call->reserved_micros);
        $this->assertSame($call->reserved_micros, $call->actual_micros);
        $usage = json_decode(DB::table('spend_ledger')->value('usage'), true);
        $this->assertFalse($usage['usage_known']);
        $this->assertSame('failed', $usage['outcome'], 'Do not abandon the SDK generator while handling ErrorEvent.');
        Http::assertSentCount(1);
    }

    public function test_a_tool_call_in_a_broken_off_stream_cannot_execute(): void
    {
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $complete = $this->sse(1, 'import_workflow', ['workflow_id' => 'never-imported', 'schema' => $row['reference_graph']]);
        $cut = strpos($complete, 'event: message_delta');
        $this->assertNotFalse($cut);
        Http::fake(['api.anthropic.test/*' => Http::response(substr($complete, 0, $cut), 200, ['Content-Type' => 'text/event-stream'])]);
        $log = RunLog::start('broken-tool-stream');
        $build = (new WatchedBuild)->run(LabTest::fromRow($row), $tools, $log);
        $this->assertNotNull($build['exception']);
        $this->assertNull($build['exported']);
        $this->assertDatabaseCount((string) config('fancy-flow.persistence.table_prefix', 'fancy_flow_').'workflows', 0);
        $this->assertNotContains('tool_result', array_column($log->entries(), 'type'));
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        Http::assertSentCount(1);
    }

    public function test_new_worker_rehydrates_lab_spend_and_site_caps_stay_separate(): void
    {
        $account = new SiteSpendBudget('lab-root', 'prior', 'claude-sonnet-5', 'flow_review');
        $account->admit(14.9);
        $account->record(14.9);
        $run = (new SiteHarnessContexts)->forAccount(new SiteSpendBudget('lab-root', 'next', 'claude-sonnet-5', 'test_draft'));
        $this->assertSame(14.9, $run->ledger->costUsd());
        $this->assertEquals(15.0, $run->budget->maxCostUsd);
        $site = (new SiteSpendBudget('site-root', 'page', 'claude-sonnet-5'))->snapshot();
        $this->assertSame(10.0, $site['session_cap']);
        $this->assertSame(1.0, $site['page_cap']);
        $flow = (new SiteSpendBudget('flow-root', 'flow', 'claude-opus-5', 'flow_build'))->snapshot();
        $this->assertSame(15.0, $flow['session_cap']);
        $this->assertSame(5.0, $flow['page_cap']);
        $this->expectException(RunNotPermitted::class);
        $run->ledger->reserveCost($run->budget, 0.11);
    }

    public function test_midstream_host_session_budget_refusal_is_a_lab_error_not_a_model_declining(): void
    {
        $tools = $this->tools();
        $row = (new LabTests)->findBySlug('batch-scoring');
        $root = 'midstream-host-budget';
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $calls = 0;
        Http::fake(function () use (&$calls, $row, $root) {
            $this->assertSame(1, ++$calls, 'The refused continuation must not reach the provider.');
            // Another worker's charge becomes durable while this SDK context
            // is in flight. The observer must recheck the DB before call two.
            (new SpendLedger)->recordCost($root, 'flow_review', (string) config('lab.model'), 14.99, ['usage_known' => true], 'another-worker');

            return Http::response($this->sse(1, 'import_workflow', ['workflow_id' => 'midstream-flow', 'schema' => $row['reference_graph']]), 200, ['Content-Type' => 'text/event-stream']);
        });
        $build = (new WatchedBuild)->run(LabTest::fromRow($row), $tools, RunLog::start('midstream-budget'), budgetSession: $root);
        $this->assertInstanceOf(RunNotPermitted::class, $build['exception']);
        $this->assertSame('session_budget_exceeded', $build['exception']->code());
        $this->assertFalse($build['refused'], 'A host budget refusal is not the model declining the brief.');
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        Http::assertSentCount(1);
    }

    private function sse(int $call, ?string $tool, ?array $arguments): string
    {
        $block = $tool === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'tool-'.$call, 'name' => $tool, 'input' => (object) []];
        $delta = $tool === null ? ['type' => 'text_delta', 'text' => 'Finished.'] : ['type' => 'input_json_delta', 'partial_json' => json_encode($arguments, JSON_THROW_ON_ERROR)];
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg-'.$call, 'model' => 'claude-sonnet-5', 'usage' => ['input_tokens' => 100, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $block],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $delta],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => 20]],
            ['type' => 'message_stop'],
        ];

        return implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events));
    }

    private function assertHarnessRun(string $purpose, string $scopePrefix): void
    {
        $thread = Thread::query()->latest('id')->first();
        $this->assertNotNull($thread, 'The call must leave a durable Harness thread.');
        $this->assertSame(User::class, $thread->participant_type);
        $this->assertSame('lab@flabs.local', User::findOrFail($thread->participant_id)->email);
        $this->assertStringStartsWith($scopePrefix.'-lab-', $thread->scope);
        $this->assertGreaterThanOrEqual(2, $thread->storedMessages()->count());
        $bill = DB::table('spend_ledger')->where('purpose', $purpose)->latest('id')->first();
        $this->assertNotNull($bill, 'Every paid call must settle in the shared ledger.');
        $this->assertGreaterThan(0, $bill->cost_usd);
        $usage = json_decode($bill->usage, true);
        $this->assertTrue($usage['usage_known']);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
    }
}
