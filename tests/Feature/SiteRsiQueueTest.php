<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\AdvanceSiteRsiJob;
use App\Jobs\RunLaneJob;
use App\Lab\Docs\SpendLedger;
use App\Lab\Sites\GuardedSiteBudget;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteReviewerProof;
use App\Lab\Sites\SiteRsi;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\QueueManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\FakeSiteModels;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/** Queue/budget contracts using explicit synthetic captures and simulated scores. */
final class SiteRsiQueueTest extends TestCase
{
    use RefreshDatabase;

    private QueueManager $realQueue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->realQueue = app('queue');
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

    private function proof(bool $finish = true): array
    {
        $run = (new SiteReviewerProof)->queue(images: false);
        if ($finish) {
            foreach ($run['lanes'] as $lane) {
                (new RunLaneJob($lane['id']))->handle();
            }
            $this->assertSame('passed', (new SiteReviewerProof)->inspect($run['id'])['state']);
        }

        return $run;
    }

    public function test_rsi_reviewer_identity_ignores_document_reviewer_changes(): void
    {
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $proof = $this->proof();
        config(['lab.reviewer_model' => 'claude-opus-5']);
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $this->assertSame('claude-sonnet-5-5', $session['review_model']);
        $this->assertSame('claude-opus-5', config('lab.reviewer_model'));
    }

    public function test_rsi_refuses_a_site_reviewer_change_after_proof(): void
    {
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $proof = $this->proof();
        config(['lab.site_reviewer_model' => 'claude-opus-5-5']);
        try {
            $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
            $this->fail('A proof for another site reviewer was accepted.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_model_changed', $error->reason);
        }
    }

    public function test_session_spend_identifies_provider_error_reservation_charges(): void
    {
        $proof = $this->proof();
        $rsi = $this->app->make(SiteRsi::class);
        $session = $rsi->start($proof['id'], 'claude-sonnet-5-5');
        $budget = new SiteSpendBudget($session['budget_session'], 'provider-error', 'claude-sonnet-5-5', 'site_improve');
        $budget->reserveCall('failed-stream', 0.1, static function (): void {});
        $budget->settleCall('failed-stream', 0.1, ['usage_known' => false, 'kind' => 'stream', 'outcome' => 'failed', 'settlement' => 'reserved_maximum']);
        $fresh = $rsi->find($session['id']);
        $this->assertSame(['provider_error_usd' => 0.1, 'unknown_usage_usd' => 0.0, 'reading_stopped_usd' => 0.0], $fresh['spend']['reservation_charges'] ?? null);
    }

    public function test_rsi_start_queues_twelve_normal_runs_with_immutable_split_and_shared_calibration_budget(): void
    {
        $proof = $this->proof();
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $this->assertSame('sites-run:'.$proof['id'], $session['budget_session']);
        $this->assertCount(1, $session['passes']);
        $this->assertCount(12, $session['passes'][0]['runs']);
        $this->assertSame(['dev' => 9, 'heldout' => 3], array_count_values(array_column($session['passes'][0]['runs'], 'split')));
        $this->assertSame(13, DB::table('lab_runs')->count());
        $this->assertSame(12, DB::table('site_rsi_runs')->count());
        $recovered = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $this->assertSame($session['id'], $recovered['id']);
        $this->assertSame(13, DB::table('lab_runs')->count(), 'Restarting must not dispatch another baseline.');
    }

    public function test_context_exists_before_immediate_dispatch_and_all_costs_use_the_same_root(): void
    {
        $proof = $this->proof();
        config(['queue.default' => 'sync']);
        Queue::swap($this->realQueue);
        Queue::fake([AdvanceSiteRsiJob::class]);
        $models = new FakeSiteModels;
        $this->app->instance(SiteModelGateway::class, $models);
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $this->assertSame(12, $models->buildCalls);
        $this->assertSame(12, $models->reviewCalls);
        $this->assertSame(0.45, (new SpendLedger)->total($session['budget_session']));
        foreach ($session['passes'][0]['runs'] as $run) {
            $row = DB::table('lab_lanes')->where('run_id', $run['id'])->first();
            $report = json_decode($row->report, true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($session['budget_session'], $report['site']['budget_session']);
        }
    }

    public function test_unproven_reviewer_cannot_start_an_rsi_session(): void
    {
        $proof = $this->proof(false);
        try {
            $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
            $this->fail('An unproven reviewer launched RSI.');
        } catch (SiteRefused $error) {
            $this->assertSame('reviewer_unproven', $error->reason);
        }
        $this->assertSame(0, DB::table('site_rsi_sessions')->count());
    }

    public function test_a_lab_installed_candidate_cannot_open_rsi_which_promotes_released_guides_only(): void
    {
        $proof = $this->proof();
        $old = $this->app->make(PublishedSiteGuide::class)->current();
        $sha = str_repeat('e', 40);
        $candidate = SiteGuideVersion::installed($old->guide, 'dev-main', $sha,
            array_diff_key($old->stack, array_flip(['runtime', 'writer', 'guide_hash'])),
            ['fancy-cms' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-cms', 'commit' => $sha, 'original' => '^0.8', 'source' => 'github']]);
        $this->app->instance(SiteGuideSource::class, new class($candidate) implements SiteGuideSource
        {
            public function __construct(private SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                return $this->version;
            }
        });
        try {
            $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
            $this->fail('A lab-installed candidate opened an RSI session.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_candidate_not_released', $error->reason);
        }
        $this->assertSame(0, DB::table('site_rsi_sessions')->count());
    }

    public function test_a_changed_candidate_cannot_bill_an_already_queued_pass(): void
    {
        $proof = $this->proof();
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $old = $this->app->make(PublishedSiteGuide::class)->current();
        $changed = new SiteGuideVersion($old->guide."\nA candidate change.\n", '0.5.1', str_repeat('b', 40),
            array_diff_key($old->stack, array_flip(['runtime', 'writer', 'guide_hash'])));
        $this->app->instance(SiteGuideSource::class, new class($changed) implements SiteGuideSource
        {
            public function __construct(private SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                return $this->version;
            }
        });
        $models = new FakeSiteModels;
        $this->app->instance(SiteModelGateway::class, $models);
        $runId = $session['passes'][0]['runs'][0]['id'];
        $id = (int) DB::table('lab_lanes')->where('run_id', $runId)->value('id');
        (new RunLaneJob($id))->handle();
        $report = json_decode(DB::table('lab_lanes')->where('id', $id)->value('report'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(0, $models->buildCalls);
        $this->assertSame(0, $models->reviewCalls);
        $this->assertStringContainsString('rsi_candidate_changed', $report['site']['not_judged_because']);
        $this->assertSame(0.09, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_a_guide_change_between_calls_preserves_build_cost_and_refuses_the_review(): void
    {
        $proof = $this->proof();
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $old = $this->app->make(PublishedSiteGuide::class)->current();
        $changed = new SiteGuideVersion($old->guide."\nA candidate change.\n", '0.5.1', str_repeat('b', 40),
            array_diff_key($old->stack, array_flip(['runtime', 'writer', 'guide_hash'])));
        $source = new class($old) implements SiteGuideSource
        {
            public function __construct(public SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                return $this->version;
            }
        };
        $this->app->instance(SiteGuideSource::class, $source);
        $models = new FakeSiteModels;
        $models->afterBuild = static fn () => $source->version = $changed;
        $this->app->instance(SiteModelGateway::class, $models);
        $id = (int) DB::table('lab_lanes')->where('run_id', $session['passes'][0]['runs'][0]['id'])->value('id');
        (new RunLaneJob($id))->handle();
        $report = json_decode(DB::table('lab_lanes')->where('id', $id)->value('report'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $models->buildCalls);
        $this->assertSame(0, $models->reviewCalls);
        $this->assertSame(0.02, $report['site']['build_cost']);
        $this->assertNull($report['site']['score']);
        $this->assertSame(0.11, (new SpendLedger)->total($session['budget_session']));
    }

    public function test_an_admitted_bill_is_settled_even_if_the_context_closes_during_the_call(): void
    {
        $open = true;
        $guarded = new GuardedSiteBudget(new SiteSpendBudget('guard-test', 'page', 'claude-sonnet-5-5'), static function () use (&$open): void {
            if (! $open) {
                throw new SiteRefused('rsi_pass_closed');
            }
        });
        $guarded->admit(0.5);
        $open = false;
        $guarded->record(0.2);
        $this->assertSame(0.2, (new SpendLedger)->total('guard-test'));
        try {
            $guarded->admit(0.1);
            $this->fail('A closed context admitted another call.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_pass_closed', $error->reason);
        }
    }
}
