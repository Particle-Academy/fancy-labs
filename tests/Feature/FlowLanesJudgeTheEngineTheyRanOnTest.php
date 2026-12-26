<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Hermetic;
use App\Lab\LabRunner;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use FancyFlow\Capabilities\Capabilities;
use FancyFlow\Capabilities\LlmClient;
use FancyFlow\Capabilities\LlmRouteChoice;
use FancyFlow\Capabilities\LlmRouteRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A Flow lane's verdict is about the engine it ran on, and says so.
 *
 * ## What is pinned
 *
 * - A lane whose engine has no executor for a kind the TEST requires is refused
 *   when it is run or queued, by name — before a model is paid to build a graph that engine
 *   could never run.
 * - A graph using a kind the lane's engine cannot execute is UNJUDGED, not
 *   failed: nothing ran, and that is a fact about the engine.
 * - A pass on a non-PHP engine reads "runs without warnings" with no caveat:
 *   since fancy-flow#17 every engine warns, and
 *   FlowLanesWarnAboutAGraphThatDeliversNothingTest holds each lane to it.
 * - The run itself happens on the lane's engine, not on PHP.
 */
final class FlowLanesJudgeTheEngineTheyRanOnTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app()->forgetInstance(LaneRuntime::class);

        parent::tearDown();
    }

    public function test_a_lane_is_refused_for_a_kind_its_engine_cannot_execute(): void
    {
        $this->requireRuntime('node');

        $executors = new RuntimeExecutors;

        $why = $executors->refusal(TestSpec::LAB_FLOW, 'node', ['manual_trigger', 'api_request', 'wait']);
        $this->assertNotNull($why);
        $this->assertStringContainsString('api_request', $why);
        $this->assertStringContainsString('wait', $why);
        $this->assertStringNotContainsString('manual_trigger', $why, 'Only the kinds it cannot run are named.');

        // Kinds the Node engine does execute, and the lab's own, are not refused.
        $this->assertNull($executors->refusal(TestSpec::LAB_FLOW, 'node', ['for_each', 'lab_score']));

        // PHP runs every kind the lab registers.
        $this->assertNull($executors->refusal(TestSpec::LAB_FLOW, 'php', ['api_request', 'agent']));
    }

    public function test_queueing_a_flow_test_refuses_the_lane_whose_engine_lacks_a_required_kind(): void
    {
        $this->requireRuntime('node');
        Queue::fake();

        $store = new LabTests;
        $test = $store->draft(new TestSpec(
            lab: TestSpec::LAB_FLOW,
            title: 'Nightly sync',
            brief: 'Pull partner orders nightly and push a summary.',
            structural: 'It runs.',
            semantic: 'It pushes after it pulls.',
            mustUseKinds: ['schedule_trigger', 'api_request'],
            input: ['since' => '2026-08-25T00:00:00Z'],
        ), 'overseer');
        $store->requestApproval($test['id']);
        $store->approve($test['id']);

        $lanes = (new TestLanes)->replace($test['id'], [
            ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5'],
            ['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-haiku-5-5'],
        ]);

        // The queue refuses the whole request: a queue that ran the lanes it
        // could would report fewer lanes than were asked for, and look complete.
        $this->postJson("/lab/tests/{$test['id']}/queue")
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'node') && str_contains($e, 'api_request'));

        // And the node lane alone is refused by name.
        $this->postJson("/lab/test-lanes/{$lanes[1]['id']}/run")->assertStatus(422);

        $this->assertSame(0, DB::table('lab_runs')->count());
        Queue::assertNothingPushed();

        // The php lane, which can run it, still runs.
        $this->postJson("/lab/test-lanes/{$lanes[0]['id']}/run")->assertOk();
        $this->assertSame(['schedule_trigger', 'api_request'], LabRuns::requiredKinds($store->find($test['id'])));
    }

    public function test_a_graph_the_engine_cannot_execute_is_unjudged_not_failed(): void
    {
        $this->requireRuntime('node');
        Hermetic::install();
        app()->instance(LaneRuntime::class, new LaneRuntime('node'));

        $report = (new LabRunner)->runReference(...self::builtin('nightly-sync'), now: now());

        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('node engine has no executor for', $report->structural->reasoning);
        $this->assertStringContainsString('api_request', $report->structural->reasoning);
    }

    public function test_a_pass_on_another_engine_claims_the_warning_check_it_ran(): void
    {
        $this->requireRuntime('python');
        Hermetic::install();
        app()->instance(LaneRuntime::class, new LaneRuntime('python'));

        $report = (new LabRunner)->runReference(...self::builtin('batch-scoring'), now: now());

        // Until fancy-flow#17 this said the python engine could not look. Its
        // engine now warns like PHP's, so "without warnings" is a check that ran.
        $this->assertSame('pass', $report->structural->outcome->value);
        $this->assertStringContainsString('without warnings', $report->structural->reasoning);
        $this->assertEmpty(array_filter(
            $report->structural->evidence,
            static fn (string $line): bool => str_contains($line, 'cannot catch'),
        ));
    }

    public function test_the_run_happens_on_the_lanes_engine(): void
    {
        $this->requireRuntime('rust');
        Hermetic::install();
        app()->instance(LaneRuntime::class, new LaneRuntime('rust'));

        // Use distinct host clients as the oracle, rather than preserving a
        // Rust defect. PHP alone sees this sentinel; the external Rust driver
        // keeps its own first-route client. A PHP substitution would invoke
        // the sentinel before the explicit PHP control and fail below.
        $test = (new LabTests)->findBySlug('smart-routing');
        $schema = $test['reference_graph'];
        $previous = Capabilities::llmClient();
        $client = new class implements LlmClient
        {
            public int $calls = 0;

            public function chooseRoute(LlmRouteRequest $request): LlmRouteChoice
            {
                $this->calls++;

                return new LlmRouteChoice('b', 'PHP-only routing sentinel');
            }
        };
        Capabilities::setLlmClient($client);
        try {
            $rust = RuntimeExecutors::flow('rust')->run($schema, ['start' => $test['input']]);
            $this->assertSame(0, $client->calls, 'The Rust run must not use the PHP client.');
            $php = RuntimeExecutors::flow('php')->run($schema, ['start' => $test['input']]);

            $this->assertSame('a', $rust['outputs']['intent']['__port'] ?? null);
            $this->assertSame('b', $php['outputs']['intent']['__port'] ?? null);
            $this->assertSame(1, $client->calls);
            $this->assertSame('PHP-only routing sentinel', $php['outputs']['intent']['value']['reason'] ?? null);
            $this->assertSame('fancy-flow', RuntimeExecutors::flow('rust')->package()['name']);
        } finally {
            Capabilities::setLlmClient($previous);
        }
    }

    /**
     * A built-in test and its reference graph, as `runReference` takes them.
     *
     * @return array{test: LabTest, schema: array<string,mixed>}
     */
    private static function builtin(string $slug): array
    {
        $row = (new LabTests)->findBySlug($slug);

        return ['test' => LabTest::fromRow($row), 'schema' => $row['reference_graph']];
    }

    private function requireRuntime(string $runtime): void
    {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);

        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }
    }
}
