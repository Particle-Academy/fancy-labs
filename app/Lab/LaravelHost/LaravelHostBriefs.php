<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use RuntimeException;

/** The `laravel-host` briefs (database/data/laravel_host_briefs.php), one per package. */
final class LaravelHostBriefs
{
    /** @var list<array{slug:string, repo:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, repo:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/laravel_host_briefs.php');
    }

    /** @return array{slug:string, repo:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No laravel-host brief {$slug}.");
    }
}
