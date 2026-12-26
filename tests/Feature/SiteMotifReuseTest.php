<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\MotifReuse;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Tests\LabTests;
use Charlotte\Design\Examples;
use Charlotte\Laravel\RunTurn;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSiteModels;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/*
 * Owner, 2026-11-13 (q_6497d32b): a metric for motif reuse. Paid runs showed
 * builders copying the guide's worked-example motifs (a round stamp badge, a
 * key-fact tile panel) onto unrelated briefs. Each lane's report now says
 * which built nodes carry a distinctive example motif, by id or by shape, and
 * the run room shows it.
 *
 * The motifs come from Charlotte's example pool (Charlotte\Design\Examples)
 * when the installed Charlotte has one, else from the two examples the older
 * guide carried. `source` says which, so a zero is never read without its corpus.
 */

uses(TestCase::class, RefreshDatabase::class);

function motifDoc(array $nodes): array
{
    return ['id' => 'p', 'nodes' => $nodes];
}

function px(int $v): array
{
    return ['value' => $v, 'unit' => 'px'];
}

it('finds a motif reused by id and by shape, and nothing on an unrelated page', function (): void {
    $byId = MotifReuse::measure(motifDoc([
        'hero-stamp' => ['id' => 'hero-stamp', 'type' => 'shape', 'layout' => 'stack', 'parent' => 'hero', 'style' => ['base' => []]],
    ]));
    $byShape = MotifReuse::measure(motifDoc([
        'my-badge' => ['id' => 'my-badge', 'type' => 'shape', 'layout' => 'stack', 'parent' => 'hero', 'style' => ['base' => ['radius' => px(999), 'padding' => px(40)]]],
        'my-tiles' => ['id' => 'my-tiles', 'type' => 'frame', 'layout' => 'grid', 'parent' => 'hero', 'style' => ['base' => ['columns' => 2, 'border' => '1px solid #e2e8f0', 'radius' => px(16)]]],
    ]));
    $none = MotifReuse::measure(motifDoc([
        'hero' => ['id' => 'hero', 'type' => 'section', 'parent' => null, 'style' => ['base' => ['radius' => px(8)]]],
    ]));

    // Matching is pool-wide (raw); which of those count depends on what the session was shown.
    expect($byId['raw_count'])->toBe(1)
        ->and($byId['raw_hits'][0])->toMatchArray(['motif' => 'hero-stamp', 'node' => 'hero-stamp', 'by' => 'id'])
        ->and(array_column($byShape['raw_hits'], 'motif'))->toEqualCanonicalizing(['hero-stamp', 'hero-panel'])
        ->and(array_unique(array_column($byShape['raw_hits'], 'by')))->toBe(['shape'])
        ->and($none)->toMatchArray(['raw_count' => 0, 'raw_hits' => [], 'hits' => []])
        ->and($none['source'])->toBeIn(['charlotte', 'legacy-guide'])
        ->and($none['motifs'])->toBeGreaterThanOrEqual(2);
});

it('reads a stored document, whose lengths are objects, the same way', function (): void {
    $doc = motifDoc([
        'my-badge' => ['id' => 'my-badge', 'type' => 'shape', 'layout' => 'stack', 'parent' => 'hero', 'props' => ['decorative' => true], 'order' => 'a0', 'style' => ['base' => ['radius' => px(999)]]],
    ]);
    $stored = PageJson::decodeDocument(PageJson::encodeDocument($doc + ['seq' => 1, 'meta' => ['title' => 't', 'slug' => '/'], 'theme' => [], 'breakpoints' => ['base']]));

    expect(MotifReuse::measure($stored)['raw_count'])->toBe(1);
});

/*
 * Runs 547 to 550 (Opus): 4 of the 5 hits were on examples that session was
 * never shown, so the headline overcounted. The headline now counts only the
 * motifs of the examples the session's `run.started` telemetry says it was
 * given; the pool-wide count stays as `raw_count`, secondary.
 */
function motifRunStarted(string $session, int $seq, ?array $examples): void
{
    DB::table('charlotte_events')->insert([
        'session_id' => $session, 'seq' => $seq, 'event_id' => str_pad($session.$seq, 26, '0'), 'type' => 'run.started',
        'actor_kind' => 'system', 'actor_id' => 'charlotte',
        'data_json' => json_encode(['runId' => 'r'.$seq, 'mode' => 'build'] + ($examples === null ? [] : ['examples' => $examples])),
        'at' => '2026-11-13T00:00:00Z',
    ]);
}

/** Two nodes: the clean-b2b-product panel and the editorial-practice rule, both by id. */
function motifTwoHits(): array
{
    return motifDoc([
        'hero-panel' => ['id' => 'hero-panel', 'type' => 'frame', 'layout' => 'grid', 'parent' => 'hero', 'style' => ['base' => []]],
        'hero-rule' => ['id' => 'hero-rule', 'type' => 'shape', 'parent' => 'hero', 'style' => ['base' => []]],
    ]);
}

it('counts only motifs from the examples the session was shown, and keeps the raw count', function (): void {
    if (! class_exists(Examples::class)) {
        test()->markTestSkipped('The installed Charlotte has no rotating examples.');
    }
    motifRunStarted('01SESSIONSHOWNB2B000000000', 1, ['photo-led-studio', 'clean-b2b-product']);

    $reuse = MotifReuse::measure(motifTwoHits(), '01SESSIONSHOWNB2B000000000');

    expect($reuse['examples'])->toBe(['photo-led-studio', 'clean-b2b-product'])
        ->and($reuse['examples_from'])->toBe('run.started')
        ->and($reuse['count'])->toBe(1)
        ->and(array_column($reuse['hits'], 'motif'))->toBe(['hero-panel'])
        ->and($reuse['shown_motifs'])->toBe(2)
        ->and($reuse['raw_count'])->toBe(2)
        ->and(array_column($reuse['raw_hits'], 'shown', 'motif'))->toBe(['hero-panel' => true, 'hero-rule' => false]);
});

it('counts nothing when every hit is on an example the session never saw (run 547)', function (): void {
    if (! class_exists(Examples::class)) {
        test()->markTestSkipped('The installed Charlotte has no rotating examples.');
    }
    motifRunStarted('01SESSIONNEVERSAW000000000', 1, ['warm-local-shop', 'soft-card-stack']);

    $reuse = MotifReuse::measure(motifTwoHits(), '01SESSIONNEVERSAW000000000');

    expect($reuse['count'])->toBe(0)
        ->and($reuse['hits'])->toBe([])
        ->and($reuse['raw_count'])->toBe(2);
});

it('unions the examples across every run of the session, and ignores runs that carry none', function (): void {
    if (! class_exists(Examples::class)) {
        test()->markTestSkipped('The installed Charlotte has no rotating examples.');
    }
    motifRunStarted('01SESSIONTWORUNS0000000000', 1, ['clean-b2b-product', 'warm-local-shop']);
    motifRunStarted('01SESSIONTWORUNS0000000000', 2, null);
    motifRunStarted('01SESSIONTWORUNS0000000000', 3, ['editorial-practice', 'warm-local-shop']);
    motifRunStarted('01SOMEONEELSE0000000000000', 1, ['soft-card-stack', 'bold-geometric']);

    $reuse = MotifReuse::measure(motifTwoHits(), '01SESSIONTWORUNS0000000000');

    expect($reuse['examples'])->toBe(['clean-b2b-product', 'warm-local-shop', 'editorial-practice'])
        ->and($reuse['count'])->toBe(2);
});

it('says the headline is unmeasured, not zero, when nothing records what the session was shown', function (): void {
    $reuse = MotifReuse::measure(motifTwoHits(), null);

    expect($reuse['examples'])->toBeNull()
        ->and($reuse['examples_from'])->toBe($reuse['source'] === 'legacy-guide' ? 'legacy-guide' : null);
    if ($reuse['source'] === 'charlotte') {
        expect($reuse['count'])->toBeNull()
            ->and($reuse['hits'])->toBe([])
            ->and($reuse['raw_count'])->toBe(2)
            ->and(array_unique(array_column($reuse['raw_hits'], 'shown')))->toBe([null]);
    }
});

it('falls back to the session guide when no run.started carries the examples', function (): void {
    if (! class_exists(Examples::class)) {
        test()->markTestSkipped('The installed Charlotte has no rotating examples.');
    }
    $id = '01SESSIONGUIDEONLY00000000';
    $row = ['id' => $id, 'guide_json' => json_encode(['examples' => ['editorial-practice', 'bold-geometric']])];
    foreach (Schema::getColumns('charlotte_sessions') as $column) {
        if (! array_key_exists($column['name'], $row) && ! $column['nullable'] && $column['default'] === null && ! $column['auto_increment']) {
            $row[$column['name']] = str_contains((string) $column['type_name'], 'int') ? 0 : (str_ends_with($column['name'], '_json') ? '{}' : 'x');
        }
    }
    DB::table('charlotte_sessions')->insert($row);
    motifRunStarted($id, 1, null);

    $reuse = MotifReuse::measure(motifTwoHits(), $id);

    expect($reuse['examples_from'])->toBe('session.guide')
        ->and($reuse['examples'])->toBe(['editorial-practice', 'bold-geometric'])
        ->and(array_column($reuse['hits'], 'motif'))->toBe(['hero-rule']);
});

it('reports motif reuse on every website lane, with its source', function (): void {
    Queue::fake()->except([RunTurn::class]);
    Storage::fake('local');
    Http::preventStrayRequests();
    config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
    app()->instance(SiteModelGateway::class, new FakeSiteModels);
    app()->instance(SitePageCapture::class, new class implements SitePageCapture
    {
        public function capture(int $laneId): array
        {
            return SiteCaptureFixtures::pages();
        }
    });
    $row = (new LabTests)->findBySlug('saas-landing-site');
    $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);

    (new RunLaneJob($run['lanes'][0]['id']))->handle();

    $reuse = (new LabRuns)->find($run['id'])['lanes'][0]['report']['site']['motif_reuse'] ?? null;
    expect($reuse)->toBeArray()
        ->and($reuse)->toHaveKeys(['source', 'motifs', 'count', 'hits', 'examples', 'examples_from', 'raw_count', 'raw_hits'])
        ->and($reuse['raw_count'])->toBe(count($reuse['raw_hits']))
        ->and($reuse['count'] ?? 0)->toBe(count($reuse['hits']));
    // The fake builder opens no Charlotte session, so nothing says what it was
    // shown: unmeasured, not zero. The real builder's lane is proven in
    // SiteFinishedPageSurvivesClosingRefusalTest.
    if ($reuse['source'] === 'charlotte') {
        expect($reuse['examples_from'])->toBeNull()
            ->and($reuse['count'])->toBeNull();
    }
});
