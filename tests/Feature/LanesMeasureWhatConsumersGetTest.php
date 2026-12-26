<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneActivity;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use HolySheet\Agent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Prism\Harness\Modes\ModeRegistry;
use ReflectionMethod;
use Tests\TestCase;

/**
 * A documents lane is THE way the lab measures a document agent.
 *
 * The document-builder work was measured for a night through a side command
 * (docs:experiment) that built with a private skill and judged with a rubric
 * no lane ran: nothing it did showed in the lab, and a person running the same
 * test from the page got a different agent and a different verdict. The side
 * command is gone; these pin the lane doing what it did.
 */
final class LanesMeasureWhatConsumersGetTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_document_and_site_mode_builds_with_the_guide_its_package_ships(): void
    {
        $guides = [
            'docs_workbook' => Agent::guide(),
            'docs_deck' => \DarkSlide\Agent::guide(),
            'docs_document' => \LastWord\Agent::guide(),
            'site_builder' => \FancyCms\Agent::guide(),
        ];

        foreach ($guides as $mode => $guide) {
            $this->assertStringContainsString($guide, app(ModeRegistry::class)->resolve($mode)->systemPrompt, "{$mode} does not carry its package's guide.");
        }
    }

    public function test_deck_lanes_get_layout_findings_back_by_default(): void
    {
        $this->assertTrue(config('lab.deck_lint'));
    }

    public function test_the_live_log_says_the_professional_score_and_its_cost(): void
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('quarterly-revenue-workbook');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        (new LabRuns)->runLane($lanes[0]['id']);
        $laneId = (int) DB::table('lab_lanes')->orderByDesc('id')->value('id');

        LaneActivity::fromLog($laneId, 'rendered', ['pages' => 2]);
        LaneActivity::fromLog($laneId, 'rubric', ['score' => 86.25, 'professional' => true, 'gates' => [], 'not_judged_because' => null, 'build_cost' => 0.1234, 'review_cost' => 0.02]);

        $summaries = DB::table('lab_lane_activities')->where('lane_id', $laneId)->pluck('summary')->all();
        $this->assertContains('Rendered by LibreOffice: 2 page(s).', $summaries);
        $this->assertContains('Professional review: 86.3 / 100, meets the bar. Build $0.1234, review $0.0200.', $summaries);
    }

    public function test_a_verdict_reaches_the_lane_while_it_is_still_running(): void
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('quarterly-revenue-workbook');
        $lanes = (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        (new LabRuns)->runLane($lanes[0]['id']);
        $laneId = (int) DB::table('lab_lanes')->orderByDesc('id')->value('id');
        DB::table('lab_lanes')->where('id', $laneId)->update(['status' => 'running']);

        $show = new ReflectionMethod(RunLaneJob::class, 'showVerdictNow');
        $show->invoke(new RunLaneJob($laneId), 'structural', ['outcome' => 'pass', 'reasoning' => 'Opens cleanly.']);

        $lane = DB::table('lab_lanes')->find($laneId);
        $this->assertSame('pass', $lane->structural_outcome);
        $this->assertSame('Opens cleanly.', $lane->structural_reasoning);
        $this->assertSame('running', $lane->status);
        $this->assertNull($lane->semantic_outcome);
    }
}
