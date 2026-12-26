<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\RunLaneLinks;
use App\Lab\Lanes\TestLanes;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteReviewerProof;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

final class LabRunVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Http::preventStrayRequests();
    }

    public function test_requested_configs_link_to_defined_lanes_and_repeats_share_their_definition(): void
    {
        $test = $this->approved();
        $defined = (new TestLanes)->forTest($test['id'])[0];
        $run = (new LabRuns)->adhoc($test['id'], [$this->plain(), $this->plain()]);
        $this->assertSame([$defined['id'], $defined['id']], array_column($run['lanes'], 'test_lane_id'));
        $this->assertCount(1, (new TestLanes)->forTest($test['id']));
        Queue::assertPushed(RunLaneJob::class, 1);
    }

    public function test_a_new_requested_config_uses_normal_lane_configuration_without_changing_the_gate(): void
    {
        $test = $this->approved();
        $config = ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5'];
        $run = (new LabRuns)->adhoc($test['id'], [$config]);
        $this->assertNotNull($run['lanes'][0]['test_lane_id']);
        $defined = (new TestLanes)->find($run['lanes'][0]['test_lane_id']);
        $this->assertSame($test['id'], $defined['test_id']);
        $this->assertSame('claude-sonnet-5', $defined['model']);
        $after = (new LabTests)->find($test['id']);
        $this->assertSame($test['digest'], $after['digest']);
        $this->assertSame('approved', $after['status']);
        $this->assertSame($test['digest'], LabTests::specOf($after)->digest());
    }

    public function test_ambiguous_requested_configs_refuse_before_creating_a_run(): void
    {
        $test = $this->approved();
        (new TestLanes)->add($test['id'], $this->plain());
        try {
            (new LabRuns)->adhoc($test['id'], [$this->plain()]);
            $this->fail('Ambiguous definitions must not be selected silently.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('ambiguous', strtolower($error->getMessage()));
        }
        $this->assertSame(0, DB::table('lab_runs')->where('test_id', $test['id'])->count());
    }

    public function test_unapproved_requests_cannot_create_runs_or_new_definitions(): void
    {
        $test = (new LabTests)->draft($this->spec(), 'operator');
        $count = DB::table('lab_test_lanes')->where('test_id', $test['id'])->count();
        try {
            (new LabRuns)->adhoc($test['id'], [$this->plain()]);
            $this->fail('An unapproved test cannot run.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('approved', $error->getMessage());
        }
        $this->assertSame($count, DB::table('lab_test_lanes')->where('test_id', $test['id'])->count());
        Queue::assertNothingPushed();
    }

    public function test_calibration_uses_defined_lanes_for_every_repeat_control_and_specimen(): void
    {
        $run = $this->siteRun();
        $ids = array_column($run['lanes'], 'test_lane_id');
        $this->assertCount(10, $ids);
        $this->assertNotContains(null, $ids);
        $this->assertCount(8, array_unique($ids));
        $this->assertSame($ids[0], $ids[1]);
        $this->assertSame($ids[1], $ids[2]);
        foreach ($run['lanes'] as $lane) {
            $definition = (new TestLanes)->find($lane['test_lane_id']);
            $this->assertSame($run['test_id'], $definition['test_id']);
            $this->assertSame($lane['reference'], $definition['reference']);
        }
    }

    public function test_presenter_exposes_legacy_history_and_latest_scores_instead_of_hiding_runs(): void
    {
        $run = $this->siteRun();
        $test = (new LabTests)->find($run['test_id']);
        $lane = $run['lanes'][0];
        DB::table('lab_lanes')->where('id', $lane['id'])->update([
            'test_lane_id' => null, 'status' => 'failed',
            'report' => json_encode(['site' => ['judged' => true, 'score' => 83.1]]),
        ]);
        $summary = (new TestPresenter)->summary($test);
        $this->assertSame(1, $summary['runHistory']['totalRuns']);
        $this->assertSame(1, $summary['runHistory']['unlinkedRuns']);
        $this->assertSame(1, $summary['runHistory']['unlinkedLanes']);
        $this->assertSame($run['id'], $summary['runHistory']['latest']['id']);
        $this->assertSame(83.1, $summary['runHistory']['latest']['lanes'][0]['score']);
        $this->assertSame('/runs/'.$run['id'].'?lane='.$lane['id'], $summary['runHistory']['latest']['lanes'][0]['url']);
        $this->assertSame($summary['runHistory'], (new TestPresenter)->page($test)['runHistory']);
    }

    public function test_backfill_is_dry_by_default_and_only_links_exact_unambiguous_matches(): void
    {
        $test = $this->approved();
        $other = $this->approved('Another budget');
        $run = (new LabRuns)->queue($test['id']);
        $id = $run['lanes'][0]['id'];
        DB::table('lab_lanes')->where('id', $id)->update(['test_lane_id' => null]);
        $before = DB::table('lab_lanes')->find($id);
        $service = new RunLaneLinks;
        $dry = $service->backfill();
        $this->assertSame(1, $dry['matched']);
        $this->assertSame(0, $dry['linked']);
        $this->assertNull(DB::table('lab_lanes')->find($id)->test_lane_id);
        $applied = $service->backfill(apply: true);
        $this->assertSame(1, $applied['linked']);
        $after = DB::table('lab_lanes')->find($id);
        $this->assertSame((new TestLanes)->forTest($test['id'])[0]['id'], $after->test_lane_id);
        unset($before->test_lane_id, $after->test_lane_id);
        $this->assertEquals($before, $after, 'Only the missing relationship may change, not scores, reports or timestamps.');
        $this->assertSame(0, $service->backfill(apply: true)['linked']);
        $this->assertCount(1, (new TestLanes)->forTest($other['id']));
    }

    public function test_backfill_counts_ambiguity_and_unmatched_configs_without_guessing(): void
    {
        $test = $this->approved();
        $run = (new LabRuns)->queue($test['id']);
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['test_lane_id' => null]);
        (new TestLanes)->add($test['id'], $this->plain());
        $another = (new LabRuns)->queue($test['id'], [(new TestLanes)->forTest($test['id'])[0]['id']]);
        DB::table('lab_lanes')->where('id', $another['lanes'][0]['id'])->update(['test_lane_id' => null, 'runtime' => 'node']);
        $result = (new RunLaneLinks)->backfill(apply: true);
        $this->assertSame(0, $result['linked']);
        $this->assertSame(1, $result['ambiguous']);
        $this->assertSame(1, $result['unmatched']);
        $this->assertSame(2, $result['left']);
    }

    public function test_cli_requests_use_the_same_linked_run_path(): void
    {
        $test = $this->approved();
        $this->artisan('lab:run', ['tests' => ['test-'.$test['id']], '--lane' => ['php:reference:plain'], '--no-learnings' => true])->run();
        $run = (new LabRuns)->forTest($test['id'])[0];
        $this->assertSame((new TestLanes)->forTest($test['id'])[0]['id'], $run['lanes'][0]['test_lane_id']);
        $this->assertSame($run['id'], (new TestPresenter)->summary($test)['runHistory']['latest']['id']);
        Queue::assertPushed(RunLaneJob::class, 1);
    }

    public function test_command_requires_the_reviewed_dry_plan_and_preserves_all_evidence(): void
    {
        $test = $this->approved();
        $run = (new LabRuns)->queue($test['id']);
        $id = $run['lanes'][0]['id'];
        DB::table('lab_lanes')->where('id', $id)->update(['test_lane_id' => null]);
        $this->artisan('lab:link-runs', ['--apply' => true])->assertFailed();
        $this->assertNull(DB::table('lab_lanes')->find($id)->test_lane_id);
        $dry = (new RunLaneLinks)->backfill();
        $this->artisan('lab:link-runs', ['--apply' => true, '--expect' => str_repeat('0', 64)])->assertFailed();
        $this->assertNull(DB::table('lab_lanes')->find($id)->test_lane_id);
        $this->artisan('lab:link-runs', ['--apply' => true, '--expect' => $dry['planHash'], '--json' => true])->assertSuccessful();
        $this->assertNotNull(DB::table('lab_lanes')->find($id)->test_lane_id);
    }

    public function test_zero_is_a_recorded_score_but_an_unjudged_number_is_not_a_score(): void
    {
        $run = $this->siteRun();
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['report' => json_encode(['site' => ['judged' => true, 'score' => 0]])]);
        DB::table('lab_lanes')->where('id', $run['lanes'][1]['id'])->update(['report' => json_encode(['site' => ['judged' => false, 'score' => 83.1]])]);
        $history = (new TestPresenter)->summary((new LabTests)->find($run['test_id']))['runHistory'];
        $this->assertSame(0.0, $history['latest']['lanes'][0]['score']);
        $this->assertNull($history['latest']['lanes'][1]['score']);
    }

    public function test_tampered_approved_words_cannot_create_new_definitions(): void
    {
        $test = $this->approved();
        DB::table('lab_tests')->where('id', $test['id'])->update(['brief' => 'Changed outside approval.']);
        $count = DB::table('lab_test_lanes')->where('test_id', $test['id'])->count();
        $error = null;
        try {
            (new LabRuns)->queueConfigurations($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5']]);
        } catch (RuntimeException $caught) {
            $error = $caught;
        }
        $this->assertNotNull($error);
        $this->assertStringContainsString('digest', $error->getMessage());
        $this->assertSame($count, DB::table('lab_test_lanes')->where('test_id', $test['id'])->count());
        $this->assertSame(0, DB::table('lab_runs')->where('test_id', $test['id'])->count());
    }

    public function test_a_stale_configured_identity_is_refused_instead_of_recording_the_wrong_definition(): void
    {
        $test = $this->approved();
        $definition = (new TestLanes)->forTest($test['id'])[0];
        $stale = array_replace($definition, ['runtime' => 'node']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed');
        (new RunLaneLinks)->definedLane($test['id'], $stale);
    }

    public function test_a_new_ambiguity_invalidates_the_dry_plan_without_partial_updates(): void
    {
        $test = $this->approved();
        $run = (new LabRuns)->queue($test['id']);
        $id = $run['lanes'][0]['id'];
        DB::table('lab_lanes')->where('id', $id)->update(['test_lane_id' => null]);
        $links = new RunLaneLinks;
        $dry = $links->backfill();
        (new TestLanes)->add($test['id'], $this->plain());
        try {
            $links->backfill(apply: true, expectedPlan: $dry['planHash']);
            $this->fail('A changed definition set must invalidate the reviewed plan.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('plan changed', $error->getMessage());
        }
        $this->assertNull(DB::table('lab_lanes')->find($id)->test_lane_id);
    }

    private function plain(): array
    {
        return ['runtime' => 'php', 'builder' => 'reference', 'model' => null, 'reference' => 'plain'];
    }

    private function siteRun(): array
    {
        Storage::fake('local');
        SiteFontFixtures::approved();
        (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));

        return (new SiteReviewerProof)->queue();
    }

    private function spec(string $title = 'Visibility budget'): TestSpec
    {
        return new TestSpec(lab: 'documents', title: $title, brief: 'A small budget.', structural: 'One sheet with a totals row.', semantic: 'A readable budget.', kind: 'workbook');
    }

    private function approved(string $title = 'Visibility budget'): array
    {
        $tests = new LabTests;
        $test = $tests->draft($this->spec($title), 'operator');
        (new TestLanes)->replace($test['id'], [$this->plain()]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }
}
