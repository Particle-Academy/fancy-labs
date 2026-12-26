<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class TestListOutcomesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_approved_specs_can_be_never_run_or_have_failed_scored_results(): void
    {
        $test = $this->approved();
        $presenter = new TestPresenter;
        $never = $presenter->summary($test);
        $this->assertSame('approved', $never['status']);
        $this->assertNull($never['runHistory']['latest']);

        $run = (new LabRuns)->queue($test['id']);
        $this->settle($run, 'failed', ['site' => ['judged' => true, 'score' => 59.7]]);
        $before = DB::table('lab_lanes')->find($run['lanes'][0]['id']);
        $latest = $presenter->summary($test)['runHistory']['latest'];
        $this->assertSame('failed', $latest['outcome']['status']);
        $this->assertSame(1, $latest['outcome']['counts']['failed']);
        $this->assertSame('2026-10-30 21:10:00', $latest['finishedAt']);
        $this->assertSame('/runs/'.$run['id'], $latest['url']);
        $this->assertSame(59.7, $latest['lanes'][0]['score']);
        $this->assertSame('approved', $presenter->summary($test)['status']);
        $this->assertEquals($before, DB::table('lab_lanes')->find($run['lanes'][0]['id']), 'Presentation must not rewrite historical evidence.');
    }

    public function test_builder_completion_and_budget_failures_are_not_quality_failures_or_review_refusals(): void
    {
        foreach (['Builder completion failed: output_limit.', 'Builder budget refused: call_budget_exceeded.', 'Page refused: page_unfinished.'] as $reason) {
            $test = $this->approved();
            $run = (new LabRuns)->queue($test['id']);
            $this->settle($run, 'unjudged', ['site' => ['judged' => false, 'score' => null, 'not_judged_because' => $reason]]);
            $latest = (new TestPresenter)->summary($test)['runHistory']['latest'];
            $this->assertSame('builder_failed', $latest['outcome']['status'], $reason);
            $this->assertSame(1, $latest['outcome']['counts']['builder_failed']);
            $this->assertNull($latest['lanes'][0]['score']);
        }
        foreach (['Checks and captures only; model review was not requested.', 'Reviewer budget refused: session_budget_exceeded.', 'Capture refused: capture_incomplete.'] as $reason) {
            $test = $this->approved();
            $run = (new LabRuns)->queue($test['id']);
            $this->settle($run, 'unjudged', ['site' => ['judged' => false, 'score' => null, 'not_judged_because' => $reason]]);
            $this->assertSame('unjudged', (new TestPresenter)->summary($test)['runHistory']['latest']['outcome']['status'], $reason);
        }
    }

    public function test_a_passed_control_cannot_hide_an_unjudged_lane_or_a_quality_failure(): void
    {
        $test = $this->approved();
        $run = (new LabRuns)->adhoc($test['id'], [
            ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5'],
            ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'plain'],
        ]);
        $this->settle($run, 'clean');
        $this->assertSame('passed', (new TestPresenter)->summary($test)['runHistory']['latest']['outcome']['status']);
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'unjudged']);
        $outcome = (new TestPresenter)->summary($test)['runHistory']['latest']['outcome'];
        $this->assertSame('unjudged', $outcome['status']);
        $this->assertSame(1, $outcome['counts']['passed']);
        $this->assertSame(1, $outcome['counts']['unjudged']);
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['status' => 'failed', 'report' => json_encode(['site' => ['judged' => true, 'score' => 0]])]);
        $latest = (new TestPresenter)->summary($test)['runHistory']['latest'];
        $this->assertSame('failed', $latest['outcome']['status']);
        $this->assertSame(0.0, $latest['lanes'][0]['score']);
    }

    public function test_latest_incomplete_and_unlinked_runs_take_precedence_over_old_successes(): void
    {
        $test = $this->approved();
        $old = (new LabRuns)->queue($test['id']);
        $this->settle($old, 'clean');
        $new = (new LabRuns)->queue($test['id']);
        $presenter = new TestPresenter;
        $this->assertSame($new['id'], $presenter->summary($test)['runHistory']['latest']['id']);
        $this->assertSame('queued', $presenter->summary($test)['runHistory']['latest']['outcome']['status']);
        DB::table('lab_lanes')->where('id', $new['lanes'][0]['id'])->update(['status' => 'running']);
        $this->assertSame('running', $presenter->summary($test)['runHistory']['latest']['outcome']['status']);
        $this->settle($new, 'cancelled');
        $this->assertSame('cancelled', $presenter->summary($test)['runHistory']['latest']['outcome']['status']);
        DB::table('lab_lanes')->where('id', $new['lanes'][0]['id'])->update(['test_lane_id' => null, 'status' => 'failed']);
        $latest = $presenter->summary($test)['runHistory']['latest'];
        $this->assertSame('failed', $latest['outcome']['status']);
        $this->assertSame('/runs/'.$new['id'], $latest['url']);
    }

    private function approved(): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Latest outcome', brief: 'An authored page.', structural: 'A valid page.', semantic: 'A professional page.'), 'operator');
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    private function settle(array $run, string $status, ?array $report = null): void
    {
        DB::table('lab_lanes')->where('run_id', $run['id'])->update(['status' => $status, 'report' => $report === null ? null : json_encode($report), 'finished_at' => '2026-10-30 21:10:00']);
        DB::table('lab_runs')->where('id', $run['id'])->update(['state' => 'done', 'finished_at' => '2026-10-30 21:10:00']);
    }
}
