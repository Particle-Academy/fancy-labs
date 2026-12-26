<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewerProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteReviewerProofTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $this->app->instance(SiteModelGateway::class, new CalibratedSiteModelFixture);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(DB::table('lab_lanes')->where('id', $laneId)->value('reference') === 'mobile-overflow');
            }
        });
    }

    private function finished(): array
    {
        $run = (new SiteReviewerProof)->queue(images: false);
        foreach ($run['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }

        return $run;
    }

    public function test_proof_is_a_normal_queued_run_and_pending_does_not_pass(): void
    {
        $proof = new SiteReviewerProof;
        $run = $proof->queue(images: false);
        $this->assertCount(9, $run['lanes']);
        Queue::assertPushed(RunLaneJob::class, 1);
        $this->assertSame('pending', $proof->inspect($run['id'])['state']);
        $this->artisan('sites:prove-reviewer', ['--run' => $run['id']])->assertExitCode(2);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_simulated_contract_proof_passes_only_with_every_control_and_preserved_captures(): void
    {
        $run = $this->finished();
        $result = (new SiteReviewerProof)->inspect($run['id']);
        $this->assertSame('passed', $result['state'], json_encode($result));
        $this->assertTrue($result['checks']['premium']['ok']);
        $this->assertTrue($result['checks']['plain']['ok']);
        $this->assertTrue($result['checks']['invented-fact']['ok']);
        Queue::assertPushed(RunLaneJob::class, 9);
        $this->artisan('sites:prove-reviewer', ['--run' => $run['id']])->assertSuccessful();

        Storage::disk('local')->put('site-captures/lane-'.$run['lanes'][0]['id'].'/375.png', 'tampered');
        $broken = (new SiteReviewerProof)->inspect($run['id']);
        $this->assertSame('failed', $broken['state']);
    }

    public function test_a_reviewer_that_gives_every_page_ninety_cannot_prove_itself(): void
    {
        $run = $this->finished();
        $plain = collect($run['lanes'])->firstWhere('reference', 'plain');
        $row = DB::table('lab_lanes')->find($plain['id']);
        $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
        $report['site']['dimensions']['visual_design'] = 90;
        $report['site']['score'] = 90;
        $report['site']['professional'] = true;
        DB::table('lab_lanes')->where('id', $plain['id'])->update(['report' => json_encode($report, JSON_THROW_ON_ERROR)]);
        $result = (new SiteReviewerProof)->inspect($run['id']);
        $this->assertSame('failed', $result['state']);
        $this->assertFalse($result['checks']['plain']['ok']);
        $this->artisan('sites:prove-reviewer', ['--run' => $run['id']])->assertExitCode(1);
    }

    public function test_score_drift_or_an_unjudged_premium_repeat_cannot_pass(): void
    {
        $run = $this->finished();
        $id = $run['lanes'][0]['id'];
        $report = json_decode(DB::table('lab_lanes')->where('id', $id)->value('report'), true, flags: JSON_THROW_ON_ERROR);
        $report['site']['dimensions'] = array_fill_keys(array_keys($report['site']['dimensions']), 99);
        $report['site']['score'] = 99;
        DB::table('lab_lanes')->where('id', $id)->update(['report' => json_encode($report, JSON_THROW_ON_ERROR)]);
        $drifted = (new SiteReviewerProof)->inspect($run['id']);
        $this->assertSame('failed', $drifted['state']);
        $this->assertFalse($drifted['checks']['premium']['ok']);
        $report['site']['judged'] = false;
        DB::table('lab_lanes')->where('id', $id)->update(['report' => json_encode($report, JSON_THROW_ON_ERROR)]);
        $this->assertSame('failed', (new SiteReviewerProof)->inspect($run['id'])['state']);
    }
}
