<?php

declare(strict_types=1);

namespace App\Lab\Graph;

use RuntimeException;

/** The `graph` benchmark's briefs (database/data/graph_briefs.php). */
final class GraphBriefs
{
    /** @var list<array<string, string>>|null */
    private static ?array $briefs = null;

    /** @return list<array<string, string>> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/graph_briefs.php');
    }

    /** @return array<string, string> */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No graph brief {$slug}.");
    }
}
