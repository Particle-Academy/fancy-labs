<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProbe;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteFontManifest;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteGoogleFonts;
use FancyCms\Document\PageDoc;
use FancyCms\Render\PageRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FontProviderFixtures as F;
use Tests\TestCase;

final class FontProbeTest extends TestCase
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

    public function test_renderer_asset_never_contains_a_provider_url_and_uses_the_exact_pinned_manifest_alias(): void
    {
        $asset = (new SiteFontManifest(new SiteFontStore))->asset($this->sha);
        $this->assertSame($this->sha, $asset['manifestSha256']);
        $this->assertSame('Fixture Serif', $asset['family']);
        foreach ($asset['faces'] as $face) {
            $this->assertSame('/site-fonts/'.$face['sha256'].'.woff2', $face['src']);
            $this->assertArrayNotHasKey('origin', $face);
        }
        $this->assertStringNotContainsString('https://', json_encode($asset));
    }

    public function test_each_unique_file_gets_an_independent_probe_alias_without_unicode_range_filtering(): void
    {
        $probe = new FontProbe(new SiteFontManifest(new SiteFontStore));
        $this->assertSame(1, $probe->batchCount($this->sha));
        $page = $probe->page($this->sha, 0);
        PageDoc::assert($page['doc'], ['text']);
        $this->assertCount(1, $page['required']);
        $rendered = PageRenderer::render($page['doc'], fontResolver: fn ($ref) => $page['assets'][$ref['family']] ?? null, fontDisplay: 'block');
        $this->assertStringContainsString('cms-font-', $rendered['css']);
        $this->assertStringContainsString('font-display: block;', $rendered['css']);
        $this->assertStringNotContainsString('unicode-range:', $rendered['css'], 'Probe loads the file itself, independently of production subset matching.');
        $this->assertStringNotContainsString('https://', $rendered['css']);
        $this->assertSame('normal', $page['required'][0]['style']);
        $this->assertSame(400, $page['required'][0]['weight']);
    }

    public function test_production_asset_preserves_unicode_ranges_while_probe_samples_real_characters(): void
    {
        $manifest = new SiteFontManifest(new SiteFontStore);
        $this->assertSame('U+0100-024F', $manifest->asset($this->sha)['faces'][0]['unicodeRange']);
        $page = (new FontProbe($manifest))->page($this->sha, 0);
        $text = array_values($page['doc']['nodes'])[0]['props']['content'];
        $this->assertGreaterThan(0, mb_strlen($text));
        $this->assertLessThanOrEqual(128, mb_strlen($text));
    }

    public function test_missing_or_empty_manifests_never_form_a_successful_empty_probe(): void
    {
        $store = new SiteFontStore;
        $sha = $store->stageManifest(['family' => 'Empty', 'source' => 'google', 'faces' => []]);
        $this->expectException(FontImportRefused::class);
        (new FontProbe(new SiteFontManifest($store)))->page($sha, 0);
    }
}
