<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\Fonts\FontProbe;
use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\RefinedReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SiteImproverGateway;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteReviewerProof;
use App\Lab\Sites\SiteRsi;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\FakeSiteImprover;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

final class SiteReviewedImagesTest extends TestCase
{
    use RefreshDatabase;

    public function test_image_briefs_are_new_approved_digests_and_original_specs_remain_unchanged(): void
    {
        $originals = require database_path('data/site_briefs.php');
        $briefs = SiteBriefImages::briefs();
        $this->assertCount(12, $briefs);
        $this->assertSame(['dev' => 9, 'heldout' => 3], array_count_values(array_column($briefs, 'set')));
        foreach ($briefs as $index => $brief) {
            $old = (new LabTests)->findBySlug($originals[$index]['slug']);
            $new = (new LabTests)->findBySlug($brief['slug']);
            $this->assertSame($originals[$index]['brief'], $old['brief']);
            $this->assertSame($originals[$index]['semantic'], $old['semantic']);
            $this->assertSame('approved', $old['status']);
            $this->assertNotSame($old['id'], $new['id']);
            $this->assertNotSame($old['digest'], $new['digest']);
            $this->assertSame('approved', $new['status']);
            $this->assertSame(SiteBriefImages::spec($brief)->digest(), $new['digest']);
            $this->assertSame($originals[$index]['slug'].'-images-v1', $brief['slug']);
            $this->assertSame($originals[$index]['set'], $brief['set']);
            $this->assertStringNotContainsString('/images/', $brief['brief'].' '.$brief['semantic']);
            $this->assertStringContainsString('synthetic illustration', $brief['brief']);
        }
        $app = collect($briefs)->firstWhere('source_slug', 'app-launch-site');
        $this->assertStringNotContainsString('uses both screenshots', $app['semantic']);
        $this->assertStringContainsString('not screenshots', $app['brief']);
        $this->assertStringContainsString('concept studies', collect($briefs)->firstWhere('source_slug', 'studio-portfolio-site')['brief']);
    }

    public function test_all48_reviewed_masters_and144_variants_import_with_their_approved_digest_and_provenance(): void
    {
        Storage::fake('local');
        $masters = 0;
        $variants = 0;
        foreach (SiteBriefImages::briefs() as $brief) {
            $manifest = SiteBriefImages::manifest($brief['slug']);
            $test = (new LabTests)->findBySlug($brief['slug']);
            $this->assertSame(['slug' => $brief['slug'], 'digest' => $test['digest']], $manifest['brief']);
            $this->assertCount(4, $manifest['assets']);
            foreach ($manifest['assets'] as $asset) {
                $masters++;
                $variants += count($asset['variants']);
                $this->assertSame('image_gen.imagegen', $asset['provenance']['tool']);
                $this->assertNull($asset['provenance']['model']);
                $this->assertSame('not exposed by the tool', $asset['provenance']['modelExplanation']);
                $this->assertNull($asset['provenance']['cost']);
                $this->assertSame('not exposed', $asset['provenance']['costExplanation']);
                $this->assertSame('claude:fancy1543', $asset['provenance']['reviewApproval']);
                $this->assertSame([480, 960, 1440], array_column($asset['variants'], 'width'));
            }
            $first = (new SiteAssets)->import($manifest, SiteBriefImages::directory($brief['slug']));
            $this->assertSame($first, (new SiteAssets)->import($manifest, SiteBriefImages::directory($brief['slug'])));
            $this->assertCount(4, (new SiteAssets)->byHash($first['manifestHash'])->catalogue()['assets']);
        }
        $this->assertSame(48, $masters);
        $this->assertSame(144, $variants);
        $this->assertSame(12, DB::table('site_asset_sets')->count());
    }

    public function test_image_controls_share_all_four_handles_and_missing_alt_changes_only_one_property(): void
    {
        $premium = ReferencePages::premium(images: true);
        $plain = ReferencePages::plain(images: true);
        $expected = ['hero', 'invoice', 'receipt', 'tax'];
        foreach ([$premium, $plain] as $doc) {
            $images = array_values(array_filter($doc['nodes'], fn ($node) => $node['type'] === 'image'));
            $this->assertSame($expected, array_column(array_column($images, 'props'), 'asset'));
            $this->assertSame([], PageChecks::failures(PageChecks::check($doc)));
        }
        foreach ($plain['nodes'] as $node) {
            $this->assertSame(['base' => []], $node['style']);
        }
        $specimens = ReferencePages::specimens(images: true);
        $this->assertArrayHasKey('missing-alt', $specimens);
        $specimen = $specimens['missing-alt'];
        $this->assertSame('image_alt', $specimen['check']);
        $this->assertSame(['image_alt'], array_column(PageChecks::failures(PageChecks::check($specimen['doc'])), 'code'));
        $expectedDoc = $premium;
        $expectedDoc['nodes']['hero-visual']['props']['alt'] = '';
        $this->assertSame($expectedDoc, $specimen['doc']);
        foreach ($specimens as $name => $entry) {
            $images = array_values(array_filter($entry['doc']['nodes'], fn ($node) => $node['type'] === 'image'));
            $this->assertSame($expected, array_column(array_column($images, 'props'), 'asset'), $name);
        }
        $this->assertSame('frame', ReferencePages::premium()['nodes']['hero-visual']['type'], 'Legacy controls remain reproducible');
    }

    public function test_default_proof_uses_image_brief_and_includes_missing_alt_without_running_models(): void
    {
        Queue::fake();
        Storage::fake('local');
        (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
        $run = (new SiteReviewerProof)->queue();
        $test = (new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF);
        $this->assertSame($test['id'], $run['test_id']);
        $this->assertCount(10, $run['lanes']);
        $this->assertContains('missing-alt-v3', array_column($run['lanes'], 'reference'));
        $this->assertSame('pending', (new SiteReviewerProof)->inspect($run['id'])['state']);
        $this->assertSame(0, DB::table('spend_ledger')->count());
        $this->assertSame('sites', (new LabRuns)->find($run['id'])['lab']);
    }

    public function test_image_proof_refuses_to_queue_before_the_reviewed_set_is_imported(): void
    {
        Queue::fake();
        $before = DB::table('lab_runs')->count();
        try {
            (new SiteReviewerProof)->queue();
            $this->fail('Queued image calibration without its reviewed image pool.');
        } catch (InvalidArgumentException $error) {
            $this->assertStringContainsString('Import the reviewed image set', $error->getMessage());
        }
        $this->assertSame($before, DB::table('lab_runs')->count());
        Queue::assertNothingPushed();
    }

    public function test_exports_actual_inert_image_controls_and_signed_file_responses_for_browser_verification(): void
    {
        $this->exportControls();
    }

    public function test_exports_refined_inert_controls_without_changing_the_original_capture_corpus(): void
    {
        $this->exportControls(version: 2);
    }

    public function test_exports_v3_inert_controls_with_all_four_images_and_preserves_earlier_corpora(): void
    {
        $this->exportControls(version: 3);
    }

    private function exportControls(int $version = 1): void
    {
        Queue::fake();
        Storage::fake('local');
        if ($version === 3) {
            SiteFontFixtures::approved();
        }
        $manifest = SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF);
        (new SiteAssets)->import($manifest, SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
        $test = (new LabTests)->findBySlug(ReferencePages::IMAGE_BRIEF);
        $factory = match ($version) {
            3 => ImageReferencePagesV3::class,
            2 => RefinedReferencePages::class,
            default => ReferencePages::class,
        };
        $docs = $version === 1
            ? ['premium' => ReferencePages::premium(true), 'plain' => ReferencePages::plain(true)]
            : ['premium' => $factory::premium(), 'plain' => $factory::plain()];
        $specimens = $version === 1 ? ReferencePages::specimens(true) : $factory::specimens();
        foreach ($specimens as $name => $entry) {
            $docs[$name] = $entry['doc'];
        }
        $root = storage_path('framework/testing/'.match ($version) {
            3 => 'site-v3-images', 2 => 'site-refined-images', default => 'site-reviewed-images',
        });
        File::ensureDirectoryExists($root.'/files');
        $out = [];
        $fontFiles = [];
        // The page and its exported metadata sign the same links separately. Both
        // use the current minute, so a minute change between them must not happen.
        $this->freezeTime();
        foreach ($docs as $name => $doc) {
            $lane = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $version > 1 ? $name.'-v'.$version : $name]])['lanes'][0]['id'];
            $store = new SiteSessions;
            $read = $store->initialize($lane, $doc);
            $store->finish($lane, $read['revision']);
            $set = (new SiteAssets)->forLane($lane);
            $render = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $lane], absolute: false);
            $response = $this->get($render)->assertOk();
            $fonts = app(SiteFontBindings::class)->resolve($lane, $read['revision'], $doc);
            foreach ($fonts['assets'] as $asset) {
                foreach ($asset['faces'] as $face) {
                    $bytes = (new SiteFontStore)->object('woff2', $face['sha256']);
                    File::ensureDirectoryExists($root.'/fonts');
                    File::put($root.'/fonts/'.$face['sha256'].'.woff2', $bytes);
                    $fontFiles[$face['src']] = ['file' => $face['sha256'].'.woff2', 'sha256' => $face['sha256'], 'bytes' => strlen($bytes)];
                }
            }
            $out[$name] = ['html' => $response->getContent(), 'csp' => $response->headers->get('Content-Security-Policy'),
                'doc' => json_decode(PageJson::encodeDocument(SiteCaptureImages::document($doc)), flags: JSON_THROW_ON_ERROR),
                'images' => $set->images(), 'manifestHash' => $set->hash,
                'fonts' => $fonts,
                'selections' => array_map(fn (int $width): array => SiteCaptureImages::evidence($doc, $set, $width), [375, 768, 1280])];
            foreach ($out[$name]['images'] as $metadata) {
                parse_str((string) parse_url($metadata['src'], PHP_URL_QUERY), $signed);
                $this->assertStringContainsString('expires='.$signed['expires'].'&amp;', $out[$name]['html']);
            }
            $this->assertCount($version === 2 ? 1 : 4, $out[$name]['selections'][0]['images']);
            $this->assertStringContainsString("script-src 'none'", $out[$name]['csp']);
            $this->assertStringNotContainsString('<script', $out[$name]['html']);
        }
        $files = SiteAssets::files($manifest);
        foreach ($files as $record) {
            File::copy(SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF).'/'.$record['file'], $root.'/files/'.$record['file']);
        }
        foreach ($set->images() as $metadata) {
            foreach ([$metadata, ...$metadata['variants']] as $source) {
                $this->get($source['src'])->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            }
        }
        $fontProbes = [];
        foreach (array_unique(array_merge(...array_values(array_map(static fn ($page) => array_values($page['fonts']['bindings']), $out)))) as $sha) {
            $probe = app(FontProbe::class);
            for ($batch = 0; $batch < $probe->batchCount($sha); $batch++) {
                $path = URL::temporarySignedRoute('sites.font-probe', now()->addMinutes(15), ['manifest' => $sha, 'batch' => $batch], absolute: false);
                $response = $this->get($path)->assertOk();
                preg_match_all('~url\("(/site-font-probe-assets/[^" ]+\.woff2)"\)~', $response->getContent(), $sources);
                $probeFiles = [];
                foreach ($sources[1] as $src) {
                    $objectSha = explode('/', $src)[3];
                    $public = '/site-fonts/'.$objectSha.'.woff2';
                    $this->assertArrayHasKey($public, $fontFiles);
                    $this->get($src)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
                    $probeFiles[$src] = $public;
                }
                $this->assertNotEmpty($probeFiles);
                $fontProbes[] = ['manifestSha256' => $sha, 'html' => $response->getContent(), 'csp' => $response->headers->get('Content-Security-Policy'),
                    'required' => $probe->page($sha, $batch)['required'], 'files' => $probeFiles];
            }
        }
        File::put($root.'/fixtures.json', json_encode(['files' => $files, 'cases' => $out, 'fontFiles' => $fontFiles, 'fontProbes' => $fontProbes,
            'referenceVersion' => $version, 'imageCount' => $version === 2 ? 1 : 4], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->assertSame(0, DB::table('spend_ledger')->count());
    }

    public function test_new_image_proof_carries_verified_assets_and_rsi_requires_and_pins_all_twelve_pools(): void
    {
        Queue::fake();
        Storage::fake('local');
        SiteFontFixtures::approved();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        foreach (SiteBriefImages::briefs() as $brief) {
            (new SiteAssets)->import(SiteBriefImages::manifest($brief['slug']), SiteBriefImages::directory($brief['slug']));
        }
        $this->app->instance(SiteModelGateway::class, new CalibratedSiteModelFixture);
        $this->app->instance(SiteImproverGateway::class, new FakeSiteImprover);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(str_starts_with(DB::table('lab_lanes')->where('id', $laneId)->value('reference'), 'mobile-overflow'), $laneId);
            }
        });
        $proof = (new SiteReviewerProof)->queue();
        foreach ($proof['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $result = (new SiteReviewerProof)->inspect($proof['id']);
        $this->assertSame('passed', $result['state'], json_encode($result));
        $this->assertTrue($result['checks']['missing-alt']['ok']);
        $missing = SiteBriefImages::briefs()[1];
        DB::table('site_asset_sets')->where('brief_digest', SiteBriefImages::spec($missing)->digest())->delete();
        $before = DB::table('lab_runs')->count();
        try {
            $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
            $this->fail('Image RSI queued without the complete reviewed pool.');
        } catch (SiteRefused $error) {
            $this->assertSame('rsi_dataset_missing', $error->reason);
        }
        $this->assertSame($before, DB::table('lab_runs')->count());
        (new SiteAssets)->import(SiteBriefImages::manifest($missing['slug']), SiteBriefImages::directory($missing['slug']));
        $session = $this->app->make(SiteRsi::class)->start($proof['id'], 'claude-sonnet-5-5');
        $dataset = json_decode(DB::table('site_rsi_sessions')->where('id', $session['id'])->value('dataset_json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(12, $dataset);
        foreach ($dataset as $entry) {
            $this->assertStringEndsWith('-images-v1', $entry['slug']);
            $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $entry['asset_manifest']);
            $this->assertSame($entry['asset_manifest'], DB::table('site_asset_sets')->where('brief_digest', $entry['digest'])->value('sha256'));
        }
    }
}
