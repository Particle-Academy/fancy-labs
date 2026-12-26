<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\Fonts\FontAdmission;
use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\FontProbe;
use App\Lab\Sites\Fonts\FontProviderHttp;
use App\Lab\Sites\Fonts\GoogleFontCatalogue;
use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\Fonts\SiteGoogleFonts;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use FancyCms\Exceptions\FontResolutionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Exceptions\BrowserRefused;
use Tests\Support\FontProviderFixtures as F;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

final class FontAdmissionTest extends TestCase
{
    use RefreshDatabase;

    private string $sha;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://flabs.test', 'prism-browser.capture.origins' => 'https://flabs.test',
            'prism-browser.sidecar.url' => 'http://127.0.0.1:4319', 'prism-browser.sidecar.token' => str_repeat('test-only-', 4)]);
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
        Http::swap(new Factory);
        Http::preventStrayRequests();
    }

    private function capture(Request $request, bool $measured = true, bool $custom = true): array
    {
        $png = SiteCaptureFixtures::pages()[0]->image->rawContent();

        return ['captures' => [['width' => 375, 'captured_width' => 375, 'viewport_height' => 900, 'page_height' => 900,
            'captured_height' => 900, 'clipped' => false, 'png' => base64_encode($png),
            'facts' => ['scroll_width' => 375, 'horizontal_overflow' => false, 'small_targets' => [], 'small_targets_total' => 0,
                'fonts_measured' => $measured, 'fonts' => array_map(static fn ($r) => ['family' => $r['family'], 'weight' => (string) $r['weight'], 'style' => $r['style'], 'status' => 'loaded'], $request['require_fonts']),
                'rendered_fonts' => [['family' => 'Fixture technical font', 'glyph_count' => 20, 'custom' => $custom]]],
        ]]];
    }

    public function test_only_native_measured_capture_of_every_file_admits_the_exact_manifest(): void
    {
        Http::fake(fn (Request $r) => Http::response($this->capture($r)));
        $result = $this->app->make(FontAdmission::class)->admit($this->sha);
        $this->assertSame($this->sha, $result);
        $this->assertSame($this->sha, (new SiteFontStore)->active('google', 'Fixture Serif'));
        $record = DB::table('site_font_manifests')->where('sha256', $this->sha)->first();
        $this->assertNotNull($record->verified_at);
        $evidence = json_decode($record->verification_json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($this->sha, $evidence['manifestSha256']);
        $this->assertCount(1, $evidence['batches']);
        $this->assertStringNotContainsString('signature=', $record->verification_json);
        Http::assertSent(function (Request $r): bool {
            $this->assertSame([375], $r['widths']);
            $this->assertTrue($r['measure']);
            $this->assertTrue($r['wait_for_ready_attribute']);
            $this->assertCount(1, $r['require_fonts']);
            $this->assertStringStartsWith('cms-font-', $r['require_fonts'][0]['family']);
            $this->assertTrue(URL::hasValidRelativeSignature(\Illuminate\Http\Request::create($r['url'])));

            return str_starts_with($r['url'], 'https://flabs.test/site-font-probes/'.$this->sha.'/0?');
        });
        Http::assertSentCount(1);
    }

    public function test_revoking_admission_refuses_an_existing_binding_even_if_its_family_pointer_remains(): void
    {
        Queue::fake();
        Http::fake(fn (Request $r) => Http::response($this->capture($r)));
        $this->app->make(FontAdmission::class)->admit($this->sha);
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $lane = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']])['lanes'][0]['id'];
        $doc = SiteFontFixtures::document();
        $doc['theme']['font']['body'] = ['family' => 'Fixture Serif', 'source' => 'google', 'weights' => [400]];
        $doc['nodes']['title']['style']['base']['fontWeight'] = 400;
        $state = (new SiteSessions)->initialize($lane, $doc);
        $this->assertSame($this->sha, app(SiteFontBindings::class)->resolve($lane, $state['revision'], $state['doc'])['bindings']['google:Fixture Serif']);
        DB::table('site_font_manifests')->where('sha256', $this->sha)->update(['verified_at' => null]);
        $this->expectException(FontResolutionException::class);
        $this->expectExceptionMessage('font-not-admitted');
        app(SiteFontBindings::class)->resolve($lane, $state['revision'], $state['doc']);
    }

    public function test_native_font_refusal_never_creates_an_active_family_or_verification(): void
    {
        Http::fake(['*' => Http::response(['error' => 'capture_fonts_failed'], 422)]);
        try {
            $this->app->make(FontAdmission::class)->admit($this->sha);
            $this->fail('Native refusal admitted a family.');
        } catch (BrowserRefused $e) {
            $this->assertSame('capture_fonts_failed', $e->code());
        }
        $this->assertNull((new SiteFontStore)->active('google', 'Fixture Serif'));
        $this->assertNull(DB::table('site_font_manifests')->where('sha256', $this->sha)->value('verified_at'));
    }

    public function test_missing_measurements_and_system_only_glyphs_cannot_be_admitted(): void
    {
        foreach ([[false, true], [true, false]] as [$measured, $custom]) {
            $this->app->forgetInstance(PageCapture::class);
            Http::swap(new Factory);
            Http::preventStrayRequests();
            Http::fake(fn (Request $r) => Http::response($this->capture($r, $measured, $custom)));
            try {
                $this->app->make(FontAdmission::class)->admit($this->sha);
                $this->fail('Incomplete font evidence admitted.');
            } catch (FontImportRefused $e) {
                $this->assertSame('font_verification_refused', $e->reason);
            }
            $this->assertNull((new SiteFontStore)->active('google', 'Fixture Serif'));
        }
    }

    public function test_later_batch_failure_keeps_the_previous_active_manifest_and_staged_candidate_unverified(): void
    {
        Http::fake(fn (Request $r) => Http::response($this->capture($r)));
        $this->app->make(FontAdmission::class)->admit($this->sha);
        $store = new SiteFontStore;
        $candidate = $store->manifest($this->sha);
        $candidate['faces'] = [];
        $font = file_get_contents(base_path('vendor/particle-academy/fancy-cms/fonts/inter-4.1/InterVariable.woff2'));
        for ($i = 0; $i < FontProbe::BATCH_SIZE + 1; $i++) {
            // Distinct header-valid synthetic objects exercise batching, not real decoding evidence.
            $bytes = $font.chr($i);
            $bytes = substr_replace($bytes, pack('N', strlen($bytes)), 8, 4);
            $object = $store->putObject('woff2', $bytes);
            $candidate['faces'][] = ['sha256' => $object['sha256'], 'bytes' => $object['bytes'], 'weight' => 400, 'style' => 'normal'];
        }
        $next = $store->stageManifest($candidate);
        $this->app->forgetInstance(PageCapture::class);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $count = 0;
        Http::fake(function (Request $r) use (&$count) {
            return ++$count === 1 ? Http::response($this->capture($r)) : Http::response(['error' => 'capture_fonts_failed'], 422);
        });
        try {
            $this->app->make(FontAdmission::class)->admit($next);
            $this->fail('Partial admission activated.');
        } catch (BrowserRefused $e) {
            $this->assertSame('capture_fonts_failed', $e->code());
        }
        $this->assertSame(2, $count);
        $this->assertSame($this->sha, $store->active('google', 'Fixture Serif'));
        $this->assertNull(DB::table('site_font_manifests')->where('sha256', $next)->value('verified_at'));
    }
}
