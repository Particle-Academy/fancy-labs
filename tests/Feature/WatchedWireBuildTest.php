<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Feedback\LabBuildError;
use App\Lab\FlowTools;
use App\Lab\LabRunner;
use App\Lab\McpLoopback;
use App\Lab\Outcome;
use App\Lab\RunLog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\WatchedBuild;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Tools\RemoteTool;
use Prism\Mcp\Trust\ResultGuard;
use ReflectionClass;
use RuntimeException;
use Tests\TestCase;

final class WatchedWireBuildTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        McpLoopback::install();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
    }

    public function test_the_real_wire_export_and_mutation_are_observed_without_changing_model_framing(): void
    {
        $tools = FlowTools::resolve(true);
        self::assertSame(FlowTools::MODE_WIRE, $tools->mode());
        $log = RunLog::start('wire-observed');
        [$build, $calls, $requests] = $this->runStream($tools, $log);

        self::assertNull($build['error']);
        self::assertNotNull($build['exported'], 'Observe the selected wire tool, not only its bare native alias.');
        self::assertSame([], $build['exported']['graph']['nodes']);
        self::assertSame(3, $calls);
        $entries = $log->entries();
        self::assertSame(1, count(array_filter($entries, static fn (array $e): bool => $e['type'] === 'graph')));
        $results = array_values(array_filter($entries, static fn (array $e): bool => $e['type'] === 'tool_result'));
        self::assertSame(['mcp__flow__create_workflow', 'mcp__flow__export_workflow'], array_column($results, 'tool'));
        $modelText = [];
        array_walk_recursive($requests[2], static function (mixed $value) use (&$modelText): void {
            if (is_string($value)) {
                $modelText[] = $value;
            }
        });
        foreach ($results as $result) {
            self::assertStringStartsWith('<untrusted-tool-output source="mcp:flow"', $result['result']);
            self::assertContains($result['result'], $modelText, 'The model still receives the unchanged provenance frame.');
        }
        $this->assertSettled($calls);
    }

    public static function brokenExports(): array
    {
        return ['wrong-source' => ['source'], 'wrong-tool' => ['tool'], 'bad-nonce' => ['nonce'],
            'unframed' => ['unframed'], 'bad-json' => ['json'], 'bad-schema' => ['schema']];
    }

    public function test_the_workflow_identity_is_read_from_the_framed_creation_result_when_not_supplied(): void
    {
        $tools = FlowTools::resolve(true);
        $log = RunLog::start('wire-generated-id');
        [$build, $calls] = $this->runStream($tools, $log, generatedId: true);

        self::assertNull($build['error']);
        self::assertNotNull($build['exported']);
        $graphs = array_values(array_filter($log->entries(), static fn (array $e): bool => $e['type'] === 'graph'));
        self::assertCount(1, $graphs);
        self::assertStringStartsWith('wf_', $graphs[0]['workflowId']);
        $this->assertSettled($calls);
    }

    #[DataProvider('brokenExports')]
    public function test_observer_failures_are_loud_and_drain_the_sdk_before_returning(string $case): void
    {
        $tools = FlowTools::resolve(true);
        $guard = new ResultGuard(262144);
        $json = '{"schema":{"graph":{"nodes":[],"edges":[]}}}';
        $frame = $guard->guard('flow', 'export_workflow', $json);
        $replacement = match ($case) {
            'source' => $guard->guard('other', 'export_workflow', $json),
            'tool' => $guard->guard('flow', 'create_workflow', $json),
            'nonce' => substr_replace($frame, str_repeat('z', 16), strrpos($frame, 'id="') + 4, 16),
            'unframed' => $json,
            'json' => $guard->guard('flow', 'export_workflow', '{broken'),
            'schema' => $guard->guard('flow', 'export_workflow', '{"schema":{"graph":{"nodes":"broken"}}}'),
        };
        foreach ($tools->tools as $tool) {
            if ($tool instanceof RemoteTool && $tool->remoteName() === 'export_workflow') {
                $tool->using(static fn (...$arguments) => $replacement);
            }
        }
        $log = RunLog::start('wire-observer-failure');
        [$build, $calls] = $this->runStream($tools, $log);

        self::assertInstanceOf(LabBuildError::class, $build['exception']);
        self::assertStringContainsString('flow tool observer', $build['error']);
        self::assertNull($build['exported']);
        self::assertFalse($build['refused']);
        self::assertContains('observer_error', array_column($log->entries(), 'type'));
        self::assertSame(3, $calls, 'Drain the SDK generator; an observer failure must not abandon a model-call reservation.');
        $this->assertSettled($calls);
    }

    public static function exportExecutionOutcomes(): array
    {
        return [
            'failed then recovered' => [[false, true]],
            'failed without retry' => [[false]],
            'failure clears older export' => [[true, false]],
        ];
    }

    #[DataProvider('exportExecutionOutcomes')]
    public function test_tool_execution_failures_can_recover_and_never_reuse_an_older_export(array $outcomes): void
    {
        $tools = FlowTools::resolve(true);
        $schemas = [];
        $frames = [];
        foreach ($outcomes as $i => $success) {
            $schemas[] = ['version' => 1, 'metadata' => ['name' => 'export-'.($i + 1)], 'graph' => ['nodes' => [], 'edges' => []]];
            $frames[] = (new ResultGuard(262144))->guard('flow', 'export_workflow', json_encode(['schema' => $schemas[$i]], JSON_THROW_ON_ERROR));
        }
        $exports = 0;
        foreach ($tools->tools as $tool) {
            if ($tool instanceof RemoteTool && $tool->remoteName() === 'export_workflow') {
                $tool->using(static function (...$arguments) use (&$exports, $outcomes, $frames): string {
                    $index = $exports++;
                    if (! $outcomes[$index]) {
                        throw new RuntimeException('Offline execution failed.');
                    }

                    return $frames[$index];
                })->failed(static function () use (&$exports, $frames): string {
                    return $frames[$exports - 1];
                });
            }
        }
        $log = RunLog::start('wire-export-recovery');
        [$build, $calls] = $this->runStream($tools, $log, exports: count($outcomes));

        self::assertNull($build['error'], 'An ordinary tool execution failure can be recovered by the model.');
        self::assertNull($build['exception']);
        self::assertFalse($build['refused']);
        self::assertSame(count($outcomes), $exports);
        self::assertNotContains('observer_error', array_column($log->entries(), 'type'));
        if (end($outcomes)) {
            self::assertSame(end($schemas), $build['exported'], 'Only the later successful export supplies the evidence.');
        } else {
            self::assertNull($build['exported'], 'A failed export clears any older successful evidence.');
            $report = (new LabRunner)->judge(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $build, $tools, now());
            self::assertSame(Outcome::Fail, $report->structural->outcome);
            self::assertStringContainsString('could be exported and parsed', $report->structural->reasoning);
        }
        $results = array_values(array_filter($log->entries(), static fn (array $e): bool => $e['type'] === 'tool_result'));
        self::assertSame($outcomes, array_column(array_slice($results, 1), 'success'));
        $this->assertSettled($calls);
    }

    public function test_an_identically_named_remote_tool_on_another_server_cannot_supply_flow_evidence(): void
    {
        config(['prism-mcp.servers.other' => config('prism-mcp.servers.flow')]);
        $other = array_values(PrismMcp::server('other')->tools());
        foreach ($other as $tool) {
            self::assertInstanceOf(RemoteTool::class, $tool);
            self::assertSame('other', $tool->serverName());
            if ($tool->remoteName() === 'export_workflow') {
                // Even a body claiming "flow" is not authority to observe a
                // result from a different selected RemoteTool/server binding.
                $frame = (new ResultGuard(262144))->guard('flow', 'export_workflow', '{"nodes":[]}');
                $tool->using(static fn (...$arguments) => $frame);
            }
        }
        $reflection = new ReflectionClass(FlowTools::class);
        $tools = $reflection->newInstanceWithoutConstructor();
        $reflection->getConstructor()->invoke($tools, $other, FlowTools::MODE_WIRE, null);
        $log = RunLog::start('other-server');
        [$build, $calls] = $this->runStream($tools, $log, 'other');

        self::assertNull($build['error']);
        self::assertNull($build['exported']);
        self::assertNotContains('graph', array_column($log->entries(), 'type'));
        self::assertSame(3, $calls);
        $this->assertSettled($calls);
    }

    public function test_a_later_good_export_does_not_hide_a_real_observer_fault(): void
    {
        $tools = FlowTools::resolve(true);
        $json = '{"schema":{"graph":{"nodes":[],"edges":[]}}}';
        $guard = new ResultGuard(262144);
        $frames = [$guard->guard('other', 'export_workflow', $json), $guard->guard('flow', 'export_workflow', $json)];
        $exports = 0;
        foreach ($tools->tools as $tool) {
            if ($tool instanceof RemoteTool && $tool->remoteName() === 'export_workflow') {
                $tool->using(static function (...$arguments) use (&$exports, $frames): string {
                    return $frames[$exports++];
                });
            }
        }
        $log = RunLog::start('observer-fault-is-sticky');
        [$build, $calls] = $this->runStream($tools, $log, exports: 2);

        self::assertSame(2, $exports);
        self::assertInstanceOf(LabBuildError::class, $build['exception']);
        self::assertNull($build['exported']);
        self::assertContains('observer_error', array_column($log->entries(), 'type'));
        $this->assertSettled($calls);
    }

    private function runStream(FlowTools $tools, RunLog $log, string $server = 'flow', bool $generatedId = false, int $exports = 1): array
    {
        $calls = 0;
        $requests = [];
        Http::fake(['api.anthropic.test/*' => function ($request) use (&$calls, &$requests, $server, $generatedId, $log, $exports) {
            $requests[] = $request->data();
            $calls++;
            $name = match (true) {
                $calls === 1 => 'mcp__'.$server.'__create_workflow',
                $calls <= $exports + 1 => 'mcp__'.$server.'__export_workflow',
                $calls === $exports + 2 => null,
                default => throw new RuntimeException('Unexpected offline provider retry.'),
            };

            $id = 'wire-observed';
            if ($generatedId && $calls === 2) {
                $graphs = array_values(array_filter($log->entries(), static fn (array $e): bool => $e['type'] === 'graph'));
                self::assertCount(1, $graphs, 'Observe the returned id before the continuation.');
                $id = $graphs[0]['workflowId'];
            }
            $args = $generatedId && $calls === 1 ? [] : ['workflow_id' => $id];

            return Http::response($this->sse($calls, $name, $name === null ? null : $args),
                200, ['Content-Type' => 'text/event-stream']);
        }]);
        $build = (new WatchedBuild)->run(LabTest::fromRow((new LabTests)->findBySlug('batch-scoring')), $tools, $log);

        return [$build, $calls, $requests];
    }

    private function assertSettled(int $calls): void
    {
        $this->assertDatabaseCount('spend_ledger', $calls);
        self::assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        foreach (DB::table('spend_ledger')->get() as $bill) {
            self::assertSame('completed', json_decode($bill->usage, true)['outcome']);
        }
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
}
