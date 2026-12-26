<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\Charlotte\SiteCharlotteRenderer;
use App\Lab\Sites\Charlotte\SiteCritiqueArm;
use App\Lab\Sites\Charlotte\ViewportSections;
use App\Lab\Sites\CritiqueAb;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteDraftCapture;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Charlotte\Critique\CriticMode;
use Charlotte\Critique\PageRenderer;
use Charlotte\Laravel\RunTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Prism\Browser\Capture\CapturedPage;
use Prism\Browser\Capture\PageFacts;
use Prism\Prism\ValueObjects\Media\Image;
use Tests\Support\ReadyPageOps;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/*
 * Charlotte's render, critique, revise loop on the lab's lane (2026-11-13).
 * The lab supplies the renderer: its own site capture, of the DRAFT at the
 * revision cms_finish made ready (the frozen review capture does not exist
 * yet mid-turn). The critic runs on Haiku 5.5 by default, and its spend lands
 * in the run's ledger as `site_critic`, under the page and session caps the
 * build already answers to. Offline: a recorded Anthropic stream for the
 * builder, a recorded Anthropic message for the critic, synthetic captures.
 */

uses(TestCase::class, RefreshDatabase::class);

/** The lab's own site_reviewer prompt, sentence by sentence, minus the anchor scale the critic shares on purpose. */
function critiqueReviewerSentences(): array
{
    $prompt = (string) config('prism-harness.agent.modes.site_reviewer.system_prompt');
    $sentences = array_filter(array_map('trim', preg_split('/(?<=\.)\s+/', $prompt) ?: []), fn (string $s) => strlen($s) > 20);

    return array_values(array_filter($sentences, fn (string $s) => ! str_contains($s, '95 top agency work') && ! str_contains($s, 'Use these anchors')));
}

/**
 * The offline lab. The fake reviewer scores the REVISED page (hero-h at 44px,
 * what the scripted revision does) at $afterScore and any other page at
 * $beforeScore, so a test can make the revision better or worse. $draftPages,
 * when set, is what the draft capture returns (a tall page, say).
 *
 * @return object{captures: list<array{lane: int, revision: string}>, reviews: int, reviewed: list<string>, beforeScore: int, afterScore: int, draftPages: ?Closure}
 */
function critiqueLab(): object
{
    $lab = new class
    {
        public array $captures = [];

        public int $reviews = 0;

        /** `before` or `after`, per review, in call order. */
        public array $reviewed = [];

        public int $beforeScore = 90;

        public int $afterScore = 90;

        public ?Closure $draftPages = null;
    };
    app()->instance(SiteModelGateway::class, new class($lab) implements SiteModelGateway
    {
        public function __construct(private object $lab) {}

        public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
        {
            return (new HarnessSiteModels)->build($laneId, $test, $model, $budget, $guidance, $log);
        }

        public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
        {
            $this->lab->reviews++;
            $budget->admit(0.2);
            $budget->record(0.01, ['completion_tokens' => 100]);
            $size = (array) ($evidence->doc['nodes']['hero-h']['style']['base']['fontSize'] ?? []);
            $revised = ($size['value'] ?? null) === 44;
            $this->lab->reviewed[] = $revised ? 'after' : 'before';

            return SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), $revised ? $this->lab->afterScore : $this->lab->beforeScore), [], [], 'Test-only verdict.');
        }
    });
    app()->instance(SitePageCapture::class, new class implements SitePageCapture
    {
        public function capture(int $laneId): array
        {
            return SiteCaptureFixtures::pages();
        }
    });
    app()->instance(SiteDraftCapture::class, new class($lab) implements SiteDraftCapture
    {
        public function __construct(private object $lab) {}

        public function captureDraft(int $laneId, string $revision): array
        {
            $this->lab->captures[] = ['lane' => $laneId, 'revision' => $revision];

            return $this->lab->draftPages !== null ? ($this->lab->draftPages)() : SiteCaptureFixtures::pages();
        }
    });

    return $lab;
}

/**
 * A full-page capture of $height CSS px at each width, at device pixel ratio
 * 1, as prism-browser returns one: real PNG pixels, horizontal bands 100 px
 * tall, so a section's first row tells which part of the page it came from.
 *
 * @return list<CapturedPage>
 */
function tallCaptures(int $height): array
{
    return array_map(static function (int $width) use ($height): CapturedPage {
        $png = bandedPng($width, $height);

        return new CapturedPage($width, $width, 900, $height, $height, false, Image::fromRawContent($png, 'image/png'), strlen($png),
            new PageFacts($width, false, [], 0, [], 0, [], [], false));
    }, [375, 768, 1280]);
}

/** A $width x $height truecolour PNG whose rows are banded every 100 px: band n has red = n * 10. */
function bandedPng(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    for ($band = 0; $band * 100 < $height; $band++) {
        imagefilledrectangle($image, 0, $band * 100, $width - 1, min($height, ($band + 1) * 100) - 1, imagecolorallocate($image, ($band * 10) % 256, 20, 40));
    }
    ob_start();
    imagepng($image);

    return (string) ob_get_clean();
}

/** The builder's revision message in the recorded Anthropic bodies: its text and how many images ride with it. */
function builderRevisionMessage(array $bodies): ?array
{
    foreach ($bodies as $body) {
        if (($body['stream'] ?? false) !== true) {
            continue;
        }
        foreach ($body['messages'] ?? [] as $message) {
            $blocks = is_array($message['content'] ?? null) ? $message['content'] : [];
            $text = implode("\n", array_map(fn (array $b) => (string) ($b['text'] ?? ''), array_filter($blocks, fn ($b) => is_array($b) && ($b['type'] ?? null) === 'text')));
            if (($message['role'] ?? null) === 'user' && str_contains($text, 'A design critic')) {
                return ['text' => $text, 'images' => count(array_filter($blocks, fn ($b) => is_array($b) && ($b['type'] ?? null) === 'image'))];
            }
        }
    }

    return null;
}

/**
 * Offline Anthropic. Streamed requests are the builder, played from $script
 * ([tool|null, output tokens]); a non-streamed request is the critic, answered
 * with $critic. Every request body is kept.
 */
function critiqueProvider(int $laneId, array &$bodies, array $script, string $critic): void
{
    $step = 0;
    Http::fake(function ($request) use (&$bodies, &$step, $laneId, $script, $critic) {
        $body = json_decode($request->body(), true);
        $bodies[] = $body;
        if (($body['stream'] ?? false) !== true) {
            return Http::response(['id' => 'msg-critic', 'type' => 'message', 'role' => 'assistant', 'model' => $body['model'],
                'content' => [['type' => 'text', 'text' => $critic]], 'stop_reason' => 'end_turn', 'stop_sequence' => null,
                'usage' => ['input_tokens' => 9000, 'output_tokens' => 400]], 200);
        }
        $n = ++$step;
        $revision = (new SiteSessions)->get($laneId)['revision'];
        [$name, $out] = $script[$n - 1] ?? throw new RuntimeException('Unexpected builder call '.$n);
        if ($name === 'error') {
            // The provider refuses this builder call outright (run 653: the revision turn failed).
            return Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'offline fixture: refused']], 400);
        }
        [$tool, $arguments] = match ($name) {
            'charlotte_brief' => [$name, (object) []],
            'cms_apply' => [$name, ['ops' => ReadyPageOps::ops('Critique lane'), 'basedOn' => $revision]],
            'cms_revise' => ['cms_apply', ['ops' => [['t' => 'set_style', 'id' => 'hero-h', 'breakpoint' => 'base', 'patch' => ['fontSize' => ['value' => 44, 'unit' => 'px']]]], 'basedOn' => $revision]],
            'cms_finish' => [$name, ['basedOn' => $revision]],
            null => [null, null],
        };
        $events = [
            ['type' => 'message_start', 'message' => ['id' => 'msg-'.$n, 'model' => $body['model'], 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
            ['type' => 'content_block_start', 'index' => 0, 'content_block' => $tool === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'tool-'.$n, 'name' => $tool, 'input' => (object) []]],
            ['type' => 'content_block_delta', 'index' => 0, 'delta' => $tool === null ? ['type' => 'text_delta', 'text' => 'Done.'] : ['type' => 'input_json_delta', 'partial_json' => json_encode($arguments, JSON_THROW_ON_ERROR)]],
            ['type' => 'content_block_stop', 'index' => 0],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => $out]],
            ['type' => 'message_stop'],
        ];

        return Http::response(implode('', array_map(static fn (array $e): string => 'event: '.$e['type']."\ndata: ".json_encode($e, JSON_THROW_ON_ERROR)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
    });
}

function critiqueReply(): string
{
    return json_encode(['verdict' => 'revise', 'items' => [
        ['node' => 'hero-h', 'viewport' => 375, 'criterion' => 'visual_design', 'issue' => 'The h1 reads at body size; the hero has no focal point.', 'fix' => 'Set the h1 to 44px.'],
        ['node' => 'features-grid', 'viewport' => 768, 'criterion' => 'responsive', 'issue' => 'Two columns leave the third card alone.', 'fix' => 'Use 3 columns from md.'],
    ]], JSON_THROW_ON_ERROR);
}

/** The builder: build, finish, close; then the ONE revision: edit, finish, close. */
const CRITIQUE_SCRIPT = [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 2], [null, 2], ['cms_revise', 2], ['cms_finish', 2], [null, 2]];

function critiqueLane(string $model = 'claude-sonnet-5-5', ?float $pageLimit = null): array
{
    $row = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => $model, 'page_limit_usd' => $pageLimit]]);

    return [$run['id'], $run['lanes'][0]['id']];
}

beforeEach(function (): void {
    Queue::fake()->except([RunTurn::class]);
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['lab.site_reviewer_model' => 'claude-sonnet-5-5', 'charlotte.critique.enabled' => null,
        'prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
});

it('binds the lab capture as Charlotte\'s renderer, and the phpunit default keeps the loop off', function (): void {
    expect(app()->bound(PageRenderer::class))->toBeTrue()
        ->and(app(PageRenderer::class))->toBeInstanceOf(SiteCharlotteRenderer::class);
    // config/charlotte.php reads FLABS_SITE_CRITIQUE, which phpunit.xml forces off for every other test.
    expect((require config_path('charlotte.php'))['critique']['enabled'])->toBeFalse()
        ->and((require config_path('charlotte.php'))['critique']['model'])->toBe('claude-haiku-5-5');
});

it('runs the loop exactly once on a Charlotte lane: one draft capture, one critic call, one revision, judged at the revised page', function (): void {
    $lab = critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $critic = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true));
    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $result = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->value('data_json'), true);
    $revised = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.revised')->value('data_json'), true);
    $lane = (new LabRuns)->find($runId)['lanes'][0];
    $site = $lane['report']['site'];
    $finished = DB::table('site_pages')->where('lane_id', $laneId)->value('finished_revision');

    expect($lab->captures)->toHaveCount(1)
        ->and($lab->captures[0]['revision'])->toBe($result['revisionOf'])
        ->and($critic)->toHaveCount(1)
        ->and(DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->count())->toBe(1)
        ->and($result)->toMatchArray(['outcome' => 'completed', 'verdict' => 'revise', 'revision' => 'running', 'model' => 'claude-haiku-5-5'])
        ->and($revised)->toMatchArray(['revisions' => 1, 'ready' => true])
        ->and($finished)->toBe($revised['revision'])
        ->and($finished)->not->toBe($result['revisionOf'])
        ->and($lab->reviews)->toBe(2, 'the revised page, then the page as it was before the revision')
        ->and($site['judged'])->toBeTrue()
        ->and($site['critique'])->toMatchArray(['outcome' => 'completed', 'verdict' => 'revise', 'items' => 2, 'revision_ran' => true, 'revised_ready' => true, 'model' => 'claude-haiku-5-5']);
});

it('lands the critic\'s spend in the run\'s ledger, nested in the turn and counted under the build\'s page cap', function (): void {
    critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    $critic = DB::table('spend_ledger')->where('purpose', 'site_critic')->get();
    $root = $site['budget_session'];
    $build = (float) DB::table('spend_ledger')->where('purpose', 'site_build')->sum('cost_usd');
    $snapshot = (new SiteSpendBudget($root, 'lane-'.$laneId, 'claude-sonnet-5-5'))->snapshot();
    // 9000 input + 400 output tokens at Haiku 5.5 ($0.10 / $0.50 per MTok), at the
    // lab's priced maximum geo multiplier (1.1): the SDK's own priced figure.
    $expected = (9000 * 0.10 + 400 * 0.50) / 1_000_000 * 1.1;

    expect($critic)->toHaveCount(1)
        ->and($critic[0]->model)->toBe('claude-haiku-5-5')
        ->and($critic[0]->subject)->toBe('lane-'.$laneId)
        ->and($critic[0]->session)->toBe($root)
        ->and((float) $critic[0]->cost_usd)->toEqualWithDelta($expected, 1e-9)
        ->and($site['critic_cost'])->toEqualWithDelta($expected, 1e-9)
        ->and($site['critique']['cost_usd'])->toEqualWithDelta($expected, 1e-9)
        ->and($snapshot['page_spent'])->toEqualWithDelta($build + $expected, 1e-9)
        ->and($site['session_cost'])->toBeGreaterThanOrEqual($build + $expected)
        ->and(DB::table('site_budget_calls')->whereNull('actual_micros')->count())->toBe(0);
});

it('sends the critic the three captures and its own prompt, never the lab reviewer\'s or the builder\'s', function (): void {
    critiqueLab();
    [, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $critic = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true))[0];
    $system = implode("\n", array_map(fn ($s) => is_array($s) ? ($s['text'] ?? '') : (string) $s, (array) ($critic['system'] ?? [])));
    $all = json_encode($critic, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $images = array_filter(end($critic['messages'])['content'], fn (array $block) => ($block['type'] ?? null) === 'image');
    $reviewer = critiqueReviewerSentences();

    expect($critic['model'])->toBe('claude-haiku-5-5')
        ->and($images)->toHaveCount(3)
        ->and($system)->toBe(CriticMode::prompt())
        ->and($reviewer)->not->toBeEmpty()
        ->and($all)->not->toContain('You are Charlotte');
    foreach ($reviewer as $sentence) {
        expect($all)->not->toContain($sentence);
    }
});

it('refuses a critic reservation the page cap has no room for, and the reverse', function (): void {
    $root = 'sites-run:cap-test';
    config(['lab.budget.sites.per_page_usd.sonnet' => 1.00, 'lab.budget.sites.session_usd' => 10.00]);
    $build = new SiteSpendBudget($root, 'lane-1', 'claude-sonnet-5-5');
    $critic = new SiteSpendBudget($root, 'lane-1', 'claude-haiku-5-5', 'site_critic', pageLimitUsd: 1.00);
    $build->reserveCall('b1', 0.90, fn () => null);
    $build->settleCall('b1', 0.90, ['input_tokens' => 1]);

    expect(fn () => $critic->reserveCall('c1', 0.20, fn () => null))->toThrow(SiteBudgetRefused::class, 'page_budget_exceeded');
    $critic->reserveCall('c2', 0.05, fn () => null);
    $critic->settleCall('c2', 0.05, ['input_tokens' => 1]);
    expect(fn () => $build->reserveCall('b2', 0.10, fn () => null))->toThrow(SiteBudgetRefused::class, 'page_budget_exceeded')
        ->and(fn () => new SiteSpendBudget($root, 'lane-1', 'claude-haiku-5-5', 'site_critic'))->not->toThrow(Throwable::class)
        ->and(fn () => (new SiteSpendBudget($root, 'lane-1', 'claude-haiku-5-5', 'site_critic'))->reserveCall('c3', 0.01, fn () => null))
        ->toThrow(SiteBudgetRefused::class, 'model_budget_unavailable');
});

it('with the loop off, a Charlotte lane is unchanged: no capture, no critic, one finish', function (): void {
    config(['charlotte.critique.enabled' => false]);
    $lab = critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, array_slice(CRITIQUE_SCRIPT, 0, 4), critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    expect($lab->captures)->toBe([])
        ->and(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true))->toBe([])
        ->and(DB::table('charlotte_events')->where('type', 'critique.result')->count())->toBe(0)
        ->and(DB::table('spend_ledger')->where('purpose', 'site_critic')->count())->toBe(0)
        ->and($site['critique'])->toBeNull()
        ->and($site['critic_cost'])->toEqual(0)
        ->and($site['judged'])->toBeTrue();
});

// --- The critic's captures: one viewport each, native resolution (Charlotte 0.4.0) ---

it('cuts a full-page capture into viewport sections at native resolution, top first, cropped to the viewport', function (): void {
    $sections = ViewportSections::split(tallCaptures(2050)[0], 6);

    expect(array_map(fn ($s) => [$s->width, $s->part, $s->pixelWidth, $s->pixelHeight, $s->scale], $sections))->toBe([
        [375, 1, 375, 900, 1], [375, 2, 375, 900, 1], [375, 3, 375, 250, 1],
    ]);
    // Native: a section's pixels ARE the page's pixels at its offset (band 9 starts at y = 900).
    $second = imagecreatefromstring((string) $sections[1]->image->rawContent());
    expect((imagecolorat($second, 10, 0) >> 16) & 0xFF)->toBe(90)
        ->and((imagecolorat($second, 10, 99) >> 16) & 0xFF)->toBe(90)
        ->and((imagecolorat($second, 10, 100) >> 16) & 0xFF)->toBe(100);

    // A page wider than its viewport (horizontal overflow) is cropped to what the viewport shows.
    $png = bandedPng(600, 900);
    $wide = new CapturedPage(375, 600, 900, 900, 900, false, Image::fromRawContent($png, 'image/png'), strlen($png), new PageFacts(600, true, [], 0, [], 0, [], [], false));
    expect(ViewportSections::split($wide, 6)[0]->pixelWidth)->toBe(375);

    // At most $max sections; the rest are left out from the bottom, and counted.
    expect(ViewportSections::split(tallCaptures(9000)[0], 4))->toHaveCount(4)
        ->and(ViewportSections::count(tallCaptures(9000)[0]))->toBe(10);
});

it('sends the critic a tall draft as viewport sections, never one full-page strip', function (): void {
    $lab = critiqueLab();
    $lab->draftPages = fn (): array => tallCaptures(2000);
    [, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $critic = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true))[0];
    $images = array_values(array_filter(end($critic['messages'])['content'], fn (array $block) => ($block['type'] ?? null) === 'image'));
    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $result = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->value('data_json'), true);
    $sizes = array_map(fn (array $i) => array_slice((array) getimagesizefromstring(base64_decode((string) $i['source']['data'])), 0, 2), $images);

    expect($result['outcome'])->toBe('completed')
        ->and(array_column($result['captures'], 'label'))->toBe(['375-1', '375-2', '375-3', '768-1', '768-2', '768-3', '1280-1', '1280-2', '1280-3'])
        ->and($sizes)->toBe([[375, 900], [375, 900], [375, 200], [768, 900], [768, 900], [768, 200], [1280, 900], [1280, 900], [1280, 200]]);
});

// --- Judging the page before AND after the revision ------------------------------

it('judges the page before the revision as well as after, from the captures the critic saw, and counts a revision that made it worse', function (): void {
    $lab = critiqueLab();
    $lab->beforeScore = 90;
    $lab->afterScore = 80;
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $run = (new LabRuns)->find($runId);
    $site = $run['lanes'][0]['report']['site'];
    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $result = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->value('data_json'), true);
    $finished = DB::table('site_pages')->where('lane_id', $laneId)->value('finished_revision');

    expect($lab->reviewed)->toBe(['after', 'before'])
        ->and($lab->captures)->toHaveCount(1, 'the before page is judged from the critic\'s own capture, not rendered again')
        ->and($site['score'])->toEqual(80.0, 'the lane\'s own score is still the finished page\'s')
        ->and($site['critique']['ab'])->toMatchArray(['judged' => true, 'before_score' => 90.0, 'after_score' => 80.0, 'delta' => -10.0,
            'worse' => true, 'before_revision' => $result['revisionOf'], 'after_revision' => $finished, 'reason' => null])
        ->and($site['critique']['ab']['before_review_cost'])->toEqualWithDelta(0.01, 1e-9)
        ->and($site['review_cost'])->toEqualWithDelta(0.02, 1e-9)
        ->and($run['critique_ab'])->toMatchArray(['lanes' => 1, 'revised' => 1, 'judged_pairs' => 1, 'made_worse' => 1, 'improved' => 0, 'unchanged' => 0])
        ->and($run['critique_ab']['arms']['screenshot'])->toMatchArray(['lanes' => 1, 'made_worse' => 1, 'mean_delta' => -10.0])
        ->and($run['critique_ab']['arms']['text_only'])->toMatchArray(['lanes' => 0, 'made_worse' => 0, 'mean_delta' => null]);
});

it('does not count a revision that improved the page as worse', function (): void {
    $lab = critiqueLab();
    $lab->beforeScore = 80;
    $lab->afterScore = 90;
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $run = (new LabRuns)->find($runId);
    expect($run['lanes'][0]['report']['site']['critique']['ab'])->toMatchArray(['judged' => true, 'delta' => 10.0, 'worse' => false])
        ->and($run['critique_ab'])->toMatchArray(['made_worse' => 0, 'improved' => 1]);
});

it('with the loop off there is no A/B record and no second review', function (): void {
    config(['charlotte.critique.enabled' => false]);
    $lab = critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, array_slice(CRITIQUE_SCRIPT, 0, 4), critiqueReply());

    (new RunLaneJob($laneId))->handle();

    expect($lab->reviews)->toBe(1)->and((new LabRuns)->find($runId)['critique_ab'])->toBeNull();
});

// --- The A/B arms: revision with the item screenshots, or text only --------------

it('runs the revision with the item screenshots by default', function (): void {
    critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $critique = (new LabRuns)->find($runId)['lanes'][0]['report']['site']['critique'];
    expect(builderRevisionMessage($bodies))->toMatchArray(['images' => 2])
        ->and($critique)->toMatchArray(['revision_includes_screenshot' => true, 'arm' => 'screenshot', 'revision_images' => ['375-1', '768-1']]);
});

it('runs the revision as text only when the lab\'s arm says so', function (): void {
    config(['lab.sites.critique_revision_screenshot' => 'off']);
    critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $run = (new LabRuns)->find($runId);
    expect(builderRevisionMessage($bodies))->toMatchArray(['images' => 0])
        ->and($run['lanes'][0]['report']['site']['critique'])->toMatchArray(['revision_includes_screenshot' => false, 'arm' => 'text_only', 'revision_images' => []])
        ->and($run['critique_ab']['arms']['text_only']['lanes'])->toBe(1);
});

it('picks the arm per lane: on, off, or alternating by lane position', function (): void {
    $row = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($row['id'], [
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'],
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-opus-5-5'],
        ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5'],
    ]);
    $arms = fn (): array => array_map(fn (array $l) => SiteCritiqueArm::forLane($l['id']), $run['lanes']);

    config(['lab.sites.critique_revision_screenshot' => 'alternate']);
    expect($arms())->toBe([true, false, true]);
    config(['lab.sites.critique_revision_screenshot' => 'off']);
    expect($arms())->toBe([false, false, false]);
    config(['lab.sites.critique_revision_screenshot' => 'on']);
    expect($arms())->toBe([true, true, true]);
    config(['lab.sites.critique_revision_screenshot' => null]);
    expect($arms())->toBe([null, null, null], 'unset: Charlotte\'s own default applies');
});

it('summarises the A/B by arm from lane reports alone', function (): void {
    $lane = fn (?array $critique): array => ['report' => ['site' => ['critique' => $critique]]];
    $crit = fn (?bool $shot, ?array $ab, bool $ran = true): array => ['revision_ran' => $ran, 'revision_includes_screenshot' => $shot, 'ab' => $ab];
    $lanes = [
        $lane($crit(true, ['judged' => true, 'delta' => -4.0, 'worse' => true])),
        $lane($crit(true, ['judged' => true, 'delta' => 6.0, 'worse' => false])),
        $lane($crit(false, ['judged' => true, 'delta' => 0.0, 'worse' => false])),
        $lane($crit(false, ['judged' => false, 'reason' => 'before_budget_refused'])),
        $lane($crit(false, null, false)),
        $lane(null),
        ['report' => null],
    ];

    expect(CritiqueAb::summarize($lanes))->toBe([
        'lanes' => 5, 'revised' => 4, 'judged_pairs' => 3, 'made_worse' => 1, 'improved' => 1, 'unchanged' => 1, 'unjudged' => 1, 'revision_failed' => 0,
        'arms' => [
            'screenshot' => ['lanes' => 2, 'revised' => 2, 'judged_pairs' => 2, 'made_worse' => 1, 'improved' => 1, 'unchanged' => 0, 'unjudged' => 0, 'revision_failed' => 0, 'mean_delta' => 1.0],
            'text_only' => ['lanes' => 3, 'revised' => 2, 'judged_pairs' => 1, 'made_worse' => 0, 'improved' => 0, 'unchanged' => 1, 'unjudged' => 1, 'revision_failed' => 0, 'mean_delta' => 0.0],
        ],
    ])->and(CritiqueAb::summarize([$lane(null), ['report' => null]]))->toBeNull();
});

it('shows the same A/B summary on the CLI as on the run page', function (): void {
    [$runId, $laneId] = critiqueLane();
    DB::table('lab_lanes')->where('id', $laneId)->update(['report' => json_encode(['site' => ['critique' => [
        'revision_ran' => true, 'revision_includes_screenshot' => true, 'arm' => 'screenshot',
        'ab' => ['judged' => true, 'before_score' => 88.0, 'after_score' => 84.5, 'delta' => -3.5, 'worse' => true],
    ]]])]);
    $summary = (new LabRuns)->find($runId)['critique_ab'];

    expect(Artisan::call('lab:critique-ab', ['run' => $runId, '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toBe($summary);
    expect(Artisan::call('lab:critique-ab', ['run' => $runId]))->toBe(0);
    $text = Artisan::output();
    expect($text)->toContain('made worse: 1 of 1 judged')
        ->and($text)->toContain('with screenshot')
        ->and($text)->toContain('text only')
        ->and($text)->toContain('mean delta -3.5');

    $empty = (new LabRuns)->adhoc((new LabTests)->findBySlug('saas-landing-site')['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
    expect(Artisan::call('lab:critique-ab', ['run' => $empty['id']]))->toBe(0)
        ->and(Artisan::output())->toContain('no critique on this run');
});

// --- Haiku lanes: the critic on the builder's own model; thinking in the output cap ---

it('books the critic as site_critic even when the builder runs on the critic\'s own model', function (): void {
    // Run 579: a Haiku 5.5 builder with the Haiku 5.5 critic booked the
    // critic's call as site_build, so the lane reported critic_cost 0.
    critiqueLab();
    [$runId, $laneId] = critiqueLane('claude-haiku-5-5');
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    $critic = DB::table('spend_ledger')->where('purpose', 'site_critic')->get();
    $builds = DB::table('spend_ledger')->where('purpose', 'site_build')->get();
    expect(array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true)))->toHaveCount(1)
        ->and($critic)->toHaveCount(1, 'the critic call, and only it')
        ->and($critic[0]->model)->toBe('claude-haiku-5-5')
        ->and(collect($builds)->every(fn ($row) => json_decode((string) $row->usage, true)['kind'] === 'stream'))->toBeTrue('every site_build row is a streamed builder call')
        ->and($site['critic_cost'])->toBeGreaterThan(0)
        ->and($site['critic_cost'])->toEqualWithDelta((float) $critic[0]->cost_usd, 1e-9)
        ->and($site['critique']['cost_usd'])->toEqualWithDelta((float) $critic[0]->cost_usd, 1e-9);
});

it('gives a Haiku builder a per-call output cap with room for its thinking, and leaves other models\' alone', function (): void {
    // Run 581: Haiku 5.5 thinks by default and its thinking counts against
    // max_tokens; at the lab's 4096 a call spent 4000 thinking, every
    // continuation hit the cap again, and the build ended output_limit.
    critiqueLab();
    [, $laneId] = critiqueLane('claude-haiku-5-5');
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());
    (new RunLaneJob($laneId))->handle();

    $builder = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) === true));
    $critic = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) !== true));
    expect(array_unique(array_column($builder, 'max_tokens')))->toBe([16384])
        ->and($critic[0]['max_tokens'])->toBe(4096, 'the critic: Charlotte\'s 4096, thinking included');
    expect(config('lab.budget.sites.max_output_tokens_per_call'))->toBe(['default' => 4096, 'haiku' => 16384, 'fable' => 16384]);
});

it('keeps the 4096 per-call cap for a Sonnet builder', function (): void {
    critiqueLab();
    [, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());
    (new RunLaneJob($laneId))->handle();

    $builder = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) === true));
    expect(array_unique(array_column($builder, 'max_tokens')))->toBe([4096]);
});

it('gives a Fable builder the same 16384 per-call output cap as Haiku', function (): void {
    // Runs 612 and 655: Fable 5.2 writes a page in large cms_apply batches; at
    // the flat 4096 three or four calls in a row stopped at max_tokens, the
    // continuations ran out, and both builds ended output_limit. Neither was
    // near its $5 page limit. A token cap, not a cost cap.
    critiqueLab();
    // At the $5 page limit those runs used (php:claude-fable-5-2@5.00, q_53677f91).
    // At Fable's $1 default a 16384-token call's worst case cannot be admitted at
    // all, so a Fable run always needs its lane override.
    [, $laneId] = critiqueLane('claude-fable-5-2', 5.00);
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_SCRIPT, critiqueReply());
    (new RunLaneJob($laneId))->handle();

    $builder = array_values(array_filter($bodies, fn (array $b) => ($b['stream'] ?? false) === true));
    expect($builder)->not->toBe([])
        ->and(array_unique(array_column($builder, 'max_tokens')))->toBe([16384]);
});

/** Build, finish ready, close; then the revision turn's first call is refused by the provider. */
const CRITIQUE_REVISION_FAILS = [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 2], [null, 2], ['error', 0]];

/** Build, finish ready, close; the revision WRITES (hero-h to 44px), then its next call is refused. */
const CRITIQUE_REVISION_WRITES_THEN_FAILS = [['charlotte_brief', 2], ['cms_apply', 2], ['cms_finish', 2], [null, 2], ['cms_revise', 2], ['error', 0]];

it('judges the ready page when the revision turn fails after cms_finish, and records the revision as failed', function (): void {
    // Run 653: cms_finish passed, the critic answered, the revision turn failed,
    // and the lab threw the ready page away as charlotte_turn_failed ($2.99, unjudged).
    $lab = critiqueLab();
    $lab->beforeScore = 88;
    $lab->afterScore = 70;
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_REVISION_FAILS, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $run = (new LabRuns)->find($runId);
    $lane = $run['lanes'][0];
    $site = $lane['report']['site'];
    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $result = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->value('data_json'), true);
    $finished = DB::table('site_pages')->where('lane_id', $laneId)->value('finished_revision');

    expect($site['judged'])->toBeTrue('a ready page is never discarded')
        ->and($site['score'])->toEqual(88.0, 'the page as cms_finish made it ready')
        ->and($finished)->toBe($result['revisionOf'])
        ->and($site['not_judged_because'] ?? null)->toBeNull()
        ->and($site['build_failed_after_ready'])->toBeString()->not->toBe('')
        ->and($site['critique']['revision_ran'])->toBeTrue()
        ->and($site['critique']['revision_failed'])->toBe($site['build_failed_after_ready'])
        ->and($site['critique']['ab'])->toMatchArray(['judged' => false, 'reason' => 'revision_failed', 'before_score' => 88.0, 'after_score' => null,
            'before_revision' => $result['revisionOf'], 'worse' => null])
        ->and($lab->reviews)->toBe(1, 'one page, one review: there is no revised page to judge')
        ->and($run['critique_ab'])->toMatchArray(['revised' => 1, 'judged_pairs' => 0, 'revision_failed' => 1])
        ->and($run['critique_ab']['arms']['screenshot'])->toMatchArray(['revision_failed' => 1]);
});

it('judges the page as it was ready, not the half-revised draft, when the revision wrote and then failed', function (): void {
    $lab = critiqueLab();
    $lab->beforeScore = 85;
    $lab->afterScore = 60;
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, CRITIQUE_REVISION_WRITES_THEN_FAILS, critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    $session = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
    $result = json_decode((string) DB::table('charlotte_events')->where('session_id', $session)->where('type', 'critique.result')->value('data_json'), true);
    $row = DB::table('site_pages')->where('lane_id', $laneId)->first();
    $draft = (new SiteSessions)->get($laneId);
    $finishedDoc = json_decode((string) $row->finished_document_json, true);

    expect($draft['revision'])->not->toBe($result['revisionOf'], 'the revision did write to the draft')
        ->and($row->finished_revision)->toBe($result['revisionOf'], 'judged at the ready revision, not the draft')
        ->and($finishedDoc['nodes']['hero-h']['style']['base']['fontSize'] ?? null)->not->toEqual(['value' => 44, 'unit' => 'px'])
        ->and($site['judged'])->toBeTrue()
        ->and($site['score'])->toEqual(85.0)
        ->and($site['critique']['ab']['reason'])->toBe('revision_failed');
});

it('still refuses a lane whose turn failed before any page was ready', function (): void {
    critiqueLab();
    [$runId, $laneId] = critiqueLane();
    $bodies = [];
    critiqueProvider($laneId, $bodies, [['charlotte_brief', 2], ['error', 0]], critiqueReply());

    (new RunLaneJob($laneId))->handle();

    $site = (new LabRuns)->find($runId)['lanes'][0]['report']['site'];
    expect($site['judged'])->toBeFalse()
        ->and(DB::table('site_pages')->where('lane_id', $laneId)->value('finished_revision'))->toBeNull()
        ->and($site['build_failed_after_ready'] ?? null)->toBeNull();
});
