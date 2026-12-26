<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Lanes\TestLanes;
use App\Lab\LearningStore;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Tests\TestCase;

/**
 * Lanes are rows a person configures, and runs one at a time or as a queue.
 *
 * ## What is pinned
 *
 * - A test's lanes are added, changed, reordered and removed at any status, and
 *   editing them never touches the gate: they are not in the digest.
 * - A lane runs on its own, as a run of one.
 * - A queue creates every lane it was asked for but DISPATCHES ONLY THE FIRST.
 *   The next is dispatched when the previous settles -- the order is enforced
 *   by the driver, not by how many queue workers happen to be running.
 * - Cancelling a queue cancels the lanes that have not started.
 * - A lane this machine cannot run refuses the whole request before anything is
 *   created, by name.
 * - Only an approved test runs.
 * - A lane changes the BUILDER's model and never the reviewer's.
 */
final class LanesAreConfiguredAndRunOneAtATimeOrQueuedTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_new_test_starts_with_one_lane_and_a_person_configures_the_rest(): void
    {
        $test = (new LabTests)->draft($this->spec(), 'operator');
        $lanes = (new TestLanes)->forTest($test['id']);

        $this->assertCount(1, $lanes, 'A test with no lane is a test nobody can run.');
        $this->assertSame('php', $lanes[0]['runtime']);

        $added = $this->postJson("/lab/tests/{$test['id']}/lanes", ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5'])
            ->assertOk()
            ->json('lanes');
        $this->assertCount(2, $added);

        $second = $added[1]['id'];
        $this->patchJson("/lab/test-lanes/{$second}", ['model' => 'claude-opus-5'])
            ->assertOk()
            ->assertJsonPath('lanes.1.model', 'claude-opus-5');

        $this->postJson("/lab/test-lanes/{$second}/move", ['position' => 1])
            ->assertOk()
            ->assertJsonPath('lanes.0.id', $second);

        $this->deleteJson("/lab/test-lanes/{$second}")->assertOk()->assertJsonCount(1, 'lanes');
    }

    public function test_a_lane_that_is_not_a_lane_is_refused_by_name(): void
    {
        $test = (new LabTests)->draft($this->spec(), 'operator');

        $this->postJson("/lab/tests/{$test['id']}/lanes", ['runtime' => 'php', 'builder' => 'model', 'model' => 'gpt-9'])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'model must be one of'));

        $this->postJson("/lab/tests/{$test['id']}/lanes", ['runtime' => 'rust', 'builder' => 'model', 'model' => 'claude-sonnet-5'])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'runtime must be one of'));
    }

    public function test_a_control_lane_needs_something_to_control_with(): void
    {
        $flow = (new LabTests)->draft($this->flowSpec(), 'operator');

        // No reference graph on this flow test: a control lane would run as a
        // failing lane and read as a verdict about a reference that is not there.
        $this->postJson("/lab/tests/{$flow['id']}/lanes", ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'graph'])
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'no reference graph'));

        // A documents kind always has its reference documents.
        $docs = (new LabTests)->draft($this->spec(), 'operator');
        $this->postJson("/lab/tests/{$docs['id']}/lanes", ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'plain'])
            ->assertOk()
            ->assertJsonPath('lanes.1.label', 'php · Plain reference (must read as plain)');
    }

    public function test_editing_lanes_never_touches_the_gate(): void
    {
        $test = $this->approvedDocumentsTest([['runtime' => 'php', 'model' => 'claude-sonnet-5']]);

        $this->postJson("/lab/tests/{$test['id']}/lanes", ['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-opus-5'])->assertOk();

        $after = (new LabTests)->find($test['id']);
        $this->assertSame(LabTests::STATUS_APPROVED, $after['status']);
        $this->assertSame($test['digest'], $after['digest']);
        $this->assertTrue(hash_equals($after['digest'], LabTests::specOf($after)->digest()));
        $this->assertArrayNotHasKey('lanes', LabTests::specOf($after)->canonical(), 'A lane is how a test runs, not what it asks.');
    }

    public function test_one_lane_runs_on_its_own(): void
    {
        Queue::fake();
        $test = $this->approvedDocumentsTest([
            ['runtime' => 'php', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'php', 'model' => 'claude-haiku-5-5'],
        ]);
        $second = (new TestLanes)->forTest($test['id'])[1];

        $run = $this->postJson("/lab/test-lanes/{$second['id']}/run", ['guidance' => 'use the brand colours'])
            ->assertOk()
            ->json('run');

        $this->assertSame('lane', $run['mode']);
        $this->assertCount(1, $run['lanes']);
        $this->assertSame('claude-haiku-5-5', $run['lanes'][0]['model']);
        $this->assertSame($second['id'], $run['lanes'][0]['test_lane_id']);
        $this->assertSame('use the brand colours', $run['guidance']);
        $this->assertSame($test['digest'], $run['digest'], 'A run must name the digest it ran against.');
        Queue::assertPushed(RunLaneJob::class, 1);

        $this->get($run['url'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('LabRun')->has('run.lanes', 1));
    }

    public function test_a_queue_runs_its_lanes_strictly_one_after_another(): void
    {
        Queue::fake();
        $test = $this->approvedDocumentsTest([
            ['runtime' => 'php', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'php', 'model' => 'claude-haiku-5-5'],
            ['runtime' => 'php', 'model' => 'claude-opus-5'],
        ]);
        [$a, $b, $c] = array_column((new TestLanes)->forTest($test['id']), 'id');

        // The order a person asked for, not the configured order.
        $run = $this->postJson("/lab/tests/{$test['id']}/queue", ['lanes' => [$c, $a, $b]])->assertOk()->json('run');

        $this->assertSame('queue', $run['mode']);
        $this->assertSame([$c, $a, $b], array_column($run['lanes'], 'test_lane_id'));
        $this->assertSame(['queued', 'queued', 'queued'], array_column($run['lanes'], 'status'));

        // ONLY THE FIRST is handed to a worker. Dispatching all three would make
        // "one after another" true only while a single worker happened to run.
        Queue::assertPushed(RunLaneJob::class, 1);
        Queue::assertPushed(RunLaneJob::class, fn (RunLaneJob $job): bool => $job->laneId === $run['lanes'][0]['id']);

        // The first lane is running: nothing more may start.
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'running']);
        LabRuns::advance($run['id']);
        Queue::assertPushed(RunLaneJob::class, 1);

        // It settles: the next one, and only it.
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'clean']);
        LabRuns::advance($run['id']);
        LabRuns::advance($run['id']); // a second caller arriving at the same moment dispatches nothing more
        Queue::assertPushed(RunLaneJob::class, 2);
        Queue::assertPushed(RunLaneJob::class, fn (RunLaneJob $job): bool => $job->laneId === $run['lanes'][1]['id']);
    }

    public function test_cancelling_a_queue_cancels_the_lanes_that_have_not_started(): void
    {
        Queue::fake();
        $test = $this->approvedDocumentsTest([
            ['runtime' => 'php', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'php', 'model' => 'claude-haiku-5-5'],
        ]);
        $run = (new LabRuns)->queue($test['id']);

        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'running']);

        $cancelled = $this->postJson("/lab/runs/{$run['id']}/cancel")->assertOk()->json('run');

        $this->assertSame(['running', 'cancelled'], array_column($cancelled['lanes'], 'status'));
        // A lane already running finishes -- killing a build mid-conversation
        // bills for a result nobody can read -- so the run is still open.
        $this->assertSame('running', $cancelled['state']);

        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'clean']);
        LabRuns::advance($run['id']);

        $this->assertSame('done', (new LabRuns)->find($run['id'])['state']);
        Queue::assertPushed(RunLaneJob::class, 1);
    }

    public function test_a_lane_this_machine_cannot_run_refuses_the_whole_queue(): void
    {
        Queue::fake();

        // A machine WITHOUT the Python lanes installed, pinned here rather than
        // assumed: the developer machine this was written on has them.
        config(['lab.lanes.python_venv' => storage_path('framework/testing/no-venv-'.bin2hex(random_bytes(3)))]);
        RuntimeExecutors::forget();
        $test = $this->approvedDocumentsTest([
            ['runtime' => 'php', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'python', 'model' => 'claude-sonnet-5'],
        ]);

        $this->postJson("/lab/tests/{$test['id']}/queue")
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'python'));

        // Not the php lane quietly queued on its own: fewer lanes than were
        // asked for would look complete.
        $this->assertSame(0, DB::table('lab_runs')->count());
        Queue::assertNothingPushed();
    }

    public function test_only_an_approved_test_runs(): void
    {
        Queue::fake();
        $test = (new LabTests)->draft($this->spec(), 'overseer');
        $lane = (new TestLanes)->forTest($test['id'])[0];

        $this->postJson("/lab/test-lanes/{$lane['id']}/run")->assertStatus(422);
        $this->postJson("/lab/tests/{$test['id']}/queue")->assertStatus(422);
        Queue::assertNothingPushed();
        $this->assertSame(0, DB::table('lab_runs')->count());
    }

    public function test_a_revision_keeps_the_lanes_a_person_set_up(): void
    {
        $test = (new LabTests)->draft($this->spec(), 'operator');
        (new TestLanes)->replace($test['id'], [
            ['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-opus-5'],
            ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium'],
        ]);

        $revised = (new LabTests)->revise($test['id'], $this->spec('A sharper brief.'));

        $this->assertSame(
            ['node · Opus 5', 'php · Premium reference (must pass)'],
            array_column((new TestLanes)->forTest($revised['id']), 'label'),
        );
        $this->assertSame([], (new TestLanes)->forTest($test['id']), 'The superseded revision has nothing left to run.');
    }

    /**
     * The build runs on the lane's model and the lane records every step.
     *
     * The agent here writes nothing, so the runner stops before the reviewer --
     * this test does not reach the judge and does not claim to. The reviewer is
     * kept constant by construction: it runs in its own `reviewer` session that
     * the lane's model is never applied to.
     */
    public function test_a_lane_builds_on_its_model_and_records_its_steps(): void
    {
        $prism = Prism::fake([
            TextResponseFake::make()->withText('I could not write the document.'),
        ]);

        Queue::fake();
        $test = $this->approvedDocumentsTest([['runtime' => 'php', 'model' => 'claude-haiku-5-5']]);
        $run = (new LabRuns)->queue($test['id']);
        $laneId = $run['lanes'][0]['id'];

        (new RunLaneJob($laneId))->handle();

        $lane = (new LabRuns)->find($run['id'])['lanes'][0];

        // The agent never called the writer, so the lane is not clean -- and says
        // why, rather than reading as a pass.
        $this->assertSame('failed', $lane['status']);
        $this->assertSame('fail', $lane['structural']);
        $this->assertSame('claude-haiku-5-5', $lane['stack']['model']);
        $this->assertSame('php', $lane['stack']['runtime']);
        $this->assertSame('done', (new LabRuns)->find($run['id'])['state']);

        $prism->assertRequest(function (array $requests): void {
            $this->assertNotEmpty($requests);
            // The build, on the lane's model.
            $this->assertSame('claude-haiku-5-5', $requests[0]->model());
        });

        $kinds = DB::table('lab_lane_activities')->where('lane_id', $laneId)->orderBy('id')->pluck('kind')->all();
        $this->assertSame('lane.queued', $kinds[0]);
        $this->assertContains('lane.started', $kinds);
        $this->assertContains('thought', $kinds, 'What the agent said is a step of its own.');
        $this->assertContains('built', $kinds);
        $this->assertSame('lane.failed', end($kinds));
    }

    public function test_a_lane_that_crashes_still_hands_the_queue_its_next_lane(): void
    {
        Queue::fake();
        $test = $this->approvedDocumentsTest([
            ['runtime' => 'php', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'php', 'model' => 'claude-haiku-5-5'],
        ]);
        $run = (new LabRuns)->queue($test['id']);
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'running']);

        // The worker died; the queue must not stall behind it.
        (new RunLaneJob($run['lanes'][0]['id']))->failed(new \RuntimeException('killed'));

        $this->assertSame('failed', (new LabRuns)->find($run['id'])['lanes'][0]['status']);
        Queue::assertPushed(RunLaneJob::class, fn (RunLaneJob $job): bool => $job->laneId === $run['lanes'][1]['id']);
    }

    public function test_a_lane_whose_test_lost_its_approval_refuses_when_it_starts(): void
    {
        Queue::fake();
        $test = $this->approvedDocumentsTest([['runtime' => 'php', 'model' => 'claude-sonnet-5']]);
        $run = (new LabRuns)->queue($test['id']);

        // Words edited outside the gate after the queue was created.
        DB::table('lab_tests')->where('id', $test['id'])->update(['brief' => 'Something nobody approved.']);

        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $lane = (new LabRuns)->find($run['id'])['lanes'][0];
        $this->assertSame('failed', $lane['status']);
        $this->assertStringContainsString('no longer matches its digest', (string) $lane['error']);
    }

    /**
     * A flow control that works reads as working.
     *
     * Its semantic verdict is UNKNOWN by construction -- the reference graph was
     * authored to the expectation -- so a lane that settled on both verdicts
     * showed every passing control as "unjudged", indistinguishable from one the
     * lab could not read.
     */
    public function test_a_flow_control_lane_settles_on_its_structural_verdict(): void
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('batch-scoring');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'graph']]);

        $run = (new LabRuns)->runLane($lanes[0]['id']);
        (new RunLaneJob($run['lanes'][0]['id']))->handle();

        $lane = (new LabRuns)->find($run['id'])['lanes'][0];

        $this->assertSame('pass', $lane['structural']);
        $this->assertSame('unknown', $lane['semantic'], 'The semantic verdict is still recorded as what it is.');
        $this->assertSame('clean', $lane['status']);

        // Its steps say what a control is, rather than narrating an agent that
        // was never there.
        $steps = DB::table('lab_lane_activities')->where('lane_id', $lane['id'])->pluck('summary', 'kind')->all();
        $this->assertStringContainsString('no agent involved', $steps['built']);
        $this->assertStringContainsString('does not apply to a control', $steps['verdict']);
    }

    /**
     * A flow lane a model built files its 0L and says where.
     *
     * The lane job called `LearningFiler::file()` with one of its three
     * arguments, so every model-built flow lane would have thrown after the
     * agent was paid -- and nothing ran that path, because every other lane test
     * is a documents lane or a control.
     */
    public function test_a_model_built_flow_lane_files_its_learning_and_names_it(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'flabs-learnings-'.bin2hex(random_bytes(4));
        config(['lab.file_learnings' => true, 'lab.learnings_path' => $dir]);
        Prism::fake([TextResponseFake::make()->withText('I did not build anything.')]);
        Queue::fake();

        try {
            $test = (new LabTests)->findBySlug('batch-scoring');
            $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5']]);
            $run = (new LabRuns)->runLane($lanes[0]['id']);
            (new RunLaneJob($run['lanes'][0]['id']))->handle();

            $lane = (new LabRuns)->find($run['id'])['lanes'][0];

            $this->assertSame('failed', $lane['status'], (string) $lane['error']);
            $this->assertNull($lane['error'], 'The lane crashed instead of settling on a verdict.');

            $learningId = $lane['report']['learning_id'] ?? null;
            $this->assertNotNull($learningId, 'The lane filed no 0L, or did not say which.');
            // The id the findings store keys on, so the page can act on it.
            $this->assertMatchesRegularExpression('/^0L-\d{4}$/', $learningId);
            $this->assertNotNull((new LearningStore)->find($learningId), 'The lane names a 0L the findings store cannot find.');

            // The test page reads it from the latest result.
            $latest = (new TestPresenter)->summary((new LabTests)->find($test['id']))['lanes'][0]['latest'];
            $this->assertSame($learningId, $latest['learningId']);
            $this->assertSame('model', $latest['builder']);
            $this->assertSame([], $latest['kindsUsed']);

            $verdict = DB::table('lab_lane_activities')->where('lane_id', $lane['id'])->where('kind', 'verdict')->value('summary');
            $this->assertStringContainsString("filed as {$learningId}", (string) $verdict);
        } finally {
            array_map(static fn (string $f) => @unlink($dir.'/'.$f), array_diff(scandir($dir) ?: [], ['.', '..']));
            @rmdir($dir);
        }
    }

    /** @param list<array{runtime:string, model:string}> $lanes */
    private function approvedDocumentsTest(array $lanes): array
    {
        $tests = new LabTests;
        $test = $tests->draft($this->spec(), 'overseer');
        (new TestLanes)->replace($test['id'], array_map(static fn (array $l): array => $l + ['builder' => LaneCatalog::BUILDER_MODEL], $lanes));
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    private function spec(string $brief = 'A one-sheet budget with a totals row.'): TestSpec
    {
        return new TestSpec(
            lab: TestSpec::LAB_DOCUMENTS,
            title: 'Budget',
            brief: $brief,
            structural: 'One sheet, a header row, a totals row using SUM.',
            semantic: 'Someone could forward it to finance without editing it.',
            kind: 'workbook',
        );
    }

    private function flowSpec(): TestSpec
    {
        return new TestSpec(
            lab: TestSpec::LAB_FLOW,
            title: 'Echo',
            brief: 'Take the incoming message and log it.',
            structural: 'A trigger feeding a log node.',
            semantic: 'The logged line contains the message.',
            mustUseKinds: ['log'],
            input: ['message' => 'hello'],
        );
    }
}
