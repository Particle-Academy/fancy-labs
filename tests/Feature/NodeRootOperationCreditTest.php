<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\UsedPackages;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\FlowMeasurementFault;
use App\Lab\Lanes\NodeRootOperations;
use App\Lab\Lanes\ProcessDocRuntime;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Mcp\Facades\PrismMcp;
use Tests\Support\NodeRootFixture;
use Tests\TestCase;

final class NodeRootOperationCreditTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $originalBase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        PrismMcp::shouldReceive('server')->with('flow')->andThrow(new \RuntimeException('Native unit fixture; no MCP transport.'));
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/node-root-operation-'.bin2hex(random_bytes(5)));
        File::ensureDirectoryExists($this->root);
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.lanes.npm_candidates' => $this->root.'/candidates', 'flabs.report_lab_errors' => false]);
    }

    protected function tearDown(): void
    {
        $this->app->setBasePath($this->originalBase);
        $this->app->forgetInstance(NodeRootOperations::class);
        (new SafePaths(dirname($this->root)))->delete($this->root);
        parent::tearDown();
    }

    public function test_the_same_lane_earns_its_measured_flow_root_only_after_a_real_native_graph_run(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $completed = $this->flowLane();
        $this->assertSame('clean', $completed->status, (string) $completed->error);
        $this->assertSame([$fixture['root']], json_decode($completed->used, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('flow-v8-executed', json_decode($completed->stack, true, flags: JSON_THROW_ON_ERROR)['engine']['provenance']);
        $this->assertFalse($this->app->bound(NodeRootOperations::class), 'No completion state may survive a lane.');
        $failedBeforeRun = $this->flowLane(emptyGraph: true);
        $this->assertSame('failed', $failedBeforeRun->status);
        $this->assertSame([], json_decode($failedBeforeRun->used, true, flags: JSON_THROW_ON_ERROR), 'The next lane must not inherit the previous run.');
        $crashed = $this->flowLane(crash: true);
        $this->assertSame('unjudged', $crashed->status, 'A native process fault is about the instrument/engine, not the authored graph.');
        $this->assertSame([], json_decode($crashed->used, true, flags: JSON_THROW_ON_ERROR));
        $this->assertFalse($this->app->bound(NodeRootOperations::class));
    }

    public static function writers(): array
    {
        return [
            'workbook' => ['holy-sheet-js', '@particle-academy/holy-sheet', 'workbook'],
            'deck' => ['dark-slide-js', '@particle-academy/dark-slide', 'deck'],
            'document' => ['last-word-js', '@particle-academy/last-word', 'document'],
        ];
    }

    #[DataProvider('writers')]
    public function test_a_writer_probe_requires_a_completed_write_in_the_same_lane(string $repo, string $name, string $kind): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase, $repo, $name);
        $this->app->setBasePath($fixture['lab']);
        $scope = new NodeRootOperations(9001);
        $this->app->instance(NodeRootOperations::class, $scope);
        $runtime = ProcessDocRuntime::node();
        $probe = $runtime->package($kind);
        $this->assertSame([], $this->credit($scope->apply(['writer' => $probe]), $fixture['base']));
        $this->assertNotSame([], $runtime->write($kind, ['invalid' => true], $this->root.'/invalid.bin'));
        $this->assertSame([], $this->credit($scope->apply(['writer' => $probe]), $fixture['base']), 'Validation is not a completed write.');
        foreach ([['missing' => true], ['crash' => true]] as $document) {
            try {
                $runtime->write($kind, $document, $this->root.'/failed.bin');
                $this->fail('A failed or missing write must throw.');
            } catch (\RuntimeException $error) {
                $this->assertMatchesRegularExpression('/producing its file|native write crashed/', $error->getMessage());
            }
            $this->assertSame([], $this->credit($scope->apply(['writer' => $probe]), $fixture['base']));
        }
        $path = $this->root.'/written.bin';
        $this->assertSame([], $runtime->write($kind, [], $path));
        $this->assertSame('root wrote this document', File::get($path));
        $completed = $scope->apply(['writer' => $probe]);
        $this->assertSame([$fixture['root']], $this->credit($completed, $fixture['base']));
        $this->assertSame([$fixture['root']], UsedPackages::ofLane(['error' => 'unavailable'], $completed, 'reference'));
        $this->app->instance(NodeRootOperations::class, new NodeRootOperations(9002));
        $this->assertSame([], $this->credit((new NodeRootOperations(9002))->apply($completed), $fixture['base']), 'A saved completion from another lane is not inherited.');
    }

    public function test_a_completed_run_on_a_different_candidate_does_not_validate_the_probed_root(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $scope = new NodeRootOperations(9100);
        $this->app->instance(NodeRootOperations::class, $scope);
        $probe = ProcessFlowRuntime::node()->package();
        $other = array_replace($fixture['entry'], ['commit' => str_repeat('b', 40)]);
        File::put($this->root.'/state.json', json_encode(['fancy-flow' => $other], JSON_THROW_ON_ERROR));
        $runtime = ProcessFlowRuntime::node();
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $result = $runtime->run($schema, []);
        $this->assertTrue($result['ok']);
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', $scope->apply(['engine' => $probe]), $fixture['base']));
        $current = $scope->apply(['engine' => $result['engine_evidence']]);
        $used = UsedPackages::forLane('flow', 'node', 'reference', 'checks', $current, $fixture['base']);
        $this->assertSame(str_repeat('b', 40), $used[0]['reference']);
        $this->assertSame(['fancy-flow'], array_column($used, 'repo'));
    }

    public function test_a_preflight_run_without_a_lane_does_not_supply_later_lane_credit(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $runtime = ProcessFlowRuntime::node();
        $probe = $runtime->package();
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $result = $runtime->run($schema, []);
        $this->assertTrue($result['ok']);
        $scope = new NodeRootOperations(9200);
        $this->app->instance(NodeRootOperations::class, $scope);
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', $scope->apply(['engine' => $probe]), $fixture['base']));
    }

    public function test_completed_root_credit_stays_captured_when_selection_changes_after_the_run(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $scope = new NodeRootOperations(9300);
        $this->app->instance(NodeRootOperations::class, $scope);
        $runtime = ProcessFlowRuntime::node();
        $probe = $runtime->package();
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $result = $runtime->run($schema, []);
        $this->assertTrue($result['ok']);
        File::put($this->root.'/state.json', json_encode(['fancy-flow' => array_replace($fixture['entry'], ['commit' => str_repeat('b', 40)])], JSON_THROW_ON_ERROR));
        $stack = $scope->apply(['engine' => $result['engine_evidence']]);
        $this->assertSame([$fixture['root']], UsedPackages::forLane('flow', 'node', 'reference', 'checks', $stack, $fixture['base']));
        $this->assertSame([], UsedPackages::ofLane(['error' => 'unavailable'], $stack, 'reference'), 'New measured records cannot fall back to a version identity after derivation fails.');
    }

    public function test_settlement_without_its_scope_cannot_replay_another_lanes_completion(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $scope = new NodeRootOperations(9400);
        $this->app->instance(NodeRootOperations::class, $scope);
        $runtime = ProcessFlowRuntime::node();
        $probe = $runtime->package();
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $result = $runtime->run($schema, []);
        $this->assertTrue($result['ok']);
        $foreign = $scope->apply(['engine' => $result['engine_evidence']]);
        $this->app->forgetInstance(NodeRootOperations::class);
        $test = DB::table('lab_tests')->where('lab', 'flow')->first();
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test->id, 'lab' => 'flow', 'digest' => $test->digest, 'mode' => 'lane', 'lane_order' => '[]', 'state' => 'running', 'review_policy' => 'checks']);
        $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'reference' => 'graph', 'status' => 'running']);
        (new \ReflectionMethod(RunLaneJob::class, 'markFinished'))->invoke(new RunLaneJob($lane), true,
            ['structural' => ['outcome' => 'pass'], 'semantic' => ['outcome' => 'unknown']], $foreign, true);
        $this->assertSame([], json_decode(DB::table('lab_lanes')->where('id', $lane)->value('used'), true, flags: JSON_THROW_ON_ERROR));
    }

    private function credit(array $stack, string $base): array
    {
        return UsedPackages::forLane('documents', 'node', 'reference', 'checks', $stack, $base);
    }

    public function test_a_missing_native_answer_field_keeps_the_attempted_engine_identity(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $path = $fixture['lab'].'/lanes/node/flow-runner.mjs';
        File::put($path, str_replace('{...measured.value,flow_measurement:', '{...measured.value,warnings:undefined,flow_measurement:', File::get($path)));
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        try {
            ProcessFlowRuntime::node()->run($schema, []);
            $this->fail('The incomplete native answer must refuse.');
        } catch (\RuntimeException $error) {
            $this->assertInstanceOf(FlowMeasurementFault::class, $error);
            $this->assertStringContainsString('without `warnings`', $error->getMessage());
            $this->assertSame(NodeRootFixture::COMMIT, $error->attempt['reference']);
        }
    }

    public function test_settlement_cannot_add_an_unmeasured_dependency_to_this_lanes_real_result(): void
    {
        $fixture = NodeRootFixture::make($this->root, $this->originalBase);
        $this->app->setBasePath($fixture['lab']);
        $scope = new NodeRootOperations(9500);
        $this->app->instance(NodeRootOperations::class, $scope);
        $schema = ['version' => 1, 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $result = ProcessFlowRuntime::node()->run($schema, []);
        $valid = $scope->apply(['engine' => $result['engine_evidence']]);
        $this->assertSame([$fixture['root']], UsedPackages::forLane('flow', 'node', 'reference', 'checks', $valid, $fixture['base']));
        $forged = $result['engine_evidence'];
        $forged['used_packages'][] = array_replace($fixture['root'], ['repo' => 'fancy-auto-common', 'name' => '@particle-academy/fancy-auto-common']);
        $refused = $scope->apply(['engine' => $forged]);
        $this->assertSame('flow-attempt-unmeasured', $refused['engine']['provenance']);
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', $refused, $fixture['base']));
    }

    private function flowLane(bool $emptyGraph = false, bool $crash = false): object
    {
        $schema = ['version' => 1, 'metadata' => ['mode' => $crash ? 'crash' : 'normal'], 'graph' => ['nodes' => $emptyGraph ? [] : [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
        $row = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Native root unit', brief: 'b', structural: 's', semantic: 'm'), 'unit', $schema);
        DB::table('lab_tests')->where('id', $row['id'])->update(['status' => 'approved']);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $row['id'], 'lab' => 'flow', 'digest' => $row['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'state' => 'running', 'review_policy' => 'model']);
        $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'reference' => 'graph', 'status' => 'queued']);
        (new RunLaneJob($lane))->handle();

        return DB::table('lab_lanes')->find($lane);
    }
}
