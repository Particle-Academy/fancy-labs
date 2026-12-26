<?php

declare(strict_types=1);

namespace App\Lab\Map;

use RuntimeException;

/** The `map` benchmark's briefs (database/data/map_briefs.php). */
final class MapBriefs
{
    public const SLUG = 'map-consumer-v1';

    /** @return list<array<string, string>> */
    public static function all(): array
    {
        return require database_path('data/map_briefs.php');
    }

    /** @return array<string, string> */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No map brief {$slug}.");
    }
}
