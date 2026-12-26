<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Docs\SpendLedger;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\PublishedSiteGuide;
use App\Lab\Sites\SiteGuideSource;
use App\Lab\Sites\SiteGuideVersion;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Charlotte\Laravel\RunTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Prism\Browser\Exceptions\BrowserRefused;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Prism\Facades\Prism;
use Tests\Support\FakeSiteModels;
use Tests\Support\PremiumReferenceFixture;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteLabRunnerTest extends TestCase
{
    use RefreshDatabase;

    private FakeSiteModels $models;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake()->except([RunTurn::class]);
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $this->models = new FakeSiteModels;
        $this->app->instance(SiteModelGateway::class, $this->models);
        $this->capture();
    }

    private function capture(bool $overflow = false, bool $fail = false): void
    {
        $this->app->instance(SitePageCapture::class, new class($overflow, $fail) implements SitePageCapture
        {
            public function __construct(private bool $overflow, private bool $fail) {}

            public function capture(int $laneId): array
            {
                if ($this->fail) {
                    throw new BrowserRefused('capture_timeout', 'Test-only timeout.');
                }

                return SiteCaptureFixtures::pages($this->overflow);
            }
        });
    }

    private function lane(bool $control = false): array
    {
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $config = $control
            ? ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']
            : ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'];
        $run = (new LabRuns)->adhoc($row['id'], [$config]);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row), $run['id']];
    }

    public function test_checks_only_reference_run_uses_the_normal_linked_job_without_builder_or_reviewer_calls(): void
    {
        [$priorLane, $test] = $this->lane(true);
        $definition = (int) DB::table('lab_lanes')->where('id', $priorLane)->value('test_lane_id');
        $answer = $this->postJson('/lab/tests/'.$test->testId.'/queue', [
            'lanes' => [$definition], 'review_policy' => 'checks',
        ])->assertOk();
        $run = $answer->json('run');
        $id = $run['lanes'][0]['id'];
        (new RunLaneJob($id))->handle();

        $this->assertSame(0, $this->models->buildCalls);
        $this->assertSame(0, $this->models->reviewCalls, 'Checks-only controls must never enter the paid reviewer.');
        $settled = (new LabRuns)->find($run['id']);
        $this->assertSame('checks', $settled['review_policy']);
        $this->assertSame($definition, $settled['lanes'][0]['test_lane_id']);
        $this->assertSame('unjudged', $settled['lanes'][0]['status']);
        $report = $settled['lanes'][0]['report'];
        $this->assertSame('pass', $report['structural']['outcome']);
        $this->assertNull($report['site']['score']);
        $this->assertSame('Checks and captures only; model review was not requested.', $report['site']['not_judged_because']);
        $this->assertCount(3, $report['captures']);
        $this->assertDatabaseCount('spend_ledger', 0);
        $this->assertDatabaseCount('site_budget_calls', 0);
    }

    public function test_checks_only_refuses_a_model_lane_before_creating_a_run_or_dispatching_work(): void
    {
        [$priorLane, $test] = $this->lane();
        $definition = (int) DB::table('lab_lanes')->where('id', $priorLane)->value('test_lane_id');
        $before = DB::table('lab_runs')->count();
        Queue::fake();
        $this->postJson('/lab/tests/'.$test->testId.'/queue', [
            'lanes' => [$definition], 'review_policy' => 'checks',
        ])->assertStatus(422);
        $this->assertDatabaseCount('lab_runs', $before);
        Queue::assertNothingPushed();
    }

    public function test_unknown_review_policy_is_rejected_instead_of_falling_back_to_paid_review(): void
    {
        [$priorLane, $test] = $this->lane(true);
        $definition = (int) DB::table('lab_lanes')->where('id', $priorLane)->value('test_lane_id');
        $before = DB::table('lab_runs')->count();
        Queue::fake();
        $this->postJson('/lab/tests/'.$test->testId.'/queue', [
            'lanes' => [$definition], 'review_policy' => 'checkz',
        ])->assertStatus(422);
        $this->assertDatabaseCount('lab_runs', $before);
        Queue::assertNothingPushed();
    }

    public function test_failed_images_are_unjudged_and_keep_bounded_source_diagnostics_without_signed_queries(): void
    {
        [$id, $test] = $this->lane(true);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                throw new BrowserRefused('capture_images_failed', 'Test-only failed raster.', ['failed_images' => [[
                    'src' => 'https://flabs.test/site-assets/test.png?signature=must-not-appear',
                    'natural_width' => 0, 'natural_height' => 0, 'complete' => true, 'decoded' => false,
                ]], 'failed_images_total' => 1]);
            }
        });
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertSame('Capture refused: capture_images_failed.', $report->review->notJudgedBecause);
        $this->assertSame(0, $this->models->reviewCalls);
        $summary = $report->toArray();
        $this->assertSame([], $summary['captures']);
        $this->assertSame('capture_images_failed', $summary['site']['capture_failure']['code']);
        $this->assertSame('https://flabs.test/site-assets/test.png', $summary['site']['capture_failure']['failed_images'][0]['src']);
        $this->assertSame(1, $summary['site']['capture_failure']['failed_images_total']);
        $this->assertStringNotContainsString('must-not-appear', json_encode($summary));
        $this->assertSame(0.0, $summary['site']['review_cost']);
    }

    public function test_builder_uses_cms_tools_then_review_gets_images_and_costs_are_separate(): void
    {
        PremiumReferenceFixture::seed();
        [$id, $test, $runId] = $this->lane();
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertTrue($report->isClean());
        $this->assertTrue($report->toArray()['site']['reference_target']['meets'], 'A builder page is held to the premium reference (q_940013cf).');
        $this->assertTrue((new SiteSessions)->finished($id));
        $this->assertSame(1, $this->models->buildCalls);
        $this->assertSame(1, $this->models->reviewCalls);
        $this->assertCount(3, $this->models->seen->images());
        $summary = $report->toArray();
        $this->assertSame('site', $summary['kind']);
        $this->assertSame(0.02, $summary['site']['build_cost']);
        $this->assertSame(0.01, $summary['site']['review_cost']);
        $this->assertSame(0.03, (new SpendLedger)->total('sites-run:'.$runId));
        $this->assertCount(3, $summary['captures']);
        foreach ([375, 768, 1280] as $width) {
            Storage::disk('local')->assertExists('site-captures/lane-'.$id.'/'.$width.'.png');
            $this->get('/lab/sites/'.$id.'/captures/'.$width)->assertOk()
                ->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');
        }
        $this->get('/lab/sites/'.$id.'/captures/999')->assertNotFound();
        $this->get('/lab/sites/99999/captures/375')->assertNotFound();
    }

    public function test_site_reviewer_configuration_has_its_own_default_and_environment_override(): void
    {
        $environment = Env::getRepository();
        $previous = $environment->get('FLABS_SITE_REVIEWER_MODEL');
        try {
            $environment->clear('FLABS_SITE_REVIEWER_MODEL');
            $defaults = require config_path('lab.php');
            $this->assertSame('claude-sonnet-5-5', $defaults['site_reviewer_model'] ?? null);
            $environment->set('FLABS_SITE_REVIEWER_MODEL', 'claude-opus-5-5');
            $override = require config_path('lab.php');
            $this->assertSame('claude-opus-5-5', $override['site_reviewer_model']);
            $this->assertSame($defaults['model'], $override['model']);
            $this->assertSame($defaults['reviewer_model'], $override['reviewer_model']);
        } finally {
            $environment->clear('FLABS_SITE_REVIEWER_MODEL');
            if ($previous !== null) {
                $environment->set('FLABS_SITE_REVIEWER_MODEL', $previous);
            }
        }
    }

    public function test_site_review_uses_its_default_without_changing_document_models(): void
    {
        config(['lab.model' => 'claude-sonnet-5', 'lab.reviewer_model' => 'claude-opus-5']);
        [$id, $test] = $this->lane(true);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test)->toArray();
        $this->assertSame('claude-sonnet-5-5', $report['site']['review_model']);
        $this->assertSame(1, $this->models->reviewCalls);
        $this->assertSame('claude-sonnet-5', config('lab.model'));
        $this->assertSame('claude-opus-5', config('lab.reviewer_model'));
    }

    public function test_site_reviewer_override_is_independent_of_document_reviewer(): void
    {
        config(['lab.site_reviewer_model' => 'claude-haiku-5-5', 'lab.reviewer_model' => 'claude-opus-5']);
        [$id, $test] = $this->lane(true);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test)->toArray();
        $this->assertSame('claude-haiku-5-5', $report['site']['review_model']);
        $this->assertSame(1, $this->models->reviewCalls);
        $this->assertSame('claude-opus-5', config('lab.reviewer_model'));
    }

    public function test_missing_reviewer_image_bound_refuses_before_provider_or_ledger_write(): void
    {
        config(['lab.prices.models.claude-sonnet-5-5.image_token_bound' => null]);
        [$id, $test] = $this->lane(true);
        $fake = Prism::fake();
        $this->app->instance(SiteModelGateway::class, new HarnessSiteModels);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertSame('Reviewer budget refused: budget_input_unbounded.', $report->review->notJudgedBecause);
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('site_budget_calls', 0);
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    public function test_measured_mobile_overflow_overrides_a_passing_model_review(): void
    {
        [$id, $test] = $this->lane(true);
        $this->capture(overflow: true);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertFalse($report->isClean());
        $this->assertSame(['mobile_overflow'], $report->review->gatesHit);
        $this->assertSame(0.0, $report->review->score());
        $this->assertFalse($report->structural->passed());
        $this->assertSame(0, $this->models->buildCalls, 'A hand-authored control never calls the builder.');
    }

    public function test_failed_capture_cannot_call_or_grade_the_visual_reviewer(): void
    {
        [$id, $test] = $this->lane(true);
        $this->capture(fail: true);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertStringContainsString('capture_timeout', $report->review->notJudgedBecause);
        $this->assertSame(0, $this->models->reviewCalls);
        $this->assertSame([], $report->toArray()['captures']);
        $this->assertFalse($report->isClean());
    }

    public function test_missing_finish_does_not_capture_or_review_an_agent_draft(): void
    {
        [$id, $test] = $this->lane();
        $this->models->finish = false;
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertStringContainsString('page_unfinished', $report->review->notJudgedBecause);
        $this->assertSame(0, $this->models->reviewCalls);
    }

    public function test_the_normal_lane_job_dispatches_the_sites_runner_and_persists_its_verdict(): void
    {
        [$id, , $runId] = $this->lane(true);
        (new RunLaneJob($id))->handle();
        $lane = DB::table('lab_lanes')->find($id);
        $this->assertSame('clean', $lane->status, (string) $lane->error);
        $this->assertSame('done', DB::table('lab_runs')->where('id', $runId)->value('state'));
        $report = json_decode($lane->report, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(90, $report['site']['score']);
        $this->assertCount(3, $report['captures']);
        $this->assertSame('particle-academy/fancy-cms', json_decode($lane->stack, true)['writer']['name']);
        (new RunLaneJob($id))->handle();
        $this->assertSame(1, $this->models->reviewCalls, 'A settled lane is never billed a second time.');
    }

    public function test_production_gateway_refuses_an_exhausted_account_before_provider_request(): void
    {
        [$id, $test, $runId] = $this->lane();
        $other = new SiteSpendBudget('sites-run:'.$runId, 'old-page', 'claude-sonnet-5-5', 'site_review');
        $other->admit(10);
        $other->record(10);
        $fake = Prism::fake();
        $this->app->instance(SiteModelGateway::class, new HarnessSiteModels);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertStringContainsString('session_budget_exceeded', $report->review->notJudgedBecause);
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('site_budget_calls', 1);
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertEquals(10.0, DB::table('spend_ledger')->sum('cost_usd'));
    }

    public function test_a_full_session_budget_stops_the_builder_before_its_fake_provider_call(): void
    {
        [$id, $test, $runId] = $this->lane();
        $other = new SiteSpendBudget('sites-run:'.$runId, 'old-page', 'claude-sonnet-5-5', 'site_review');
        $other->admit(10);
        $other->record(10);
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertStringContainsString('session_budget_exceeded', $report->review->notJudgedBecause);
        $this->assertSame(0, $this->models->buildCalls);
        $this->assertSame(0, $this->models->reviewCalls);
    }

    public function test_the_lane_keeps_the_snapshot_taken_before_model_work(): void
    {
        [$id] = $this->lane(true);
        $actual = $this->app->make(PublishedSiteGuide::class)->current();
        $fixture = new SiteGuideVersion($actual->guide, '0.5.1', str_repeat('a', 40),
            array_diff_key($actual->stack, array_flip(['runtime', 'writer', 'guide_hash'])));
        $source = new class($fixture) implements SiteGuideSource
        {
            public int $reads = 0;

            public function __construct(private SiteGuideVersion $version) {}

            public function current(): SiteGuideVersion
            {
                $this->reads++;

                return $this->version;
            }
        };
        $this->app->instance(SiteGuideSource::class, $source);
        (new RunLaneJob($id))->handle();
        $stack = json_decode(DB::table('lab_lanes')->where('id', $id)->value('stack'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $source->reads);
        $this->assertSame($fixture->reference, $stack['writer']['reference']);
    }

    public function test_a_stale_worker_guide_stops_before_the_fake_provider_is_called(): void
    {
        [$id, $test] = $this->lane();
        $config = config('prism-harness.agent');
        $config['modes']['charlotte_builder']['system_prompt'] = 'An old guide.';
        $this->app->instance(ModeRegistry::class, new ModeRegistry($config));
        $report = $this->app->make(SiteLabRunner::class)->run($id, $test);
        $this->assertNull($report->review->score());
        $this->assertStringContainsString('guide_mode_stale', $report->review->notJudgedBecause);
        $this->assertSame(0, $this->models->buildCalls);
        $this->assertSame(0, $this->models->reviewCalls);
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }
}
