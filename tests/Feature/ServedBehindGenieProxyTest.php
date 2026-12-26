<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * flabs.gen is served over https by Genie's front door, which reaches this app
 * over plain http on 127.0.0.1. Without trusting that proxy, every URL the app
 * rendered -- the Vite bundle included -- was http, and a browser on the https
 * page blocked the script as mixed content: the site rendered nothing at all.
 *
 * Asserted on the HTML the page serves, because that is what the browser loads.
 */
final class ServedBehindGenieProxyTest extends TestCase
{
    use RefreshDatabase;

    private function scriptSources(string $html): array
    {
        preg_match_all('#<script[^>]+src="([^"]+)"#', $html, $m);

        return $m[1];
    }

    public function test_the_bundle_is_served_with_the_scheme_the_local_proxy_forwards(): void
    {
        $html = $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => 'flabs.gen'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'flabs.gen', 'X-Forwarded-Port' => '443'])
            ->get('http://flabs.gen/')
            ->getContent();

        $sources = $this->scriptSources((string) $html);
        $this->assertNotSame([], $sources, 'The page rendered no script tags, so this test measures nothing.');
        foreach ($sources as $src) {
            $this->assertStringStartsWith('https://flabs.gen/', $src);
        }
    }

    public function test_a_remote_caller_cannot_redirect_the_bundle(): void
    {
        $html = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_HOST' => 'flabs.gen'])
            ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
            ->get('http://flabs.gen/')
            ->getContent();

        $this->assertStringNotContainsString('evil.example', (string) $html);
    }
}
