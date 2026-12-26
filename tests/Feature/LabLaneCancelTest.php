<?php

declare(strict_types=1);

use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/*
 * A lane whose worker died (lane 758: an interrupted run left it "running"
 * forever) had no supported way out: cancelling a run only cancels lanes that
 * have not started. `lab:lane-cancel <id> --reason=` and the run room's
 * "Cancel stuck lane" do the same thing: mark that one lane cancelled, record
 * who, how and why as lane activity, settle the run if nothing else is left,
 * and delete nothing.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    // No lane here may run: adhoc() dispatches its first lane, and the test
    // queue is sync. A stuck lane is made by hand below.
    Queue::fake();
    Http::preventStrayRequests();
});

/** A two-lane run: the first settled clean, the second stuck running. */
function stuckLane(): array
{
    $row = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($row['id'], [
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'],
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'],
    ]);
    [$done, $stuck] = array_column($run['lanes'], 'id');
    DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'running', 'started_at' => now()]);
    DB::table('lab_lanes')->where('id', $done)->update(['status' => 'clean', 'finished_at' => now(), 'report' => json_encode(['kept' => true])]);
    DB::table('lab_lanes')->where('id', $stuck)->update(['status' => 'running', 'started_at' => now()->subHour(), 'report' => json_encode(['partial' => true])]);
    DB::table('lab_lane_activities')->insert(['lane_id' => $stuck, 'kind' => 'lane.started', 'summary' => 'Started.', 'level' => 'info', 'created_at' => now()->subHour()]);

    return [$run['id'], $done, $stuck];
}

function cancelAudit(int $laneId): ?array
{
    $row = DB::table('lab_lane_activities')->where('lane_id', $laneId)->where('kind', 'lane.cancelled')->first();

    return $row === null ? null : ['summary' => $row->summary, 'level' => $row->level] + (json_decode((string) $row->detail, true) ?: []);
}

it('cancels a stuck running lane from the CLI, audited, and deletes nothing', function (): void {
    [$runId, $done, $stuck] = stuckLane();
    $activities = DB::table('lab_lane_activities')->count();

    $this->artisan('lab:lane-cancel', ['id' => $stuck, '--reason' => 'Worker died when the run was interrupted.'])->assertExitCode(0);

    $lane = DB::table('lab_lanes')->find($stuck);
    expect($lane->status)->toBe('cancelled')
        ->and($lane->finished_at)->not->toBeNull()
        ->and(json_decode((string) $lane->report, true))->toBe(['partial' => true])
        ->and(DB::table('lab_lanes')->find($done)->status)->toBe('clean')
        ->and(DB::table('lab_lane_activities')->count())->toBe($activities + 1)
        ->and(cancelAudit($stuck))->toMatchArray(['level' => 'warning', 'reason' => 'Worker died when the run was interrupted.', 'via' => 'cli', 'previous_status' => 'running'])
        ->and(DB::table('lab_runs')->find($runId)->state)->toBe('cancelled');
});

it('refuses without a reason, and changes nothing', function (): void {
    [, , $stuck] = stuckLane();

    $this->artisan('lab:lane-cancel', ['id' => $stuck])->assertExitCode(1);
    $this->artisan('lab:lane-cancel', ['id' => $stuck, '--reason' => '   '])->assertExitCode(1);

    expect(DB::table('lab_lanes')->find($stuck)->status)->toBe('running')
        ->and(cancelAudit($stuck))->toBeNull();
});

it('refuses a settled lane and an unknown lane', function (): void {
    [, $done] = stuckLane();

    $this->artisan('lab:lane-cancel', ['id' => $done, '--reason' => 'x'])->assertExitCode(1);
    $this->artisan('lab:lane-cancel', ['id' => 999999, '--reason' => 'x'])->assertExitCode(1);

    expect(DB::table('lab_lanes')->find($done)->status)->toBe('clean')
        ->and(cancelAudit($done))->toBeNull();
});

it('leaves the run running while another lane is still queued', function (): void {
    [$runId, $done, $stuck] = stuckLane();
    DB::table('lab_lanes')->where('id', $done)->update(['status' => 'queued', 'finished_at' => null]);

    $this->artisan('lab:lane-cancel', ['id' => $stuck, '--reason' => 'stuck'])->assertExitCode(0);

    expect(DB::table('lab_runs')->find($runId)->state)->toBe('running');
});

it('does the same from the run room, recorded as the UI', function (): void {
    [$runId, , $stuck] = stuckLane();

    $this->postJson('/lab/lanes/'.$stuck.'/cancel', [])->assertStatus(422);
    expect(DB::table('lab_lanes')->find($stuck)->status)->toBe('running');

    $answer = $this->postJson('/lab/lanes/'.$stuck.'/cancel', ['reason' => 'Stuck since the restart.'])->assertOk();

    expect($answer->json('run.id'))->toBe($runId)
        ->and(collect($answer->json('run.lanes'))->firstWhere('id', $stuck)['status'])->toBe('cancelled')
        ->and(cancelAudit($stuck))->toMatchArray(['reason' => 'Stuck since the restart.', 'via' => 'ui']);
    $this->postJson('/lab/lanes/'.$stuck.'/cancel', ['reason' => 'again'])->assertStatus(409);
});
