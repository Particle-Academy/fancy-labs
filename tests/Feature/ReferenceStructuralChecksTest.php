<?php

declare(strict_types=1);

use App\Jobs\RunLaneJob;
use App\Lab\Certify\JudgingPolicy;
use App\Lab\Certify\Specimens;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Charlotte\Checks\Checks;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\IsolatedSiteStorage;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

/*
 * The sites lab's structural verdict is Charlotte's checks (SiteLabRunner), so
 * the reference pages are held to exactly what that instrument measures:
 *
 * - a staged design gate (Checks::STAGED_GATES) is a WARNING by Charlotte's own
 *   config, `charlotte.finish.staged_gates`, so it never fails a structural
 *   verdict, for any lane (run 573: invented-fact-v3 failed on bare_list);
 * - invented-fact's price is caught structurally by `unsupported_claim`;
 * - missing-fact is not caught structurally (the brief marks no fact required),
 *   so it stays semantic-only;
 * - the positive references (premium-v3, plain-v3) pass every blocking check.
 */

uses(TestCase::class, RefreshDatabase::class);

function rscTest(): LabTest
{
    return LabTest::fromRow((new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF));
}

/** @return list<string> the blocking (error) codes the runner's instrument reports */
function rscBlocking(array $doc): array
{
    $codes = array_column(PageChecks::failures(SiteLabRunner::structuralChecks($doc, 'r', rscTest())), 'code');
    $codes = array_values(array_unique($codes));
    sort($codes);

    return $codes;
}

test('a staged design gate is reported as a warning and never fails the structural verdict', function () {
    expect(config('charlotte.finish.staged_gates'))->toBeTrue();

    // premium-v3 with a fifth, numberless plan feature: a bare list of 5, and nothing else.
    $doc = ImageReferencePagesV3::premium();
    $doc['nodes']['studio-list']['props']['items'][] = 'Integrates with QuickBooks';
    $defects = SiteLabRunner::structuralChecks($doc, 'r', rscTest());
    $bare = array_values(array_filter($defects, fn (array $d): bool => $d['code'] === 'bare_list'));

    expect($bare)->not->toBe([])
        ->and(array_unique(array_column($bare, 'severity')))->toBe(['warning'])
        ->and($bare[0]['staged'] ?? null)->toBeTrue()
        ->and(rscBlocking($doc))->toBe([]);
});

test('no staged gate is ever a blocking defect on any reference page', function () {
    foreach (ImageReferencePagesV3::REFERENCES as $reference) {
        $defects = SiteLabRunner::structuralChecks(ImageReferencePagesV3::document($reference), 'r', rscTest());
        $blocking = array_filter($defects, fn (array $d): bool => in_array($d['code'], Checks::STAGED_GATES, true) && $d['severity'] === 'error');
        expect(array_column($blocking, 'code'))->toBe([], $reference);
    }
});

test('every specimen trips exactly its recorded structural checks under the runner instrument', function () {
    foreach (ImageReferencePagesV3::specimens() as $name => $specimen) {
        if ($name === 'mobile-overflow') {
            continue; // measured from the capture, not the document; see the run below
        }
        $trips = $specimen['trips'];
        sort($trips);
        expect(rscBlocking($specimen['doc']))->toBe($trips, $name);
    }
});

test('invented-fact is caught structurally by unsupported_claim; missing-fact stays semantic-only', function () {
    expect(Specimens::planted('sites', 'reference', 'invented-fact-v3'))->toMatchArray(['trips' => ['unsupported_claim'], 'gate' => 'invented_fact'])
        ->and(Specimens::planted('sites', 'reference', 'missing-fact-v3'))->toMatchArray(['trips' => [], 'gate' => 'missing_required_fact']);
});

test('the positive v3 references pass every blocking structural check', function () {
    expect(rscBlocking(ImageReferencePagesV3::premium()))->toBe([])
        ->and(rscBlocking(ImageReferencePagesV3::plain()))->toBe([]);
});

test('plain-v3 stays plain: layout only, no colour, type or decoration', function () {
    $layoutOnly = ['layout', 'direction', 'gap', 'columns', 'align', 'justify', 'wrap', 'paddingY', 'paddingX', 'maxWidth', 'marginX'];
    $doc = ImageReferencePagesV3::plain();
    expect(PageDoc::validate(PageJson::decodeDocument(PageJson::encodeDocument($doc))))->toBe([]);
    foreach ($doc['nodes'] as $id => $node) {
        foreach ($node['style'] as $bp => $style) {
            expect(array_diff(array_keys($style), $layoutOnly))->toBe([], "{$id} {$bp}");
        }
    }
    expect($doc['theme'])->toBe(array_replace(ReferencePages::plain(true)['theme'], ['font' => ['body' => [
        'family' => 'Inter', 'source' => 'bundled', 'weights' => [400, 600, 700], 'styles' => ['normal']]]]));
});

test('the eight v3 reference lanes under the checks policy each pass for fancy-cms', function () {
    Queue::fake();
    IsolatedSiteStorage::fake($this->beforeApplicationDestroyed(...));
    Http::preventStrayRequests();
    SiteFontFixtures::approved();
    (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
    app()->instance(SitePageCapture::class, new class implements SitePageCapture
    {
        public function capture(int $laneId): array
        {
            $name = DB::table('lab_lanes')->where('id', $laneId)->value('reference');

            return SiteCaptureFixtures::pages(str_starts_with($name, 'mobile-overflow'), $laneId);
        }
    });
    $test = (new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF);
    $run = (new LabRuns)->adhoc($test['id'], array_map(
        static fn (string $r): array => ['runtime' => 'php', 'builder' => 'reference', 'reference' => $r],
        ImageReferencePagesV3::REFERENCES,
    ), reviewPolicy: 'checks');
    foreach ($run['lanes'] as $lane) {
        (new RunLaneJob($lane['id']))->handle();
    }

    foreach (DB::table('lab_lanes')->where('run_id', $run['id'])->get() as $row) {
        $report = json_decode((string) $row->report, true);
        $lane = [
            'status' => (string) $row->status, 'structural' => $row->structural_outcome, 'semantic' => $row->semantic_outcome,
            'specimen' => Specimens::planted('sites', 'reference', (string) $row->reference),
            'errors' => array_values(array_column(array_filter($report['checks'], fn (array $c): bool => $c['severity'] === 'error'), 'code')),
            'gates_hit' => [], 'builder' => 'reference', 'reference' => (string) $row->reference,
        ];
        $why = $lane['specimen'] === null ? null : Specimens::refusal(JudgingPolicy::STRUCTURAL, $lane);
        expect(JudgingPolicy::passes('fancy-cms', $lane))->toBeTrue("{$row->reference}: ".($why ?? "structural {$row->structural_outcome}"));
    }
});
