<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

use RuntimeException;

/**
 * The benchmark's scenarios (lanes/http-guard/scenarios.json): fancy-conformance
 * `http/request-guards` rows, sent over a socket to both hosts, each with the
 * envelope the spec says comes back and what the normaliser makes of it.
 * Committed, read by the runner and by both hosts; never written by a run.
 */
final class HttpGuardScenarios
{
    /** @var array<string,mixed>|null */
    private static ?array $doc = null;

    public static function path(): string
    {
        return base_path('lanes/http-guard/scenarios.json');
    }

    /** @return array<string,mixed> */
    public static function load(): array
    {
        if (self::$doc === null) {
            $doc = json_decode((string) @file_get_contents(self::path()), true);
            if (! is_array($doc) || ! is_array($doc['scenarios'] ?? null)) {
                throw new RuntimeException('lanes/http-guard/scenarios.json is missing or not a scenario list.');
            }
            self::$doc = $doc;
        }

        return self::$doc;
    }

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        return array_values(self::load()['scenarios']);
    }

    /** The request body a scenario sends, as bytes. */
    public static function body(array $scenario): string
    {
        $body = $scenario['body'] ?? '';
        if (is_string($body)) {
            return $body;
        }
        if (is_array($body) && is_string($body['hex'] ?? null)) {
            return (string) hex2bin($body['hex']);
        }
        if (is_array($body) && is_string($body['repeat'] ?? null)) {
            return str_repeat($body['repeat'], (int) ($body['count'] ?? 0));
        }

        throw new RuntimeException("Scenario {$scenario['id']} has a body the lab cannot send.");
    }

    /** The request-id header a scenario's profile answers with (lowercase). */
    public static function requestIdHeader(array $scenario): string
    {
        $profile = self::load()['profiles'][$scenario['profile']] ?? [];

        return strtolower((string) ($profile['requestIdHeader'] ?? 'x-request-id'));
    }
}
