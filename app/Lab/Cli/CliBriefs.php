<?php

declare(strict_types=1);

namespace App\Lab\Cli;

use RuntimeException;

/** The `cli` briefs (database/data/cli_briefs.php). */
final class CliBriefs
{
    /** @var list<array{slug:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/cli_briefs.php');
    }

    /** @return array{slug:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No cli brief {$slug}.");
    }
}
