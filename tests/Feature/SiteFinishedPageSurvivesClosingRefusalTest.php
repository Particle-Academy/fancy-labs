<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Charlotte\Laravel\RunTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PremiumReferenceFixture;
use Tests\Support\ReadyPageOps;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/*
 * flabs run 516 (test 37): Charlotte's cms_finish returned ready, then the
 * builder's CLOSING model call (the turn's reply after the tool result) needed
 * a worst-case reservation that, on top of what the page had spent, crossed the
 * per-page build limit. The harness refused it (call_budget_exceeded) and the
 * lab threw the finished page away: unjudged, "Builder budget refused", no
 * checks, no captures, no review.
 *
 * The page was finished at the ready revision and nothing changed it after.
 * A refused call spends nothing. So the lab records and judges the document as
 * of that ready, and says the closing call was refused. The limit is not
 * touched: the refused call stays refused.
 */

uses(TestCase::class, RefreshDatabase::class);

/** The real Charlotte builder, a recorded review and synthetic captures; no paid call. */
function closingRefusalLab(): object
{
    $gateway = new class implements SiteModelGateway
    {
        public int $reviews = 0;

        public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
        {
            return (new HarnessSiteModels)->build($laneId, $test, $model, $budget, $guidance, $log);
        }

        public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
        {
            $this->reviews++;
            $budget->admit(0.2);
            $budget->record(0.01, ['completion_tokens' => 100]);

            return SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90), [], [], 'Test-only verdict.');
        }
    };
    app()->instance(SiteModelGateway::class, $gateway);
    app()->instance(SitePageCapture::class, new class implements SitePageCapture
    {
        public function capture(int $laneId): array
        {
            return SiteCaptureFixtures::pages();
        }
    });

    return $gateway;
}

/**
 * Scripted Anthropic stream. Each step is [tool|null, output tokens]; the tool's
 * arguments are built against the page's revision at that call. A null tool is
 * the closing text reply. Output tokens are what the call is billed for.
 */
function closingRefusalProvider(int $laneId, array &$calls, array $script): void
{
    Http::fake(function ($request) use (&$calls, $laneId, $script) {
        $calls[] = (int) DB::table('site_budget_calls')->whereNull('actual_micros')->value('reserved_micros');
        $n = count($calls);
        $revision = (new SiteSessions)->get($laneId)['revision'];
        [$name, $out, $in] = ($script[$n - 1] ?? throw new RuntimeException('Unexpected call '.$n)) + [2 => 10];
        [$tool, $arguments] = match ($name) {
            'charlotte_brief' => [$name, (object) []],
            'cms_apply' => [$name, ['ops' => ReadyPageOps::ops('Closing refusal'), 'basedOn' => $revision]],
            'cms_edit' => ['cms_apply', ['ops' => [['t' => 'set_meta', 'patch' => ['title' => 'Edited after ready']]], 'basedOn' => $revision]],
            'cms_finish' => [$name, ['basedOn' => $revision]],
            null => [null, null],
        };
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg-'.$n, 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => $in, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $tool === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'tool-'.$n, 'name' => $tool, 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $tool === null ? ['type' => 'text_delta', 'text' => 'Done.'] : ['type' => 'input_json_delta', 'partial_json' => json_encode($arguments, JSON_THROW_ON_ERROR)]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => $out]],
            ['type' => 'message_stop'],
        ];

        return Http::response(implode('', array_map(static fn (array $e): string => 'event: '.$e['type']."\ndata: ".json_encode($e, JSON_THROW_ON_ERROR)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
}

function closingRefusalLane(): array
{
    $row = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);

    return [$run['id'], $run['lanes'][0]['id']];
}

beforeEach(function (): void {
    Queue::fake()->except([RunTurn::class]);
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['lab.site_reviewer_model' => 'claude-sonnet-5-5',
        'prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
});

it('records and judges the page as of a ready cms_finish when the closing call is refused for budget', function (): void {
    $lab = closingRefusalLab();
    PremiumReferenceFixture::seed();
    [$runId, $laneId] = closingRefusalLane();
    // The page limit stays a limit: this test LOWERS it to $0.20. Each call's
    // worst case here is about $0.13-0.15 (measured); the finish call bills
    // about $0.12, which leaves no room for the closing call's worst case.
    // That is run 516's shape ($0.61 spent + $0.40 > $1) at a scale an offline
    // fixture can reach.
    config(['lab.budget.sites.per_page_usd.sonnet' => 0.20]);
    $calls = [];
    closingRefusalProvider($laneId, $calls, [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 4096, 40000], [null, 2]]);

    (new RunLaneJob($laneId))->handle();

    expect($calls)->toHaveCount(3, 'the closing call is refused before any provider request');
    $failure = json_decode((string) DB::table('charlotte_events')->where('type', 'run.failed')->value('data_json'), true);
    expect($failure['code'] ?? null)->toBe('call_budget_exceeded');

    $lane = (new LabRuns)->find($runId)['lanes'][0];
    $site = $lane['report']['site'];
    expect((new SiteSessions)->finished($laneId))->toBeTrue()
        ->and($lab->reviews)->toBe(1)
        ->and($site['judged'])->toBeTrue()
        ->and($site['score'])->not->toBeNull()
        ->and($site['not_judged_because'])->toBeNull()
        ->and($lane['report']['captures'])->toHaveCount(3)
        ->and($site['build_closing_refused'] ?? null)->toBe('call_budget_exceeded')
        ->and($lane['status'])->not->toBe('unjudged');
    // The refused call reserved and spent nothing; nothing is left pending.
    expect(DB::table('site_budget_calls')->whereNull('actual_micros')->count())->toBe(0)
        ->and((float) DB::table('spend_ledger')->where('purpose', 'site_build')->sum('cost_usd'))->toBeLessThanOrEqual(0.20);
});

it('still refuses to judge a page whose budget ran out before any ready finish', function (): void {
    $lab = closingRefusalLab();
    [$runId, $laneId] = closingRefusalLane();
    // Too small for even the first call: nothing is ever finished.
    config(['lab.budget.sites.per_page_usd.sonnet' => 0.001]);
    $calls = [];
    closingRefusalProvider($laneId, $calls, [['charlotte_brief', 2]]);

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    expect($calls)->toBe([])
        ->and((new SiteSessions)->finished($laneId))->toBeFalse()
        ->and($lab->reviews)->toBe(0)
        ->and($site['judged'])->toBeFalse()
        ->and($site['not_judged_because'])->toStartWith('Builder budget refused:');
});

it('judges the ready revision, not the later draft, when the page moved past it and the turn was then refused', function (): void {
    // Coordinator ruling, 2026-11-13 (after run 653): a ready page is never
    // discarded. This used to leave the lane unjudged ("a write after the ready
    // finish means there is no finished page to judge"); now the page is judged
    // as cms_finish made it ready, replayed from the op log, and the failure is
    // recorded as build_failed_after_ready.
    $lab = closingRefusalLab();
    [$runId, $laneId] = closingRefusalLane();
    config(['lab.budget.sites.per_page_usd.sonnet' => 0.20]);
    $calls = [];
    // The builder writes again AFTER its ready finish, then its closing call is refused.
    closingRefusalProvider($laneId, $calls, [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 2], ['cms_edit', 4096, 40000], [null, 2]]);

    (new RunLaneJob($laneId))->handle();

    expect($calls)->toHaveCount(4);
    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    $row = DB::table('site_pages')->where('lane_id', $laneId)->first();
    expect((new SiteSessions)->finished($laneId))->toBeTrue()
        ->and($row->finished_revision)->not->toBe((new SiteSessions)->get($laneId)['revision'], 'the ready revision, not the later draft')
        ->and($lab->reviews)->toBe(1)
        ->and($site['judged'])->toBeTrue()
        ->and($site['not_judged_because'])->toBeNull()
        ->and($site['build_closing_refused'])->toBeNull()
        ->and($site['build_failed_after_ready'])->toBe('call_budget_exceeded');
});

it('measures a real Charlotte lane against the examples its run.started recorded', function (): void {
    closingRefusalLab();
    [$runId, $laneId] = closingRefusalLane();
    $calls = [];
    closingRefusalProvider($laneId, $calls, [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 2], [null, 2]]);

    (new RunLaneJob($laneId))->handle();

    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $started = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'run.started')->value('data_json'), true);
    $reuse = (new LabRuns)->find($runId)['lanes'][0]['report']['site']['motif_reuse'];
    expect($started['examples'] ?? null)->toHaveCount(2)
        ->and($reuse['examples_from'])->toBe('run.started')
        ->and($reuse['examples'])->toBe($started['examples'])
        ->and($reuse['count'])->toBe(count($reuse['hits']))
        ->and($reuse['raw_count'])->toBe(count($reuse['raw_hits']));
});
