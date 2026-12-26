<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class SiteImageSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function page(): array
    {
        Queue::fake();
        Storage::fake('local');
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $id = $run['lanes'][0]['id'];
        $store = new SiteSessions;

        return [$id, $store, $store->initialize($id, ReferencePages::premium())];
    }

    private function image(mixed $src): array
    {
        return ['id' => 'probe-image', 'type' => 'image', 'parent' => null, 'order' => 'z',
            'props' => ['src' => $src, 'alt' => 'A supplied illustration', 'loading' => 'eager'], 'style' => ['base' => []]];
    }

    private function assertSamePage(array $expected, array $actual): void
    {
        $this->assertSame($expected['revision'], $actual['revision']);
        $this->assertSame(PageJson::encodeDocument($expected['doc']), PageJson::encodeDocument($actual['doc']));
    }

    public static function untrustedSources(): array
    {
        $sources = ['https' => 'https://outside.invalid/track.png', 'http' => 'http://outside.invalid/track.png',
            'protocol-relative' => '//outside.invalid/track.png', 'data' => 'data:image/png;base64,aA==',
            'blob' => 'blob:https://flabs.test/id', 'unhashed-local' => '/images/untrusted.png',
            'unregistered-hash' => '/site-assets/'.str_repeat('a', 64).'.png',
            'binding' => ['kind' => 'literal', 'value' => 'https://outside.invalid/track.png']];
        $cases = [];
        foreach (['agent', 'human'] as $actor) {
            foreach ($sources as $name => $source) {
                $cases[$actor.'-'.$name] = [$source, $actor];
            }
        }

        return $cases;
    }

    #[DataProvider('untrustedSources')]
    public function test_apply_refuses_untrusted_images_atomically_for_both_actors(mixed $source, string $actor): void
    {
        [$id, $store, $read] = $this->page();
        $row = (array) DB::table('site_pages')->where('lane_id', $id)->first();
        $events = DB::table('site_page_events')->where('lane_id', $id)->count();
        try {
            $store->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Must roll back']],
                ['t' => 'insert_node', 'node' => $this->image($source)]], $actor, $read['revision']);
            $this->fail('An untrusted image source was accepted.');
        } catch (SiteRefused $error) {
            $this->assertSame('image_source_refused', $error->reason);
            $this->assertSame($read['revision'], $error->revision);
        }
        $this->assertSamePage($read, $store->get($id));
        $this->assertSame($row, (array) DB::table('site_pages')->where('lane_id', $id)->first());
        $this->assertSame($events, DB::table('site_page_events')->where('lane_id', $id)->count());
    }

    public function test_the_cms_tool_returns_a_refusal_at_the_observed_revision(): void
    {
        [$id, $store, $read] = $this->page();
        $answer = json_decode((new SiteTools($store, $id))->call('cms_apply', [
            'basedOn' => $read['revision'], 'ops' => [['t' => 'insert_node', 'node' => $this->image('https://outside.invalid/track.png')]],
        ]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($answer['isError'] ?? false);
        $this->assertSame('image_source_refused', $answer['error']['code']);
        $this->assertSame($read['revision'], $answer['revision']);
        $this->assertSamePage($read, $store->get($id));
    }

    public function test_the_entire_candidate_is_checked_after_a_property_edit(): void
    {
        [$id, $store, $read] = $this->page();
        $next = $store->apply($id, [['t' => 'insert_node', 'node' => $this->image('')]], 'human', $read['revision']);
        try {
            $store->apply($id, [['t' => 'set_node_props', 'id' => 'probe-image', 'patch' => ['src' => 'https://outside.invalid/track.png']]], 'human', $next['revision']);
            $this->fail('Updating an existing image bypassed the source policy.');
        } catch (SiteRefused $error) {
            $this->assertSame('image_source_refused', $error->reason);
        }
        $this->assertSamePage($next, $store->get($id));
    }

    public static function cssFetches(): array
    {
        return [['url(https://outside.invalid/track.png)'], ['u\\72l(https://outside.invalid/track.png)'],
            ['u/**/rl(https://outside.invalid/track.png)'], ['image-set("https://outside.invalid/track.png" 1x)']];
    }

    #[DataProvider('cssFetches')]
    public function test_css_cannot_bypass_the_image_source_boundary(string $value): void
    {
        [$id, $store, $read] = $this->page();
        $this->expectException(SiteRefused::class);
        $store->apply($id, [['t' => 'set_style', 'id' => 'hero', 'breakpoint' => 'base', 'patch' => ['background' => $value]]], 'agent', $read['revision']);
    }

    public function test_even_a_host_stored_hash_verified_raster_cannot_bypass_the_brief_catalogue(): void
    {
        [$id, $store, $read] = $this->page();
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl6xQAAAABJRU5ErkJggg==', true);
        $file = hash('sha256', $png).'.png';
        Storage::disk('local')->put('site-assets/'.$file, $png);
        $this->expectException(SiteRefused::class);
        $store->apply($id, [['t' => 'insert_node', 'node' => $this->image('/site-assets/'.$file)]], 'agent', $read['revision']);
    }

    public function test_initialization_does_not_store_an_untrusted_image(): void
    {
        [$id] = $this->page();
        DB::table('site_pages')->where('lane_id', $id)->delete();
        $doc = ReferencePages::premium();
        $doc['nodes']['probe-image'] = $this->image('https://outside.invalid/track.png');
        $this->expectException(SiteRefused::class);
        (new SiteSessions)->initialize($id, $doc);
    }

    public function test_a_legacy_frozen_external_image_is_refused_before_render_or_capture(): void
    {
        [$id, $store, $read] = $this->page();
        $store->finish($id, $read['revision']);
        $doc = $read['doc'];
        $doc['nodes']['probe-image'] = $this->image('https://outside.invalid/track.png');
        DB::table('site_pages')->where('lane_id', $id)->update(['finished_document_json' => PageJson::encodeDocument($doc)]);
        $signed = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $id], absolute: false);
        $response = $this->get($signed)->assertStatus(422);
        $this->assertStringNotContainsString('outside.invalid', $response->getContent());
        $this->assertMatchesRegularExpression("/(?:^|;)\\s*img-src 'self'\\s*(?:;|$)/", $response->headers->get('Content-Security-Policy'));
        Http::fake();
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('An unsafe frozen image triggered capture.');
        } catch (SiteRefused $error) {
            $this->assertSame('image_source_refused', $error->reason);
        }
        Http::assertNothingSent();
    }

    public function test_render_csp_is_same_origin_only_and_exports_actual_headers_for_the_browser_probe(): void
    {
        [$id, $store, $read] = $this->page();
        $store->finish($id, $read['revision']);
        $signed = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $id], absolute: false);
        $response = $this->get($signed)->assertOk();
        $policy = $response->headers->get('Content-Security-Policy');
        $directory = storage_path('framework/testing/site-image-security');
        File::ensureDirectoryExists($directory);
        File::put($directory.'/fixture.json', json_encode(['html' => $response->getContent(), 'csp' => $policy], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->assertMatchesRegularExpression("/(?:^|;)\\s*img-src 'self'\\s*(?:;|$)/", $policy);
        $this->assertStringContainsString("script-src 'none'", $policy);
        $this->assertStringNotContainsString("'unsafe-inline'", $policy);
    }
}
