<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteLiveConfiguration;
use Illuminate\Foundation\Console\ServeCommand;
use Tests\TestCase;

final class SiteLiveConfigurationTest extends TestCase
{
    public function test_the_development_server_passes_live_environment_to_its_http_child(): void
    {
        $server = new class extends ServeCommand
        {
            public function passes(string $name): bool
            {
                return $this->shouldPassThroughEnvironmentVariable($name);
            }
        };
        foreach (['GENIE_WS_APP_ID', 'GENIE_WS_APP_KEY', 'GENIE_WS_APP_SECRET', 'GENIE_WS_HOST', 'GENIE_WS_PORT', 'GENIE_WS_SCHEME',
            'FANCY_LIVE_HTTP_URL', 'FANCY_LIVE_APP_ID', 'FANCY_LIVE_APP_KEY', 'FANCY_LIVE_APP_SECRET', 'FANCY_LIVE_WS_URL', 'FLABS_SITE_LIVE_ENABLED'] as $name) {
            $this->assertTrue($server->passes($name), $name.' must survive the server process boundary');
        }
    }

    private function managed(): array
    {
        return ['GENIE_WS_SCHEME' => 'https', 'GENIE_WS_HOST' => 'websockets.example', 'GENIE_WS_PORT' => '443',
            'GENIE_WS_APP_ID' => 'managed-app', 'GENIE_WS_APP_KEY' => 'managed-key', 'GENIE_WS_APP_SECRET' => 'synthetic-managed-secret',
            'FLABS_SITE_LIVE_ENABLED' => true];
    }

    private function resolve(array $values): array
    {
        return SiteLiveConfiguration::fromEnvironment(static fn (string $name): mixed => $values[$name] ?? null);
    }

    public function test_complete_managed_environment_supplies_http_and_public_socket_configuration(): void
    {
        $config = $this->resolve($this->managed());
        $this->assertTrue($config['enabled']);
        $this->assertSame('https://websockets.example:443', $config['endpoint']);
        $this->assertSame('managed-app', $config['app_id']);
        $this->assertSame('managed-key', $config['key']);
        $this->assertSame('synthetic-managed-secret', $config['secret']);
        $this->assertSame('wss://websockets.example:443/app/managed-key', $config['socket_url']);
    }

    public function test_explicit_variables_override_every_managed_value(): void
    {
        $config = $this->resolve([...$this->managed(), 'FANCY_LIVE_HTTP_URL' => 'https://explicit.example:8443',
            'FANCY_LIVE_APP_ID' => 'explicit-app', 'FANCY_LIVE_APP_KEY' => 'explicit-key', 'FANCY_LIVE_APP_SECRET' => 'synthetic-explicit-secret',
            'FANCY_LIVE_WS_URL' => 'wss://explicit.example:8443/app/explicit-key']);
        $this->assertTrue($config['enabled']);
        $this->assertSame('https://explicit.example:8443', $config['endpoint']);
        $this->assertSame('explicit-app', $config['app_id']);
        $this->assertSame('explicit-key', $config['key']);
        $this->assertSame('synthetic-explicit-secret', $config['secret']);
        $this->assertSame('wss://explicit.example:8443/app/explicit-key', $config['socket_url']);
    }

    public function test_http_managed_engine_uses_ws_and_the_effective_public_key(): void
    {
        $config = $this->resolve([...$this->managed(), 'GENIE_WS_SCHEME' => 'http', 'GENIE_WS_PORT' => 6001, 'FANCY_LIVE_APP_KEY' => 'overridden-key']);
        $this->assertTrue($config['enabled']);
        $this->assertSame('http://websockets.example:6001', $config['endpoint']);
        $this->assertSame('ws://websockets.example:6001/app/overridden-key', $config['socket_url']);
    }

    public function test_missing_or_invalid_pieces_never_leave_a_half_configuration_enabled(): void
    {
        foreach ([['GENIE_WS_APP_SECRET' => null], ['GENIE_WS_PORT' => null], ['GENIE_WS_HOST' => null], ['GENIE_WS_SCHEME' => 'ftp'],
            ['FANCY_LIVE_APP_SECRET' => ''], ['FANCY_LIVE_HTTP_URL' => 'https://user:password@socket.example'],
            ['FANCY_LIVE_WS_URL' => 'https://wrong-scheme.example']] as $change) {
            $config = $this->resolve([...$this->managed(), ...$change]);
            $this->assertFalse($config['enabled']);
            foreach (['endpoint', 'app_id', 'key', 'secret', 'socket_url'] as $key) {
                $this->assertNull($config[$key], $key.' must not retain partial configuration');
            }
        }
    }

    public function test_complete_credentials_do_not_enable_live_without_the_explicit_switch(): void
    {
        foreach ([null, false, 'false', 'invalid'] as $switch) {
            $config = $this->resolve([...$this->managed(), 'FLABS_SITE_LIVE_ENABLED' => $switch]);
            $this->assertFalse($config['enabled']);
        }
    }

    public function test_explicit_configuration_also_works_without_a_managed_engine(): void
    {
        $config = $this->resolve(['FLABS_SITE_LIVE_ENABLED' => true, 'FANCY_LIVE_HTTP_URL' => 'https://explicit.example',
            'FANCY_LIVE_APP_ID' => 'explicit-app', 'FANCY_LIVE_APP_KEY' => 'explicit-key', 'FANCY_LIVE_APP_SECRET' => 'synthetic-secret',
            'FANCY_LIVE_WS_URL' => 'wss://explicit.example/app/explicit-key']);
        $this->assertTrue($config['enabled']);
    }
}
