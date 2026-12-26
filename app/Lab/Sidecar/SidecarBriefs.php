<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

use RuntimeException;

/** The `sidecar-auth` briefs (database/data/sidecar_briefs.php). */
final class SidecarBriefs
{
    /** @var list<array{slug:string, sidecar:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, sidecar:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/sidecar_briefs.php');
    }

    /** @return array{slug:string, sidecar:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No sidecar brief {$slug}.");
    }
}
