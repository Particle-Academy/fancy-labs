<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\RunLog;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/*
 * Owner, 2026-11-13 (q_6497d32b): a per-lane override of the per-page build
 * limit, configurable and recorded on the run, shown in the lab UI. The
 * default stays what config says ($1 on Sonnet). An override is bounded by the
 * sites session cap, so it can move a lane's page limit but never past the
 * hard ceiling that already holds the whole run.
 */

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
});

function overrideTest(): array
{
    return (new LabTests)->findBySlug('saas-landing-site');
}

it('stores an override on a test lane and shows it', function (): void {
    $test = overrideTest();
    $lane = (new TestLanes)->add($test['id'], ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-opus-5-5', 'page_limit_usd' => 2.5]);

    expect($lane['page_limit_usd'])->toBe(2.5)
        ->and($lane['label'])->toContain('$2.50 / page');

    $cleared = (new TestLanes)->update($lane['id'], ['page_limit_usd' => null]);
    expect($cleared['page_limit_usd'])->toBeNull()
        ->and($cleared['label'])->not->toContain('/ page');
});

it('refuses an override that is not a positive amount within the session cap', function (mixed $bad): void {
    $test = overrideTest();
    $this->postJson('/lab/tests/'.$test['id'].'/lanes', ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'page_limit_usd' => $bad])
        ->assertStatus(422);
})->with([0, -1, 'abc', 10.01, 1_000_000]);

it('refuses an override on a reference lane, which builds nothing', function (): void {
    $test = overrideTest();
    $this->postJson('/lab/tests/'.$test['id'].'/lanes', ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium', 'page_limit_usd' => 1])
        ->assertStatus(422);
});

it('parses an override in a CLI lane spec', function (): void {
    expect(LaneCatalog::parse('php:claude-opus-5-5@2.50, php:claude-sonnet-5-5'))->toBe([
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-opus-5-5', 'reference' => null, 'page_limit_usd' => 2.5],
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'reference' => null, 'page_limit_usd' => null],
    ]);
});

it('records the override on the run lane, from a test lane or an ad hoc configuration', function (): void {
    $test = overrideTest();
    $defined = (new TestLanes)->add($test['id'], ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-opus-5-5', 'page_limit_usd' => 2.5]);
    $queued = (new LabRuns)->queue($test['id'], [$defined['id']]);
    $adhoc = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'page_limit_usd' => 0.5]]);

    expect($queued['lanes'][0]['page_limit_usd'])->toBe(2.5)
        ->and((float) DB::table('lab_lanes')->where('id', $queued['lanes'][0]['id'])->value('page_limit_usd'))->toBe(2.5)
        ->and($adhoc['lanes'][0]['page_limit_usd'])->toBe(0.5)
        ->and($adhoc['lanes'][0]['label'])->toContain('$0.50 / page');
});

it('uses the override as the page cap, and the configured default without one', function (): void {
    expect((new SiteSpendBudget('o1', 'lane-1', 'claude-sonnet-5-5', pageLimitUsd: 0.5))->snapshot()['page_cap'])->toBe(0.5)
        ->and((new SiteSpendBudget('o2', 'lane-1', 'claude-sonnet-5-5'))->snapshot()['page_cap'])->toBe(1.0)
        ->and((new SiteSpendBudget('o3', 'lane-1', 'claude-sonnet-5-5', 'site_review', pageLimitUsd: 0.5))->snapshot()['page_cap'])->toBeNull();
});

it('refuses an override above the session cap even if it reached the budget directly', function (): void {
    expect(fn () => (new SiteSpendBudget('o4', 'lane-1', 'claude-sonnet-5-5', pageLimitUsd: 50.0))->snapshot())
        ->toThrow(SiteBudgetRefused::class);
});

it('builds a lane under its recorded override, and reports the limit it ran under', function (): void {
    Storage::fake('local');
    config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
    $seen = new ArrayObject;
    app()->instance(SiteModelGateway::class, new class($seen) implements SiteModelGateway
    {
        public function __construct(private ArrayObject $seen) {}

        public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
        {
            $this->seen['page_cap'] = $budget->snapshot()['page_cap'];

            return [];
        }

        public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
        {
            return SiteVerdict::notJudged('test');
        }
    });
    app()->instance(SitePageCapture::class, new class implements SitePageCapture
    {
        public function capture(int $laneId): array
        {
            return SiteCaptureFixtures::pages();
        }
    });
    $test = overrideTest();
    $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'page_limit_usd' => 0.4]]);
    $laneId = $run['lanes'][0]['id'];

    (new RunLaneJob($laneId))->handle();

    expect($seen['page_cap'] ?? null)->toBe(0.4)
        ->and((new LabRuns)->find($run['id'])['lanes'][0]['report']['site']['page_limit'] ?? null)->toBe(0.4);
});
