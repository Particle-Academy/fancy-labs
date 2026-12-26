<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

use RuntimeException;

/**
 * The benchmark's scenarios (lanes/connector-forward/scenarios.json): each
 * inbound message the Inbox hosts receive (a corpus `.eml`, or the text and
 * html parts a provider read returns), the verified envelope sender it arrives
 * from, and what the host must record. Committed, read by the runner and both
 * drivers; never written by a run.
 */
final class ConnectorForwardScenarios
{
    public const CURRENT = 1;

    /** @var array<string,mixed>|null */
    private static ?array $doc = null;

    public static function path(): string
    {
        return base_path('lanes/connector-forward/scenarios.json');
    }

    /** The committed corpus the `eml` inputs name (lanes/connector-forward/corpus). */
    public static function corpus(): string
    {
        return base_path('lanes/connector-forward/corpus');
    }

    /** @return array<string,mixed> */
    public static function load(): array
    {
        if (self::$doc === null) {
            $doc = json_decode((string) @file_get_contents(self::path()), true);
            if (! is_array($doc) || ($doc['version'] ?? null) !== self::CURRENT || ! is_array($doc['scenarios'] ?? null) || ! is_array($doc['known_users'] ?? null)) {
                throw new RuntimeException('The connector-forward scenarios are missing or not their declared document.');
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
}
