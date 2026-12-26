<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontProbe;
use App\Lab\Sites\Fonts\FontProbeUrls;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteGoogleFonts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\FontProviderFixtures as F;
use Tests\TestCase;

final class SiteFontRoutesTest extends TestCase
{
    use RefreshDatabase;

    private string $sha;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::fake(F::responses());
        $store = new SiteFontStore;
        $provider = new FontProviderHttp(Http::getFacadeRoot());
        (new GoogleFontCatalogue($provider, $store))->refresh();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(F::importResponses());
        $provider = new FontProviderHttp(Http::getFacadeRoot());
        $this->sha = (new SiteGoogleFonts(new GoogleFontCatalogue($provider, $store), $provider, $store))->prepare('Fixture Serif');
    }

    public function test_content_addressed_font_response_has_exact_bytes_and_no_redirect_or_cookie(): void
    {
        $manifest = (new SiteFontStore)->manifest($this->sha);
        $face = $manifest['faces'][0];
        $this->get('/site-fonts/'.$face['sha256'].'.woff2')->assertNotFound();
        // Contract fixture only; native admission is exercised separately.
        DB::table('site_font_manifests')->where('sha256', $this->sha)->update(['verified_at' => now()]);
        $response = $this->get('/site-fonts/'.$face['sha256'].'.woff2')->assertOk();
        $this->assertSame($face['sha256'], hash('sha256', $response->getContent()));
        $this->assertSame('font/woff2', $response->headers->get('Content-Type'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringContainsString('immutable', $response->headers->get('Cache-Control'));
        $this->assertFalse($response->headers->has('Location'));
        $this->assertFalse($response->headers->has('Set-Cookie'));
    }

    public function test_licence_and_notice_ship_as_plain_text(): void
    {
        $manifest = (new SiteFontStore)->manifest($this->sha);
        $this->get('/site-font-licences/'.$manifest['licence']['sha256'].'.txt')->assertNotFound();
        $this->get('/site-font-notices/'.$manifest['notice']['sha256'].'.txt')->assertNotFound();
        DB::table('site_font_manifests')->where('sha256', $this->sha)->update(['verified_at' => now()]);
        $this->assertSame(F::licence(), $this->get('/site-font-licences/'.$manifest['licence']['sha256'].'.txt')->assertOk()->getContent());
        $this->assertStringContainsString('Downloaded unmodified', $this->get('/site-font-notices/'.$manifest['notice']['sha256'].'.txt')->assertOk()->getContent());
    }

    public function test_signed_probe_has_script_free_same_origin_csp_and_uses_only_host_font_sources(): void
    {
        $url = URL::temporarySignedRoute('sites.font-probe', now()->addMinutes(15), ['manifest' => $this->sha, 'batch' => 0], absolute: false);
        $response = $this->get($url)->assertOk();
        $html = $response->getContent();
        $csp = $response->headers->get('Content-Security-Policy');
        $this->assertStringContainsString("script-src 'none'", $csp);
        $this->assertStringContainsString("font-src 'self'", $csp);
        $this->assertStringNotContainsString("font-src 'self' data:", $csp);
        $this->assertStringContainsString('data-prism-capture-ready', $html);
        $this->assertStringNotContainsString('<script', $html);
        foreach (['fonts.googleapis.com', 'fonts.gstatic.com', 'raw.githubusercontent.com', 'local('] as $external) {
            $this->assertStringNotContainsString($external, $html);
        }
        $this->assertFalse($response->headers->has('Set-Cookie'));
        $this->get('/site-font-probes/'.$this->sha.'/0')->assertForbidden();
    }

    public function test_candidate_font_urls_are_short_lived_and_bound_to_the_manifest_and_object(): void
    {
        $page = app(FontProbe::class)->page($this->sha, 0);
        $src = array_values($page['assets'])[0]['faces'][0]['src'];
        $this->assertStringStartsWith('/site-font-probe-assets/'.$this->sha.'/', $src);
        $this->get($src)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $parts = explode('/', $src);
        $wrong = $parts;
        $wrong[3] = str_repeat('f', 64);
        $this->get(implode('/', $wrong))->assertForbidden();
        $wrong = $parts;
        $wrong[2] = str_repeat('f', 64);
        $this->get(implode('/', $wrong))->assertForbidden();
        $wrong = $parts;
        $wrong[5] = str_repeat('0', 64).'.woff2';
        $this->get(implode('/', $wrong))->assertForbidden();
        $orphan = (new SiteFontStore)->putObject('woff2', file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/InterVariable-Italic.woff2')));
        $this->get(FontProbeUrls::font($this->sha, $orphan['sha256']))->assertNotFound();
        $this->travel(11)->minutes();
        $this->get($src)->assertForbidden();
    }

    public function test_missing_and_corrupt_objects_refuse_instead_of_serving_any_partial_bytes(): void
    {
        $this->get('/site-fonts/'.str_repeat('f', 64).'.woff2')->assertNotFound();
        $face = (new SiteFontStore)->manifest($this->sha)['faces'][0];
        DB::table('site_font_manifests')->where('sha256', $this->sha)->update(['verified_at' => now()]);
        $path = 'site-fonts/objects/woff2/'.$face['sha256'].'.woff2';
        $bytes = Storage::disk('local')->get($path);
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 1);
        Storage::disk('local')->put($path, $bytes);
        $this->get('/site-fonts/'.$face['sha256'].'.woff2')->assertNotFound();
    }
}
