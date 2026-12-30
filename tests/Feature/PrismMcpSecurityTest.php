<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Transport\HttpTransport;
use Tests\TestCase;
use Throwable;

final class PrismMcpSecurityTest extends TestCase
{
    public function test_an_invalid_configured_header_is_refused_without_exposing_its_value(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $canary = "invented-header-canary\r\nInjected: value";
        $failure = null;
        try {
            (new HttpTransport(app(Factory::class), 'https://example.test/mcp', 'fixture'))
                ->withHeaders(['X-Example-Key' => $canary])->send('{}');
        } catch (Throwable $error) {
            $failure = $error;
        }
        $this->assertNotNull($failure);
        $this->assertStringNotContainsString('invented-header-canary', $failure->getMessage());
        $this->assertStringNotContainsString('https://example.test/mcp', $failure->getMessage());
        $this->assertNull($failure->getPrevious());
        Http::assertNothingSent();
    }

    public function test_custom_header_credentials_cannot_share_a_cached_tool_list(): void
    {
        Cache::flush();
        $requests = 0;
        Http::preventStrayRequests();
        Http::fake(['https://example.test/mcp' => static function (Request $request) use (&$requests) {
            $requests++;
            $rpc = $request->data();
            $name = $request->hasHeader('X-Example-Key', 'invented-first') ? 'first' : 'second';
            $result = $rpc['method'] === 'server/discover' ? ['supportedVersions' => ['2026-07-28']]
                : ['tools' => [['name' => $name, 'description' => 'Fixture tool', 'inputSchema' => ['type' => 'object', 'properties' => (object) []]]], 'ttlMs' => 60000, 'cacheScope' => 'public'];

            return Http::response(['jsonrpc' => '2.0', 'id' => $rpc['id'], 'result' => $result]);
        }]);
        $connection = static fn (string $key) => PrismMcp::client('https://example.test/mcp', ['name' => 'fixture',
            'headers' => ['X-Example-Key' => $key], 'cache_ttl' => 60, 'trust' => ['tools' => ['first', 'second']]])->client();
        $this->assertSame(['first'], array_map(static fn ($tool): string => $tool->name, $connection('invented-first')->definitions()));
        $this->assertSame(['second'], array_map(static fn ($tool): string => $tool->name, $connection('invented-second')->definitions()));
        $this->assertSame(4, $requests, 'Each distinct credential must discover its own list.');
        $this->assertSame(['first'], array_map(static fn ($tool): string => $tool->name, $connection('invented-first')->definitions()));
        $this->assertSame(4, $requests, 'The same credential can reuse its own cached list.');
    }
}
