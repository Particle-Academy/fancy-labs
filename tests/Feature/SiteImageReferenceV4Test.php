<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\ImageReferencePagesV4;
use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\ReferenceTarget;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use FancyCms\Document\PageDoc;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Prism\Prism\Facades\Prism;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

/** Private fixture checks, never a paid model review or a live definition edit. */
final class SiteImageReferenceV4Test extends TestCase
{
    use RefreshDatabase;

    public function test_v4_is_a_selectable_reference_without_replacing_the_v3_target(): void
    {
        $this->assertTrue(class_exists(ImageReferencePagesV4::class), 'The optional v4 factory is missing.');
        $before = ImageReferencePagesV3::premium();
        $lanes = DB::table('lab_test_lanes')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        $fingerprint = ReferenceTarget::judgeFingerprint();
        $this->assertSame(['premium-v4'], ImageReferencePagesV4::REFERENCES);
        $this->assertArrayHasKey('premium-v4', LaneCatalog::REFERENCES['sites']);
        $this->assertNotSame($before['id'], ImageReferencePagesV4::document('premium-v4')['id']);
        $this->assertSame($before, ImageReferencePagesV3::premium());
        $this->assertSame('premium-v3', ReferenceTarget::REFERENCE);
        $this->assertSame($fingerprint, ReferenceTarget::judgeFingerprint());
        $this->assertSame($lanes, DB::table('lab_test_lanes')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all());
    }

    public function test_v4_round_trips_as_a_valid_document_with_no_blocking_structural_findings(): void
    {
        $doc = ImageReferencePagesV4::document('premium-v4');
        $decoded = PageJson::decodeDocument(PageJson::encodeDocument($doc));
        $this->assertSame([], PageDoc::validate($decoded));
        $this->assertSame([], PageChecks::failures(PageChecks::check($doc)));
        $test = LabTest::fromRow((new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF));
        $this->assertSame([], PageChecks::failures(SiteLabRunner::structuralChecks($doc, 'v4-fixture', $test)));
    }

    public function test_v4_uses_only_the_four_supplied_handles_and_their_exact_alternative_text(): void
    {
        $doc = ImageReferencePagesV4::premium();
        $images = array_values(array_filter($doc['nodes'], static fn (array $n): bool => $n['type'] === 'image'));
        $this->assertSame(['hero', 'invoice', 'receipt', 'tax'], array_column(array_column($images, 'props'), 'asset'));
        $assets = array_column(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF)['assets'], null, 'handle');
        foreach ($images as $image) {
            $this->assertSame($assets[$image['props']['asset']]['alt'], $image['props']['alt']);
            $this->assertArrayNotHasKey('src', $image['props']);
        }
    }

    public function test_every_visible_number_and_price_is_from_the_approved_brief(): void
    {
        $doc = ImageReferencePagesV4::premium();
        $contents = [];
        foreach ($doc['nodes'] as $node) {
            foreach (['content', 'label', 'alt'] as $field) {
                if (is_string($node['props'][$field] ?? null)) {
                    $contents[] = $node['props'][$field];
                }
            }
            foreach ($node['props']['items'] ?? [] as $item) {
                if (is_string($item)) {
                    $contents[] = $item;
                }
            }
        }
        preg_match_all('/\$?\d[\d,]*(?:\.\d+)?/', implode("\n", $contents), $numbers);
        $actual = array_values(array_unique($numbers[0]));
        sort($actual);
        $expected = ['$24', '$9', '1', '12,000', '30', '5'];
        sort($expected);
        $this->assertSame($expected, $actual, 'An unapproved price or numerical claim was introduced.');
        $this->assertSame('$9', $doc['nodes']['solo-price']['props']['content']);
        $this->assertSame('$24', $doc['nodes']['studio-price']['props']['content']);
        $this->assertSame('“I stopped dreading April.”', $doc['nodes']['quote']['props']['content']);
        $this->assertSame('Maya Okafor, illustrator', $doc['nodes']['quote-byline']['props']['content']);
    }

    public function test_an_unknown_reference_is_refused(): void
    {
        try {
            ImageReferencePagesV4::document('plain-v4');
            $this->fail('Only the supplied premium-v4 exists.');
        } catch (SiteRefused $error) {
            $this->assertSame('reference_missing', $error->reason);
        }
    }

    public function test_the_runner_freezes_the_selected_v4_in_a_private_checks_only_run(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $models = Prism::fake();
        SiteFontFixtures::approved();
        (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(false, $laneId);
            }
        });
        $test = (new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF);
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium-v4']], reviewPolicy: 'checks');
        $lane = $run['lanes'][0]['id'];
        (new RunLaneJob($lane))->handle();
        $row = DB::table('lab_lanes')->find($lane);
        $this->assertSame('pass', $row->structural_outcome, (string) $row->error.' '.(string) $row->report);
        $page = DB::table('site_pages')->where('lane_id', $lane)->first();
        $this->assertSame(PageJson::encodeDocument(ImageReferencePagesV4::premium()), $page->finished_document_json);
        $this->assertSame(0.0, (float) DB::table('spend_ledger')->sum('cost_usd'));
        $models->assertCallCount(0);
    }

    public function test_the_image_reference_is_refused_for_a_brief_without_the_supplied_images(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        $models = Prism::fake();
        $test = (new LabTests)->findBySlug(ReferencePages::BRIEF);
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium-v4']], reviewPolicy: 'checks');
        $lane = $run['lanes'][0]['id'];
        (new RunLaneJob($lane))->handle();
        $row = DB::table('lab_lanes')->find($lane);
        $this->assertStringContainsString('reference_brief_mismatch', (string) $row->report);
        $this->assertNotSame('pass', $row->structural_outcome);
        $this->assertFalse(DB::table('site_pages')->where('lane_id', $lane)->exists());
        $models->assertCallCount(0);
    }
}
