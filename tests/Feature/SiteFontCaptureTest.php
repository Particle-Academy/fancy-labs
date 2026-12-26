<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteCaptureImages;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Prism\Browser\Exceptions\BrowserRefused;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures as F;
use Tests\TestCase;

final class SiteFontCaptureTest extends TestCase
{
    use RefreshDatabase;

    private int $lane;

    private string $sha;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
        config(['app.url' => 'https://flabs.test', 'prism-browser.capture.origins' => 'https://flabs.test',
            'prism-browser.sidecar.url' => 'http://127.0.0.1:4319', 'prism-browser.sidecar.token' => str_repeat('test-only-', 4)]);
        $this->sha = F::inter();
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $this->lane = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']])['lanes'][0]['id'];
        $state = (new SiteSessions)->initialize($this->lane, F::document());
        (new SiteSessions)->finish($this->lane, $state['revision']);
    }

    private function response(bool $complete): array
    {
        $captures = [];
        foreach (SiteCaptureFixtures::pages() as $page) {
            $facts = ['scroll_width' => $page->width, 'horizontal_overflow' => false, 'small_targets' => [], 'small_targets_total' => 0];
            if ($complete) {
                $facts += ['fonts_measured' => true, 'fonts' => [['family' => 'cms-font-'.$this->sha, 'weight' => '100 900', 'style' => 'normal', 'status' => 'loaded']],
                    'rendered_fonts' => [['family' => 'Inter Variable', 'glyph_count' => 12, 'custom' => true]]];
            }
            $captures[] = ['width' => $page->width, 'captured_width' => $page->width, 'viewport_height' => 900, 'page_height' => 900,
                'captured_height' => 900, 'clipped' => false, 'png' => base64_encode($page->image->rawContent()), 'facts' => $facts];
        }

        return ['captures' => $captures];
    }

    public function test_every_structured_site_capture_requires_the_exact_pinned_alias_and_all_requested_faces(): void
    {
        Http::fake(['*' => Http::response($this->response(true))]);
        $pages = app(SitePageCapture::class)->capture($this->lane);
        $this->assertCount(3, $pages);
        Http::assertSent(function (Request $r): bool {
            $this->assertSame([['family' => 'cms-font-'.$this->sha, 'weight' => 400, 'style' => 'normal'], ['family' => 'cms-font-'.$this->sha, 'weight' => 700, 'style' => 'normal']], $r['require_fonts']);

            return $r['widths'] === [375, 768, 1280] && $r['require_images'] === true;
        });
    }

    public function test_old_or_incomplete_sidecar_facts_refuse_even_when_the_http_response_is_successful(): void
    {
        Http::fake(['*' => Http::response($this->response(false))]);
        try {
            app(SitePageCapture::class)->capture($this->lane);
            $this->fail('Missing font facts were accepted.');
        } catch (BrowserRefused $e) {
            $this->assertSame('capture_fonts_failed', $e->code());
        }
    }

    public function test_saved_native_font_refusal_retains_only_bounded_host_alias_diagnostics(): void
    {
        $face = ['family' => 'cms-font-'.$this->sha, 'weight' => 400, 'style' => 'normal', 'status' => 'error'];
        $error = new BrowserRefused('capture_fonts_failed', 'Constant failure.', ['failed_fonts' => [$face], 'failed_fonts_total' => 1]);
        $this->assertSame(['code' => 'capture_fonts_failed', 'failed_fonts' => [$face], 'failed_fonts_total' => 1], SiteCaptureImages::failure($error));
    }
}
