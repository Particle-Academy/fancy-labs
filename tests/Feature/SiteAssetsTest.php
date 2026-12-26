<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SiteLiveState;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteTools;
use App\Lab\Tests\LabTests;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Browser\Exceptions\BrowserRefused;
use Tests\Support\SiteAssetFixtures;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteAssetsTest extends TestCase
{
    use RefreshDatabase;

    private function lane(bool $import = true): array
    {
        Queue::fake();
        Storage::fake('local');
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $directory = Storage::disk('local')->path('fixture-source');
        $manifest = SiteAssetFixtures::manifest($test, $directory);
        if ($import) {
            (new SiteAssets)->import($manifest, $directory);
        }
        $id = $this->newLane($test);
        $store = new SiteSessions;
        $read = $store->initialize($id, ReferencePages::premium());

        return [$id, $store, $read, $manifest, $directory, $test];
    }

    private function newLane(array $test): int
    {
        return (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']])['lanes'][0]['id'];
    }

    public function test_assets_tool_exposes_only_this_briefs_measured_catalogue_without_urls_paths_or_provenance(): void
    {
        [$id, $store, $read, $manifest] = $this->lane();
        $tools = new SiteTools($store, $id);
        $this->assertContains('cms_assets', array_map(fn ($tool) => $tool->name(), $tools->forLane()));
        $answer = json_decode($tools->call('cms_assets'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($read['revision'], $answer['revision']);
        $this->assertSame($manifest['brief']['digest'], $answer['catalogue']['briefDigest']);
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $answer['catalogue']['manifestHash']);
        $this->assertSame([['handle' => 'receipt-hero', 'role' => 'hero', 'alt' => 'A blue technical test rectangle',
            'width' => 1536, 'height' => 1024, 'synthetic' => true,
            'props' => ['asset' => 'receipt-hero', 'alt' => 'A blue technical test rectangle', 'loading' => 'lazy', 'fit' => 'cover']]], $answer['catalogue']['assets']);
        foreach (['src', 'file', 'prompt', 'provenance', 'signature', 'fixture-source'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($answer));
        }
        $this->assertSame($read['revision'], $store->get($id)['revision']);
        $refused = json_decode($tools->call('cms_assets', ['laneId' => $id]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('invalid_request', $refused['error']['code']);
    }

    public function test_existing_pages_pin_empty_assets_and_new_pages_can_use_a_later_import(): void
    {
        [$old, $store, , $manifest, $directory, $test] = $this->lane(false);
        $this->assertSame([], (new SiteAssets)->forLane($old)->catalogue()['assets']);
        (new SiteAssets)->import($manifest, $directory);
        $this->assertSame([], (new SiteAssets)->forLane($old)->catalogue()['assets']);
        $new = $this->newLane($test);
        $store->initialize($new);
        $this->assertCount(1, (new SiteAssets)->forLane($new)->catalogue()['assets']);
        $same = (new SiteAssets)->import($manifest, $directory);
        $this->assertSame((new SiteAssets)->forLane($new)->catalogue()['manifestHash'], $same['manifestHash']);
        $manifest['assets'][0]['alt'] = 'Changed after approval';
        $this->expectException(SiteRefused::class);
        (new SiteAssets)->import($manifest, $directory);
    }

    public static function badRecords(): array
    {
        return [['digest'], ['dimensions'], ['mime'], ['bytes'], ['file'], ['decoder'], ['variant'], ['duplicate'], ['sizes'], ['synthetic'], ['version'], ['too-many']];
    }

    #[DataProvider('badRecords')]
    public function test_import_refuses_false_metadata_and_unsafe_files_before_registering_a_set(string $defect): void
    {
        [, , , $manifest, $directory] = $this->lane(false);
        $master = &$manifest['assets'][0]['master'];
        match ($defect) {
            'digest' => $manifest['brief']['digest'] = str_repeat('f', 64),
            'dimensions' => $master['width'] = 2000,
            'mime' => $master['mime'] = 'image/svg+xml',
            'bytes' => $master['bytes']++,
            'file' => $master['file'] = '../'.$master['file'],
            'variant' => $manifest['assets'][0]['variants'][0]['width'] = 9999,
            'duplicate' => $manifest['assets'][] = $manifest['assets'][0],
            'sizes' => $manifest['assets'][0]['sizes'] = '',
            'synthetic' => $manifest['assets'][0]['synthetic'] = false,
            'version' => $manifest['version'] = 2,
            'too-many' => $manifest['assets'] = array_fill(0, 5, $manifest['assets'][0]),
            'decoder' => $this->corrupt($master, $directory),
        };
        try {
            (new SiteAssets)->import($manifest, $directory);
            $this->fail('An invalid asset manifest was accepted: '.$defect);
        } catch (SiteRefused) {
            $this->assertSame(0, DB::table('site_asset_sets')->count());
        }
    }

    private function corrupt(array &$record, string $directory): void
    {
        // Valid PNG signature/IHDR dimensions but invalid compressed image data.
        $bytes = substr(File::get($directory.'/'.$record['file']), 0, 45).'broken';
        $record['sha256'] = hash('sha256', $bytes);
        $record['bytes'] = strlen($bytes);
        $record['file'] = $record['sha256'].'.png';
        File::put($directory.'/'.$record['file'], $bytes);
    }

    public static function unsafeProps(): array
    {
        return array_map(static fn (array $patch): array => [$patch], [['asset' => 'other-brief-hero'], ['asset' => ['kind' => 'literal', 'value' => 'receipt-hero']],
            ['asset' => null], ['asset' => ''], ['src' => 'https://outside.invalid/pixel.png'],
            ['src' => '/site-assets/'.str_repeat('a', 64).'.png'], ['srcSet' => '/unlisted.png 1w'],
            ['sizes' => '1px'], ['width' => 1], ['height' => 1]]);
    }

    #[DataProvider('unsafeProps')]
    public function test_human_and_agent_edits_are_atomic_and_cannot_author_sources_or_asset_metadata(array $patch): void
    {
        [$id, $store, $read] = $this->lane();
        foreach (['human', 'agent'] as $actor) {
            $before = (array) DB::table('site_pages')->where('lane_id', $id)->first();
            $events = DB::table('site_page_events')->where('lane_id', $id)->count();
            $node = SiteAssetFixtures::node();
            $node['props'] = array_replace($node['props'], $patch);
            try {
                $store->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Must roll back']], ['t' => 'insert_node', 'node' => $node]], $actor, $read['revision']);
                $this->fail('Unsafe image props accepted.');
            } catch (SiteRefused $error) {
                $this->assertSame('image_source_refused', $error->reason);
                $this->assertSame($read['revision'], $error->revision);
            }
            $this->assertSame($before, (array) DB::table('site_pages')->where('lane_id', $id)->first());
            $this->assertSame($events, DB::table('site_page_events')->where('lane_id', $id)->count());
        }
    }

    public function test_registered_assets_render_in_both_host_surfaces_and_serve_only_signed_exact_bytes(): void
    {
        $this->freezeTime();
        [$id, $store, $read, $manifest] = $this->lane();
        $read = $store->apply($id, [['t' => 'insert_node', 'node' => SiteAssetFixtures::node()]], 'agent', $read['revision']);
        $store->finish($id, $read['revision']);
        $images = (new SiteAssets)->forLane($id)->images();
        $url = $images['receipt-hero']['src'];
        $bytes = File::get(Storage::disk('local')->path('site-assets/'.$manifest['assets'][0]['master']['file']));
        $served = $this->get($url)->assertOk();
        $this->assertSame($bytes, $served->getContent());
        $this->assertSame('image/png', $served->headers->get('Content-Type'));
        $this->assertSame('nosniff', $served->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('immutable', $served->headers->get('Cache-Control'));
        $this->assertFalse($served->headers->has('Set-Cookie'));
        $this->get(strtok($url, '?'))->assertForbidden();
        $expired = URL::temporarySignedRoute('sites.asset', now()->subSecond(), ['set' => (new SiteAssets)->forLane($id)->catalogue()['manifestHash'], 'file' => $manifest['assets'][0]['master']['file']], absolute: false);
        $this->get($expired)->assertForbidden();
        $live = (new SiteLiveState)->read($id);
        $this->assertSame($url, $live['page']['images']->{'receipt-hero'}['src']);
        $render = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $id], absolute: false);
        $response = $this->get($render)->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('width="1536" height="1024"', $html);
        $this->assertStringContainsString('srcset=', strtolower($html));
        $this->assertStringContainsString('<html lang="en" data-prism-capture-ready', $html);
        $this->assertStringContainsString('loading="eager"', $html);
        $this->assertStringNotContainsString('loading="lazy"', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertSame('lazy', $store->reviewSnapshot($id)['doc']['nodes']['test-image']['props']['loading']);
        $this->assertStringContainsString("img-src 'self'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringContainsString("script-src 'none'", $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString("'unsafe-inline'", $response->headers->get('Content-Security-Policy'));
        $directory = storage_path('framework/testing/site-assets');
        File::ensureDirectoryExists($directory);
        $files = [];
        foreach ([$manifest['assets'][0]['master'], ...$manifest['assets'][0]['variants']] as $file) {
            $files[$file['file']] = base64_encode(File::get(Storage::disk('local')->path('site-assets/'.$file['file'])));
        }
        File::put($directory.'/premium-fixture.json', json_encode(['html' => $html, 'csp' => $response->headers->get('Content-Security-Policy'), 'files' => $files,
            'doc' => json_decode(PageJson::encodeDocument(SiteCaptureImages::document($read['doc']))), 'images' => $images,
            'selections' => array_map(fn (int $width): array => SiteCaptureImages::evidence($read['doc'], (new SiteAssets)->forLane($id), $width), [375, 768, 1280]),
            'manifestHash' => (new SiteAssets)->forLane($id)->catalogue()['manifestHash']], JSON_THROW_ON_ERROR));
        // Focus the clean-console image gate on the image surface. Keep the
        // premium capture separately: its preexisting icon inline styles violate
        // nonce-only CSP and must not be hidden by relaxing this policy/check.
        $imageLane = $this->newLane((new LabTests)->findBySlug('saas-landing-site'));
        $imageDoc = $read['doc'];
        $imageDoc['nodes'] = ['test-image' => SiteAssetFixtures::node()];
        $imageDoc['nodes']['test-image']['style']['base']['marginTop'] = ['value' => 5000, 'unit' => 'px'];
        $imageRead = $store->initialize($imageLane, $imageDoc);
        $store->finish($imageLane, $imageRead['revision']);
        $imageRender = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $imageLane], absolute: false);
        $imageResponse = $this->get($imageRender)->assertOk();
        File::put($directory.'/fixture.json', json_encode(['html' => $imageResponse->getContent(), 'csp' => $imageResponse->headers->get('Content-Security-Policy'), 'files' => $files,
            'doc' => json_decode(PageJson::encodeDocument(SiteCaptureImages::document($imageRead['doc']))), 'images' => $images,
            'selections' => array_map(fn (int $width): array => SiteCaptureImages::evidence($imageRead['doc'], (new SiteAssets)->forLane($id), $width), [375, 768, 1280]),
            'manifestHash' => (new SiteAssets)->forLane($id)->catalogue()['manifestHash']], JSON_THROW_ON_ERROR));
        Storage::disk('local')->put('site-assets/'.$manifest['assets'][0]['master']['file'], $bytes.'tampered');
        $this->get($url)->assertStatus(422);
        Http::fake();
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('Tampered bytes triggered SDK capture.');
        } catch (SiteRefused) {
            Http::assertNothingSent();
        }
    }

    public function test_operator_import_command_is_bounded_and_does_not_expose_manifest_contents(): void
    {
        [, , , $manifest, $directory] = $this->lane(false);
        File::put($directory.'/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $this->artisan('sites:assets-import', ['manifest' => $directory.'/manifest.json'])->assertSuccessful();
        $this->assertSame(1, DB::table('site_asset_sets')->count());
        $this->artisan('sites:assets-import', ['manifest' => $directory.'/manifest.json'])->assertSuccessful();
        File::put($directory.'/manifest.json', '[]');
        $this->artisan('sites:assets-import', ['manifest' => $directory.'/manifest.json'])->expectsOutputToContain('asset_manifest_refused')->assertFailed();
        File::put($directory.'/manifest.json', str_repeat('x', 131073));
        $this->artisan('sites:assets-import', ['manifest' => $directory.'/manifest.json'])->assertFailed();
    }

    public function test_media_sizes_capture_fixture_is_an_inert_eager_projection_of_the_same_asset_pool(): void
    {
        [, $store, $read, $manifest, $directory, $test] = $this->lane(false);
        $manifest['assets'][0]['sizes'] = '(max-width: 767px) 100vw, 50vw';
        (new SiteAssets)->import($manifest, $directory);
        $id = $this->newLane($test);
        $doc = $read['doc'];
        $node = SiteAssetFixtures::node();
        $node['style']['base']['marginTop'] = ['value' => 5000, 'unit' => 'px'];
        $node['style']['md']['width'] = ['value' => 50, 'unit' => '%'];
        $doc['nodes'] = ['test-image' => $node];
        $read = $store->initialize($id, $doc);
        $store->finish($id, $read['revision']);
        $render = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $id], absolute: false);
        $response = $this->get($render)->assertOk();
        $this->assertStringNotContainsString('<script', $response->getContent());
        $this->assertStringContainsString('loading="eager"', $response->getContent());
        $set = (new SiteAssets)->forLane($id);
        $files = [];
        foreach ([$manifest['assets'][0]['master'], ...$manifest['assets'][0]['variants']] as $file) {
            $files[$file['file']] = base64_encode(File::get(Storage::disk('local')->path('site-assets/'.$file['file'])));
        }
        File::put(storage_path('framework/testing/site-assets/media-fixture.json'), json_encode([
            'html' => $response->getContent(), 'csp' => $response->headers->get('Content-Security-Policy'), 'files' => $files,
            'doc' => json_decode(PageJson::encodeDocument(SiteCaptureImages::document($doc))), 'images' => $set->images(),
            'manifestHash' => $set->hash, 'selections' => array_map(fn (int $width): array => SiteCaptureImages::evidence($doc, $set, $width), [375, 768, 1280]),
        ], JSON_THROW_ON_ERROR));
    }

    public function test_byte_tampering_prevents_finish_without_freezing_or_emitting_an_event(): void
    {
        [$id, $store, $read, $manifest] = $this->lane();
        $read = $store->apply($id, [['t' => 'insert_node', 'node' => SiteAssetFixtures::node()]], 'human', $read['revision']);
        Storage::disk('local')->put('site-assets/'.$manifest['assets'][0]['master']['file'], 'bad bytes');
        $events = DB::table('site_page_events')->where('lane_id', $id)->count();
        try {
            $store->finish($id, $read['revision']);
            $this->fail('Tampered bytes were frozen.');
        } catch (SiteRefused $error) {
            $this->assertSame('image_source_refused', $error->reason);
        }
        $this->assertNull(DB::table('site_pages')->where('lane_id', $id)->value('finished_revision'));
        $this->assertSame($events, DB::table('site_page_events')->where('lane_id', $id)->count());
    }

    public function test_asset_sets_and_handles_cannot_be_used_across_briefs(): void
    {
        [$id, $store, $read, , $directory] = $this->lane();
        $otherRow = DB::table('lab_tests')->where('lab', 'sites')->where('slug', '!=', 'saas-landing-site')->first();
        $other = (new LabTests)->find((int) $otherRow->id);
        $import = (new SiteAssets)->import(SiteAssetFixtures::manifest($other, $directory, 'other-brief-hero'), $directory);
        try {
            $store->apply($id, [['t' => 'insert_node', 'node' => SiteAssetFixtures::node('other-brief-hero')]], 'agent', $read['revision']);
            $this->fail('A handle from a different brief was accepted.');
        } catch (SiteRefused $error) {
            $this->assertSame('image_source_refused', $error->reason);
        }
        DB::table('site_pages')->where('lane_id', $id)->update(['asset_set_sha256' => $import['manifestHash']]);
        $this->expectException(SiteRefused::class);
        $store->get($id);
    }

    public static function badMeasuredImages(): array
    {
        return [['missing'], ['wrong-variant'], ['foreign-origin'], ['forged-signature'], ['zero-width'], ['extra-image'], ['credentials'], ['healthy']];
    }

    public static function malformedFrozenPages(): array
    {
        return [['null-props'], ['null-nodes'], ['forbidden-richtext']];
    }

    #[DataProvider('malformedFrozenPages')]
    public function test_malformed_frozen_pages_are_rejected_before_render_projection_or_sdk_requests(string $defect): void
    {
        [$id, $store, $read] = $this->lane();
        $read = $store->apply($id, [['t' => 'insert_node', 'node' => SiteAssetFixtures::node()]], 'agent', $read['revision']);
        $store->finish($id, $read['revision']);
        $wire = json_decode(PageJson::encodeDocument($read['doc']), false, flags: JSON_THROW_ON_ERROR);
        match ($defect) {
            'null-props' => $wire->nodes->{'test-image'}->props = null,
            'null-nodes' => $wire->nodes = null,
            'forbidden-richtext' => $wire->nodes->{'test-image'} = (object) [
                'id' => 'test-image', 'type' => 'richtext', 'parent' => null, 'order' => 'z',
                'props' => (object) ['html' => '<img src="https://outside.invalid/pixel.png">'], 'style' => (object) ['base' => (object) []],
            ],
        };
        DB::table('site_pages')->where('lane_id', $id)->update(['finished_document_json' => json_encode($wire, JSON_THROW_ON_ERROR)]);
        config(['app.url' => 'https://flabs.test', 'prism-browser.capture.origins' => 'https://flabs.test',
            'prism-browser.sidecar.url' => 'http://127.0.0.1:4319', 'prism-browser.sidecar.token' => str_repeat('test-only-', 4)]);
        Http::fake();
        $signed = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $id], absolute: false);
        $this->get($signed)->assertStatus(422);
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('Malformed frozen state reached capture.');
        } catch (SiteRefused|InvalidArgumentException) {
            Http::assertNothingSent();
        }
    }

    #[DataProvider('badMeasuredImages')]
    public function test_capture_measured_sources_must_match_the_pinned_manifest_and_server_selection(string $defect): void
    {
        [$id, $store, $read, $manifest] = $this->lane();
        $read = $store->apply($id, [['t' => 'insert_node', 'node' => SiteAssetFixtures::node()]], 'agent', $read['revision']);
        $store->finish($id, $read['revision']);
        config(['app.url' => 'https://flabs.test', 'prism-browser.capture.origins' => 'https://flabs.test',
            'prism-browser.sidecar.url' => 'http://127.0.0.1:4319', 'prism-browser.sidecar.token' => str_repeat('test-only-', 4)]);
        $set = (new SiteAssets)->forLane($id);
        $metadata = $set->images()['receipt-hero'];
        $response = ['captures' => array_map(function ($page) use ($manifest, $metadata, $defect): array {
            $selected = SiteCaptureImages::select($manifest['assets'][0], $page->width);
            $variant = collect($metadata['variants'])->firstWhere('width', $selected['width']);
            $images = [['src' => 'https://flabs.test'.$variant['src'], 'natural_width' => $page->width, 'natural_height' => (int) floor($page->width * 2 / 3)]];
            $total = 1;
            if ($page->width === 375) {
                match ($defect) {
                    'missing' => $images = [],
                    'wrong-variant' => $images[0]['src'] = 'https://flabs.test'.$metadata['src'],
                    'foreign-origin' => $images[0]['src'] = str_replace('https://flabs.test', 'https://outside.invalid', $images[0]['src']),
                    'credentials' => $images[0]['src'] = str_replace('https://flabs.test', 'https://ignored@flabs.test', $images[0]['src']),
                    'forged-signature' => $images[0]['src'] = preg_replace('/signature=[a-f0-9]+/', 'signature=forged', $images[0]['src']),
                    'zero-width' => $images[0]['natural_width'] = 0,
                    'extra-image' => $total = 2,
                    'healthy' => null,
                };
            }

            return ['width' => $page->width, 'captured_width' => $page->capturedWidth, 'viewport_height' => 900,
                'page_height' => 900, 'captured_height' => 900, 'clipped' => false, 'png' => base64_encode($page->image->rawContent()),
                'facts' => ['scroll_width' => $page->width, 'horizontal_overflow' => false, 'small_targets' => [], 'small_targets_total' => 0,
                    'images' => $images, 'images_total' => $total]];
        }, SiteCaptureFixtures::pages())];
        Http::fake(['http://127.0.0.1:4319/v1/capture' => Http::response($response)]);
        try {
            $pages = $this->app->make(SitePageCapture::class)->capture($id);
            if ($defect === 'healthy') {
                $this->assertCount(3, $pages);
                $verified = SiteCaptureImages::verifiedEvidence($read['doc'], $set, $pages[0], 'https://flabs.test');
                $this->assertTrue($verified['selectionVerified']);
                $this->assertSame('sdk-page-facts', $verified['measurementSource']);
                $this->assertSame($manifest['assets'][0]['variants'][0]['sha256'], $verified['images'][0]['selectedSha256']);
                $this->assertSame(375, $verified['measuredImages'][0]['natural_width']);
                $this->assertSame(480, $verified['images'][0]['width']);
                $this->assertStringNotContainsString('signature=', json_encode($verified));

                return;
            }
            $this->fail('Unverified SDK image evidence was accepted: '.$defect);
        } catch (BrowserRefused $error) {
            $this->assertSame('capture_images_mismatch', $error->code());
        }
    }
}
