<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteCaptureImages;
use Illuminate\Http\Client\Factory;
use Prism\Browser\Capture\CaptureOrigins;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;
use Prism\Browser\Exceptions\BrowserRefused;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use Throwable;

final class BrowserSidecarContractTest extends TestCase
{
    private ?Process $sidecar = null;

    private string $state = '';

    private function capture(string $mode, array $options = []): PageCapture
    {
        $this->state = tempnam(sys_get_temp_dir(), 'sidecar-contract-');
        $this->sidecar = new Process([PHP_BINARY, base_path('tests/Fixtures/browser-sidecar-http.php'), $this->state, $mode]);
        $this->sidecar->setTimeout(30)->start();
        $ready = '';
        $this->assertTrue($this->sidecar->waitUntil(function (string $type, string $output) use (&$ready): bool {
            if ($type === Process::OUT) {
                $ready .= $output;
            }

            return str_contains($ready, "\n");
        }), 'The private loopback fixture did not bind.');
        $bound = json_decode(trim($ready), true, flags: JSON_THROW_ON_ERROR);
        $http = new Factory;
        if ($options !== []) {
            $http->globalOptions($options);
        }

        return new PageCapture($http, CaptureOrigins::parse('https://capture.test'), $bound['origin'], str_repeat('fixture-only-', 3));
    }

    private function counts(): array
    {
        return json_decode(file_get_contents($this->state), true, flags: JSON_THROW_ON_ERROR);
    }

    private function request(PageCapture $capture): array
    {
        return $capture->capture('https://capture.test/page', new CaptureRequest([375]));
    }

    protected function tearDown(): void
    {
        if ($this->sidecar !== null) {
            $this->sidecar->stop(0);
            $this->assertFalse($this->sidecar->isRunning(), 'The finite sidecar fixture remained running.');
        }
        if ($this->state !== '' && is_file($this->state)) {
            unlink($this->state);
        }
        parent::tearDown();
    }

    public function test_a_sidecar_redirect_cannot_contact_another_origin(): void
    {
        $capture = $this->capture('cross');
        $failure = null;
        try {
            $this->request($capture);
        } catch (Throwable $error) {
            $failure = $error;
        }
        $this->assertSame(0, $this->counts()['sink'], 'Capture followed a redirect away from its sidecar origin.');
        $this->assertInstanceOf(BrowserRefused::class, $failure);
        $this->assertSame('sidecar_redirect_refused', $failure->code());
        $this->assertSame('sidecar_redirect_refused', SiteCaptureImages::failure($failure)['code']);
        $this->assertNull($failure->getPrevious());
    }

    public function test_a_same_origin_redirect_keeps_capture_and_authorization_working(): void
    {
        $pages = $this->request($this->capture('same'));
        $this->assertCount(1, $pages);
        $this->assertSame(375, $pages[0]->width);
        $this->assertSame(1, $pages[0]->capturedHeight);
        $this->assertSame(['source' => 2, 'sink' => 0, 'capture' => 1, 'token_present' => true], $this->counts());
    }

    public function test_an_operator_can_keep_redirects_disabled(): void
    {
        $capture = $this->capture('same', ['allow_redirects' => false]);
        try {
            $this->request($capture);
            $this->fail('A disabled redirect returned capture evidence.');
        } catch (BrowserRefused $error) {
            $this->assertSame('sidecar_failed', $error->code());
        }
        $this->assertSame(0, $this->counts()['capture']);
        $this->assertSame(1, $this->counts()['source']);
    }

    public function test_a_malformed_location_is_a_stable_failure_without_a_transport_exception(): void
    {
        $failure = null;
        try {
            $this->request($this->capture('malformed'));
        } catch (Throwable $error) {
            $failure = $error;
        }
        $this->assertInstanceOf(BrowserRefused::class, $failure);
        $this->assertSame('sidecar_failed', $failure->code());
        $this->assertNull($failure->getPrevious());
        $this->assertSame(0, $this->counts()['sink']);
    }
}
