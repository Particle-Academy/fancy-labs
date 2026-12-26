<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Exceptions\BrowserRefused;
use Tests\TestCase;

final class SitePageCaptureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://flabs.test',
            'prism-browser.capture.origins' => 'https://flabs.test',
            'prism-browser.sidecar.url' => 'http://127.0.0.1:4319',
            'prism-browser.sidecar.token' => str_repeat('test-only-', 4),
        ]);
        Http::preventStrayRequests();
    }

    private function page(bool $finish = true): int
    {
        Queue::fake();
        $test = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $id = $run['lanes'][0]['id'];
        $store = new SiteSessions;
        $state = $store->initialize($id, ReferencePages::premium());
        if ($finish) {
            $store->finish($id, $state['revision']);
        }

        return $id;
    }

    /** Synthetic PNGs exercise the HTTP contract; these are not browser evidence. */
    private function response(): array
    {
        $captures = [];
        foreach ([375, 768, 1280] as $width) {
            $chunk = static fn (string $kind, string $data): string => pack('N', strlen($data)).$kind.$data.pack('N', crc32($kind.$data));
            $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', $width, 900, 8, 2, 0, 0, 0))
                .$chunk('IDAT', gzcompress(str_repeat("\0".str_repeat("\xff", $width * 3), 900))).$chunk('IEND', '');
            $captures[] = [
                'width' => $width, 'captured_width' => $width, 'viewport_height' => 900,
                'page_height' => 900, 'captured_height' => 900, 'clipped' => false, 'png' => base64_encode($png),
                'facts' => ['scroll_width' => $width, 'horizontal_overflow' => false, 'small_targets' => [], 'small_targets_total' => 0],
            ];
        }

        return ['captures' => $captures];
    }

    public function test_adapter_uses_a_signed_host_page_and_returns_three_measured_images(): void
    {
        $id = $this->page();
        Http::fake(['http://127.0.0.1:4319/v1/capture' => Http::response($this->response())]);
        $pages = $this->app->make(SitePageCapture::class)->capture($id);

        $this->assertSame([375, 768, 1280], array_column($pages, 'width'));
        foreach ($pages as $page) {
            $this->assertSame('image/png', $page->image->mimeType());
            $this->assertSame($page->bytes, strlen($page->image->rawContent()));
            $this->assertSame($page->width, $page->facts->scrollWidth);
            $this->assertFalse($page->clipped);
        }
        Http::assertSent(function (Request $request) use ($id): bool {
            $url = $request['url'];
            $relative = substr($url, strlen('https://flabs.test'));
            $this->assertStringStartsWith('/sites/'.$id.'/render?', $relative);
            $this->assertTrue(URL::hasValidRelativeSignature(\Illuminate\Http\Request::create($url)));
            $this->get($relative)->assertOk();

            return $request['widths'] === [375, 768, 1280]
                && $request['measure'] === true && $request['full_page'] === true
                && $request['clip'] === false && $request['wait_for_ready_attribute'] === true
                && $request['require_images'] === true;
        });
        Http::assertSentCount(1);
    }

    public function test_unfinished_pages_cannot_trigger_a_browser_request(): void
    {
        $id = $this->page(false);
        Http::fake();
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('An unfinished page was captured.');
        } catch (SiteRefused $error) {
            $this->assertSame('page_unfinished', $error->reason);
        }
        Http::assertNothingSent();
    }

    public function test_undeclared_host_and_browser_failure_are_refusals_not_empty_evidence(): void
    {
        $id = $this->page();
        config(['prism-browser.capture.origins' => 'https://other.test']);
        Http::fake();
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('An undeclared capture origin was accepted.');
        } catch (BrowserRefused $error) {
            $this->assertSame('capture_origin_not_declared', $error->code());
        }
        Http::assertNothingSent();
    }

    public function test_sidecar_timeout_stays_an_explicit_failure(): void
    {
        $id = $this->page();
        Http::fake(['*' => Http::response(['error' => 'capture_timeout'], 504)]);
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('A timed-out capture returned evidence.');
        } catch (BrowserRefused $error) {
            $this->assertSame('capture_timeout', $error->code());
        }
    }
}
