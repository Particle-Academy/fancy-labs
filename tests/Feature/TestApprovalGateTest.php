<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\FlowKinds;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

/**
 * draft → awaiting approval → approved → run, and no step can be skipped.
 *
 * ## Why the refusals are the assertions that matter
 *
 * A gate whose happy path works and whose refusals do not is decoration. Each
 * refusal here is checked where it bites -- the RUN endpoints, one lane and a
 * queue, not only the button -- because a page that hides a button still lets
 * anyone post to the route.
 */
final class TestApprovalGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_documents_test_runs_only_after_request_and_approval(): void
    {
        Queue::fake();
        $test = $this->documentsTest();
        $lane = (new TestLanes)->forTest($test['id'])[0];

        // Refused with the step still to take, not "no such test".
        $this->postJson("/lab/test-lanes/{$lane['id']}/run")
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'is draft'));

        // Approving a draft that was never put up for approval is refused.
        $this->postJson("/lab/tests/{$test['id']}/approve")->assertStatus(422);

        $this->postJson("/lab/tests/{$test['id']}/request-approval")
            ->assertOk()
            ->assertJsonPath('test.status', LabTests::STATUS_AWAITING);

        $this->postJson("/lab/test-lanes/{$lane['id']}/run")
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'awaiting_approval'));

        $this->postJson("/lab/tests/{$test['id']}/approve")
            ->assertOk()
            ->assertJsonPath('test.status', LabTests::STATUS_APPROVED);

        $this->postJson("/lab/test-lanes/{$lane['id']}/run")->assertOk();
        Queue::assertPushed(RunLaneJob::class, 1);
    }

    public function test_a_flow_test_is_queued_and_counted_only_once_approved(): void
    {
        Queue::fake();
        $store = new LabTests;
        $kind = FlowKinds::bare()[0];
        $test = $store->draft(new TestSpec(
            lab: TestSpec::LAB_FLOW,
            title: 'Gate me',
            brief: 'b',
            structural: 's',
            semantic: 'm',
            mustUseKinds: [$kind],
            input: ['message' => 'hello'],
        ), 'overseer');

        $this->postJson("/lab/tests/{$test['id']}/queue")->assertStatus(422);

        $store->requestApproval($test['id']);
        $this->postJson("/lab/tests/{$test['id']}/queue")->assertStatus(422);

        $store->approve($test['id']);
        $this->postJson("/lab/tests/{$test['id']}/queue")->assertOk();
        Queue::assertPushed(RunLaneJob::class, 1);
    }

    public function test_an_approved_test_is_frozen(): void
    {
        $store = new LabTests;
        $test = $this->documentsTest();
        $store->requestApproval($test['id']);
        $store->approve($test['id']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('frozen');

        $store->revise($test['id'], new TestSpec(TestSpec::LAB_DOCUMENTS, 'Changed', 'b', 's', 'm', kind: 'workbook'));
    }

    public function test_a_revision_supersedes_and_keeps_the_chain(): void
    {
        $store = new LabTests;
        $first = $this->documentsTest();
        $second = $store->revise($first['id'], new TestSpec(TestSpec::LAB_DOCUMENTS, 'Second', 'b2', 's', 'm', kind: 'workbook'));

        $this->assertSame(2, $second['revision']);
        $this->assertSame(LabTests::STATUS_SUPERSEDED, $store->find($first['id'])['status']);
        $this->assertNotSame($first['digest'], $second['digest']);

        // The list shows what can be reviewed, not the superseded wording.
        $this->assertNotContains($first['id'], array_column($store->forLab(TestSpec::LAB_DOCUMENTS), 'id'));
        $this->assertContains($second['id'], array_column($store->forLab(TestSpec::LAB_DOCUMENTS), 'id'));

        $this->get($second['url'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('LabTest')
                ->where('test.id', $second['id'])
                ->where('digestIntact', true)
                ->where('canRun', false)
                ->has('lanes', 1)
                ->has('chain', 1)
                ->where('chain.0.id', $first['id']));
    }

    public function test_words_edited_outside_the_gate_cannot_run(): void
    {
        Queue::fake();
        $store = new LabTests;
        $test = $this->documentsTest();
        $store->requestApproval($test['id']);
        $store->approve($test['id']);

        DB::table('lab_tests')->where('id', $test['id'])->update(['semantic' => 'Something nobody approved.']);

        $this->get($test['url'])
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('digestIntact', false)
                ->where('canRun', false));

        $this->postJson("/lab/tests/{$test['id']}/queue")
            ->assertStatus(422)
            ->assertJsonPath('error', fn (string $e): bool => str_contains($e, 'no longer matches its digest'));
        Queue::assertNothingPushed();
    }

    /** @return array<string,mixed> */
    private function documentsTest(): array
    {
        return (new LabTests)->draft(new TestSpec(
            lab: TestSpec::LAB_DOCUMENTS,
            title: 'A workbook',
            brief: 'Build a one-sheet revenue review.',
            structural: 'A readable xlsx.',
            semantic: 'Money reads as money.',
            kind: 'workbook',
        ), 'overseer');
    }
}
