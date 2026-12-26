<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Closure;
use FancyLive\Config;
use Throwable;

/** Resolve injected credentials in memory; an incomplete pair is never live. */
final class SiteLiveConfiguration
{
    public static function fromEnvironment(?Closure $read = null): array
    {
        $read ??= static fn (string $name): mixed => env($name);
        $disabled = ['endpoint' => null, 'app_id' => null, 'key' => null, 'secret' => null,
            'timeout' => 3.0, 'socket_url' => null, 'enabled' => false];
        $scheme = $read('GENIE_WS_SCHEME');
        $host = $read('GENIE_WS_HOST');
        $port = $read('GENIE_WS_PORT');
        $origin = in_array($scheme, ['http', 'https'], true) && is_string($host) && $host !== ''
            && (is_int($port) || (is_string($port) && ctype_digit($port))) && (int) $port > 0 && (int) $port <= 65535
            ? $scheme.'://'.$host.':'.$port : null;
        $endpoint = $read('FANCY_LIVE_HTTP_URL') ?? $origin;
        $appId = $read('FANCY_LIVE_APP_ID') ?? $read('GENIE_WS_APP_ID');
        $key = $read('FANCY_LIVE_APP_KEY') ?? $read('GENIE_WS_APP_KEY');
        $secret = $read('FANCY_LIVE_APP_SECRET') ?? $read('GENIE_WS_APP_SECRET');
        if (is_int($appId)) {
            $appId = (string) $appId;
        }
        if (! is_string($endpoint) || ! is_string($appId) || ! is_string($key) || ! is_string($secret)) {
            return $disabled;
        }
        try {
            $driver = new Config($endpoint, $appId, $key, $secret);
        } catch (Throwable) {
            return $disabled;
        }
        $socket = $read('FANCY_LIVE_WS_URL') ?? ($origin === null ? null : ($scheme === 'https' ? 'wss' : 'ws').'://'.$host.':'.$port.'/app/'.$key);
        $parts = is_string($socket) ? parse_url($socket) : false;
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['ws', 'wss'], true) || empty($parts['host'])
            || array_intersect(array_keys($parts), ['user', 'pass', 'query', 'fragment']) !== [] || preg_match('/[\x00-\x20\x7f]/', $socket) === 1) {
            return $disabled;
        }

        return ['endpoint' => $driver->endpoint, 'app_id' => $appId, 'key' => $key, 'secret' => $secret, 'timeout' => 3.0,
            'socket_url' => $socket, 'enabled' => filter_var($read('FLABS_SITE_LIVE_ENABLED'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true];
    }
}
