<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\AdvanceSiteRsiJob;
use App\Jobs\RunLaneJob;
use App\Lab\Docs\SpendLedger;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Sites\SiteImprovement;
use App\Lab\Sites\SiteImproverGateway;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteReviewerProof;
use App\Lab\Sites\SiteRsi;
use App\Lab\Sites\SiteRunContext;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTests;
use Closure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\FakeSiteImprover;
use Tests\Support\FakeSiteModels;
use Tests\Support\PremiumReferenceFixture;
use Tests\Support\SiteAssetFixtures;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/** Lifecycle contracts only: all scores, snapshots and images are explicit fixtures. */
final class SiteRsiLifecycleTest extends TestCase
{
    /** The stored premium-reference judgment setUp seeds, in its own run (PremiumReferenceFixture). */
    private const REFERENCE_HISTORY_RUNS = 1;

    use RefreshDatabase;

    private FakeSiteImprover $improver;

    private object $source;

    private SiteGuideVersion $baselineVersion;

    private array $scores = ['dev' => 80, 'heldout' => 80];

    private mixed $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->realQueue = Queue::getFacadeRoot();
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        // RSI reads lanes that were judged: a builder lane needs the premium reference's target (q_940013cf).
        PremiumReferenceFixture::seed();
        $this->baselineVersion = $this->app->make(PublishedSiteGuide::class)->current();
        $this->source = new class($this->baselineVersion) implements SiteGuideSource
        {
            public function __construct(public SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                return $this->version;
            }
        };
        $this->app->instance(SiteGuideSource::class, $this->source);
        $this->improver = new FakeSiteImprover;
        $this->app->instance(SiteImproverGateway::class, $this->improver);
        $this->app->instance(SiteModelGateway::class, new CalibratedSiteModelFixture);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(DB::table('lab_lanes')->where('id', $laneId)->value('reference') === 'mobile-overflow');
            }
        });
    }

    private function runPass(array $pass): void
    {
        foreach ($pass['runs'] as $run) {
            $id = (int) DB::table('lab_lanes')->where('run_id', $run['id'])->value('id');
            (new RunLaneJob($id))->handle();
        }
    }

    private function baseline(?Closure $afterBuild = null): array
    {
        $proof = (new SiteReviewerProof)->queue(images: false);
        foreach ($proof['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $models = new FakeSiteModels;
        $models->afterBuild = $afterBuild;
        $models->reviewAnswer = function (int $laneId): SiteVerdict {
            $runId = DB::table('lab_lanes')->where('id', $laneId)->value('run_id');
            $split = DB::table('site_rsi_runs')->where('run_id', $runId)->value('split');

            return SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), $this->scores[$split]), [], [], 'Simulated lifecycle review.');
        };
        $this->app->instance(SiteModelGateway::class, $models);
        $rsi = $this->app->make(SiteRsi::class);
        $session = $rsi->start($proof['id'], 'claude-sonnet-5-5');
        $this->runPass($session['passes'][0]);

        return $rsi->assess($session['passes'][0]['id']);
    }

    private function publishFixture(array $session): void
    {
        $parent = $session['passes'][0];
        // Use the normalized proposal already validated by the service. This does not change vendor files.
        $answer = $parent['proposal'];
        $ids = $answer['evidence_lane_ids'];
        $proposal = SiteImprovement::parse($answer, $this->baselineVersion->guide, $ids);
        $this->source->version = new SiteGuideVersion($proposal->candidateGuide, '0.5.1', str_repeat('b', 40),
            array_diff_key($this->baselineVersion->stack, array_flip(['runtime', 'writer', 'guide_hash'])));
    }

    public function test_rsi_refuses_a_new_asset_pool_after_the_dataset_was_frozen(): void
    {
        $session = $this->baseline();
        $pass = $session['passes'][0];
        $dataset = json_decode(DB::table('site_rsi_sessions')->where('id', $session['id'])->value('dataset_json'), true, flags: JSON_THROW_ON_ERROR);
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $expected = collect($dataset)->firstWhere('test_id', $test['id']);
        $this->assertArrayHasKey('asset_manifest', $expected);
        $this->assertNull($expected['asset_manifest']);
        $directory = Storage::disk('local')->path('asset-fixture-source');
        (new SiteAssets)->import(SiteAssetFixtures::manifest($test, $directory), $directory);
        // Simulate queuing the next pass, with every other pinned input intact.
        DB::table('site_rsi_sessions')->where('id', $session['id'])->update(['state' => 'active']);
        $next = (array) DB::table('site_rsi_passes')->find($pass['id']);
        unset($next['id']);
        $next['number'] = 2;
        $next['state'] = 'queuing';
        $nextId = DB::table('site_rsi_passes')->insertGetId($next);
        $before = DB::table('lab_runs')->count();
        try {
            (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']], '', new SiteRunContext($nextId));
            $this->fail('An RSI pass silently changed the approved image pool.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_context_mismatch', $error->reason);
        }
        $this->assertSame($before, DB::table('lab_runs')->count());
    }

    public function test_proposal_sees_only_development_and_is_billed_once_under_the_shared_root(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $parent = $session['passes'][0];
        $proposed = $rsi->propose($parent['id']);
        $this->assertSame('awaiting_candidate', $proposed['state']);
        $this->assertCount(9, $this->improver->received);
        $this->assertSame(['dev'], array_values(array_unique(array_column($this->improver->received, 'split'))));
        $actualSplits = DB::table('lab_lanes as l')->join('site_rsi_runs as rr', 'rr.run_id', '=', 'l.run_id')
            ->whereIn('l.id', array_column($this->improver->received, 'lane_id'))->pluck('rr.split')->unique()->values()->all();
        $this->assertSame(['dev'], $actualSplits);
        $this->assertSame(0.46, (new SpendLedger)->total($session['budget_session']));
        $rsi->propose($parent['id']);
        $this->assertSame(1, $this->improver->calls);
    }

    public function test_exact_published_candidate_is_queued_normally_and_acceptance_is_independent(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $parentId = $session['passes'][0]['id'];
        $proposed = $rsi->propose($parentId);
        $this->publishFixture($proposed);
        $this->scores['dev'] = 90;
        $trial = $rsi->trial($parentId);
        $this->assertCount(2, $trial['passes']);
        $this->assertCount(12, $trial['passes'][1]['runs']);
        $rsi->trial($parentId);
        $this->assertSame(25 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count(), 'A repeated trial request cannot create another sweep.');
        $this->runPass($trial['passes'][1]);
        $result = $rsi->assess($trial['passes'][1]['id']);
        $this->assertTrue($result['passes'][1]['decision']['accepted']);
        $this->assertSame($result['passes'][1]['id'], $result['accepted_pass_id']);
        $this->assertSame(0.82, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_rejected_candidate_requires_the_actual_accepted_package_before_continuing(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $parentId = $session['passes'][0]['id'];
        $this->publishFixture($rsi->propose($parentId));
        $this->scores = ['dev' => 90, 'heldout' => 79];
        $trial = $rsi->trial($parentId);
        $this->runPass($trial['passes'][1]);
        $result = $rsi->assess($trial['passes'][1]['id']);
        $this->assertSame('rollback_required', $result['state']);
        $this->assertContains('heldout_regressed', $result['passes'][1]['decision']['reasons']);
        try {
            $rsi->reverted($session['id']);
            $this->fail('Rollback was confirmed while the rejected package remained installed.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_revert_pending', $error->reason);
        }
        $this->source->version = $this->baselineVersion;
        $restored = $rsi->reverted($session['id']);
        $this->assertSame('awaiting_proposal', $restored['state']);
    }

    public function test_capability_gap_stops_without_launching_a_candidate_sweep(): void
    {
        $session = $this->baseline();
        $this->improver->gap = true;
        $rsi = $this->app->make(SiteRsi::class);
        $result = $rsi->propose($session['passes'][0]['id']);
        $this->assertSame('capability_gap', $result['state']);
        $this->assertSame(13 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
    }

    public function test_unreleased_candidate_cannot_queue_a_sweep(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $id = $session['passes'][0]['id'];
        $rsi->propose($id);
        try {
            $rsi->trial($id);
            $this->fail('The installed baseline was treated as a published candidate.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_candidate_not_released', $error->reason);
        }
        $this->assertSame(13 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
        $this->assertSame(0.46, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_repeated_rejected_edit_stops_instead_of_paying_for_the_same_trial(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $id = $session['passes'][0]['id'];
        $this->publishFixture($rsi->propose($id));
        $this->scores = ['dev' => 90, 'heldout' => 79];
        $trial = $rsi->trial($id);
        $originalProposal = $trial['passes'][1]['proposal'];
        $this->runPass($trial['passes'][1]);
        $rsi->assess($trial['passes'][1]['id']);
        $this->source->version = $this->baselineVersion;
        $rsi->reverted($session['id']);
        try {
            $rsi->propose($id);
            $this->fail('A rejected guide was proposed for another identical sweep.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_repeated_candidate', $error->reason);
        }
        $result = $rsi->find($session['id']);
        $this->assertSame('failed', $result['state']);
        $this->assertSame($originalProposal, $result['passes'][1]['proposal']);
        $this->assertSame(2, $result['passes'][0]['proposal_number']);
        $this->assertSame(25 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
        $this->assertSame(0.83, (new SpendLedger)->total($session['budget_session']), 'The second improver call still has its actual bill.');
    }

    public function test_three_same_guide_passes_at_the_bar_complete_without_an_improver_call(): void
    {
        $this->scores = ['dev' => 90, 'heldout' => 90];
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        foreach ([1, 2] as $index) {
            $session = $rsi->confirm($session['id']);
            $this->runPass($session['passes'][$index]);
            $session = $rsi->assess($session['passes'][$index]['id']);
        }
        $this->assertSame('complete', $session['state']);
        $this->assertSame(0, $this->improver->calls);
        $this->assertSame(37 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
    }

    public function test_missing_lane_or_changed_fixed_reviewer_cannot_be_used_as_evidence(): void
    {
        $session = $this->baseline();
        $id = $session['passes'][0]['id'];
        $laneId = DB::table('lab_lanes')->where('run_id', $session['passes'][0]['runs'][0]['id'])->value('id');
        $report = json_decode(DB::table('lab_lanes')->where('id', $laneId)->value('report'), true, flags: JSON_THROW_ON_ERROR);
        $report['site']['review_model'] = 'a-different-reviewer';
        DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode($report, JSON_THROW_ON_ERROR)]);
        try {
            $this->app->make(SiteRsi::class)->propose($id);
            $this->fail('Changed reviewer evidence reached the improver.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_evidence_invalid', $error->reason);
        }
        DB::table('lab_lanes')->where('id', $laneId)->delete();
        DB::table('site_rsi_passes')->where('id', $id)->update(['state' => 'running']);
        DB::table('site_rsi_sessions')->where('id', $session['id'])->update(['state' => 'active']);
        $result = $this->app->make(SiteRsi::class)->assess($id);
        $this->assertSame('failed', $result['state']);
        $this->assertSame(0, $this->improver->calls);
    }

    public function test_normal_queue_settlement_notifies_the_coordinator_and_duplicate_jobs_do_not_rebill(): void
    {
        $session = $this->baseline();
        Queue::assertPushed(AdvanceSiteRsiJob::class, static fn ($job): bool => $job->sessionId === $session['id']);
        $job = new AdvanceSiteRsiJob($session['id']);
        $job->handle();
        $job->handle();
        $this->assertSame('awaiting_candidate', $this->app->make(SiteRsi::class)->find($session['id'])['state']);
        $this->assertSame(1, $this->improver->calls);
        $this->assertSame(0.46, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_sync_queue_progresses_three_complete_passes_without_assessing_partial_queue_creation(): void
    {
        $this->scores = ['dev' => 90, 'heldout' => 90];
        config(['queue.default' => 'sync']);
        Queue::swap($this->realQueue);
        $session = $this->baseline();
        $this->assertSame('complete', $session['state']);
        $this->assertCount(3, $session['passes']);
        $this->assertSame(37 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
        $this->assertSame(1.17, (new SpendLedger)->total($session['budget_session']));
        $this->assertSame(0, $this->improver->calls);
    }

    public function test_stopping_a_session_cancels_queued_normal_runs_and_closes_future_paid_phases(): void
    {
        $session = $this->baseline();
        $rsi = $this->app->make(SiteRsi::class);
        $this->publishFixture($rsi->propose($session['passes'][0]['id']));
        $trial = $rsi->trial($session['passes'][0]['id']);
        $result = $rsi->halt($session['id']);
        $this->assertSame('stopped', $result['state']);
        $this->assertSame(['cancelled'], array_values(array_unique(array_column($result['passes'][1]['runs'], 'state'))));
        (new AdvanceSiteRsiJob($session['id']))->handle();
        $this->runPass($trial['passes'][1]);
        $this->assertSame(0.46, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_ledger_routes_are_read_only_and_expose_normal_runs_and_separate_costs(): void
    {
        $session = $this->baseline();
        $before = DB::table('lab_runs')->count();
        $this->get('/sites/rsi/'.$session['id'])->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('SiteRsi')->where('session.id', $session['id'])->has('session.passes.0.runs', 12));
        $this->getJson('/lab/sites/rsi/'.$session['id'])->assertOk()
            ->assertJsonPath('session.spend.total_usd', 0.45)
            ->assertJsonPath('session.spend.site_build_usd', 0.24)
            ->assertJsonPath('session.spend.site_review_usd', 0.21)
            ->assertJsonPath('session.spend.site_improve_usd', 0)
            ->assertJsonPath('session.spend.pending_usd', 0)
            ->assertJsonPath('session.spend.cap_usd', 10);
        $this->get('/sites')->assertInertia(fn (AssertableInertia $page) => $page->where('rsiSessions.0.id', $session['id']));
        $this->assertSame($before, DB::table('lab_runs')->count());
        $this->assertSame(0, $this->improver->calls);
        $this->postJson('/lab/sites/rsi/'.$session['id'].'/stop')->assertOk()->assertJsonPath('session.state', 'stopped');
        $this->getJson('/lab/sites/rsi/00000000-0000-4000-8000-000000000000')->assertNotFound();
    }

    public function test_command_status_reads_existing_state_without_dispatching_paid_work(): void
    {
        $session = $this->baseline();
        $this->artisan('sites:rsi', ['action' => 'status', '--session' => $session['id']])
            ->expectsOutputToContain('awaiting_proposal')->assertExitCode(2);
        $this->assertSame(0, $this->improver->calls);
        $this->assertSame(13 + self::REFERENCE_HISTORY_RUNS, DB::table('lab_runs')->count());
    }

    public function test_stop_during_queue_creation_stays_stopped_and_records_the_admitted_bill(): void
    {
        config(['queue.default' => 'sync']);
        Queue::swap($this->realQueue);
        Queue::fake([AdvanceSiteRsiJob::class]);
        try {
            $this->baseline(static function (): void {
                $id = DB::table('site_rsi_sessions')->value('id');
                app(SiteRsi::class)->halt($id);
            });
            $this->fail('A stopped pass continued queue creation.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_pass_closed', $error->reason);
        }
        $session = DB::table('site_rsi_sessions')->first();
        $this->assertSame('stopped', $session->state);
        $this->assertSame('stopped', DB::table('site_rsi_passes')->value('state'));
        $this->assertSame(0.11, (new SpendLedger)->total($session->budget_session));
    }
}
