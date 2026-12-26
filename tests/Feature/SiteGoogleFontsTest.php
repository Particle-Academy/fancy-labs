<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteGoogleFonts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FontProviderFixtures as F;
use Tests\TestCase;

final class SiteGoogleFontsTest extends TestCase
{
    use RefreshDatabase;

    private string $catalogueHash;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Http::fake(F::responses());
        $this->catalogueHash = (new GoogleFontCatalogue(new FontProviderHttp(Http::getFacadeRoot()), new SiteFontStore))->refresh();
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function importer(): SiteGoogleFonts
    {
        $provider = new FontProviderHttp(Http::getFacadeRoot());
        $store = new SiteFontStore;

        return new SiteGoogleFonts(new GoogleFontCatalogue($provider, $store), $provider, $store);
    }

    public function test_preparation_pins_catalogue_css_profile_licence_and_unchanged_woff2_objects_without_activating_a_family(): void
    {
        Http::fake(F::importResponses());
        $sha = $this->importer()->prepare('Fixture Serif', [400], ['normal']);
        $store = new SiteFontStore;
        $manifest = $store->manifest($sha);
        $this->assertSame('Fixture Serif', $manifest['family']);
        $this->assertSame('google', $manifest['source']);
        $this->assertSame($this->catalogueHash, $manifest['catalogueSha256']);
        $this->assertSame(F::REVISION, $manifest['catalogueRevision']);
        $this->assertSame(hash('sha256', F::css()), $manifest['provenance']['cssSha256']);
        $this->assertSame(FontProviderHttp::PROFILE, $manifest['provenance']['profile']);
        $this->assertSame(hash('sha256', F::licence()), $manifest['licence']['sha256']);
        $this->assertSame(['latin-ext', 'latin'], array_column($manifest['faces'], 'subset'));
        $this->assertCount(2, $manifest['faces']);
        $this->assertSame($manifest['faces'][0]['sha256'], $manifest['faces'][1]['sha256'], 'One unmodified binary may serve multiple declared ranges.');
        $this->assertNull($store->active('google', 'Fixture Serif'));
        $this->assertNull(DB::table('site_font_manifests')->where('sha256', $sha)->value('verified_at'));
        Http::assertSentCount(3);
    }

    public function test_unknown_family_or_unsupported_variant_never_contacts_the_provider(): void
    {
        Http::fake();
        foreach ([['Unknown', [400], ['normal'], 'font_unknown_family'], ['Fixture Serif', [100], ['normal'], 'font_variant_refused'], ['Fixture Serif', [400], ['italic'], 'font_variant_refused']] as [$family, $weights, $styles, $reason]) {
            try {
                $this->importer()->prepare($family, $weights, $styles);
                $this->fail('Unsupported font accepted.');
            } catch (FontImportRefused $error) {
                $this->assertSame($reason, $error->reason);
            }
        }
        Http::assertNothingSent();
    }

    public function test_wrong_pinned_licence_refuses_before_any_css_or_font_request(): void
    {
        $responses = F::importResponses();
        $responses['https://raw.githubusercontent.com/google/fonts/'.F::REVISION.'/ofl/fixtureserif/OFL.txt'] = Http::response('wrong licence', 200, ['Content-Type' => 'text/plain']);
        Http::fake($responses);
        try {
            $this->importer()->prepare('Fixture Serif', [400], ['normal']);
            $this->fail('Wrong licence accepted.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_licence_refused', $error->reason);
        }
        Http::assertSentCount(1);
        $this->assertSame(0, DB::table('site_font_manifests')->count());
    }

    public function test_wrong_css_family_is_not_forwarded_or_fetched(): void
    {
        $responses = F::importResponses();
        $responses['https://fonts.googleapis.com/css2*'] = Http::response(str_replace('Fixture Serif', 'Wrong Family', F::css()), 200, ['Content-Type' => 'text/css']);
        Http::fake($responses);
        try {
            $this->importer()->prepare('Fixture Serif', [400], ['normal']);
            $this->fail('Wrong CSS accepted.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_css_refused', $error->reason);
        }
        Http::assertSentCount(2);
        $this->assertSame(0, DB::table('site_font_manifests')->count());
    }

    public function test_corrupt_font_bytes_leave_no_staged_or_active_family(): void
    {
        $responses = F::importResponses();
        $responses['https://fonts.gstatic.com/s/fixtureserif/v1/font.woff2'] = Http::response('not a WOFF2', 200, ['Content-Type' => 'font/woff2']);
        Http::fake($responses);
        try {
            $this->importer()->prepare('Fixture Serif', [400], ['normal']);
            $this->fail('Corrupt font accepted.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_file_refused', $error->reason);
        }
        $this->assertSame(0, DB::table('site_font_manifests')->count());
        $this->assertNull((new SiteFontStore)->active('google', 'Fixture Serif'));
    }
}
