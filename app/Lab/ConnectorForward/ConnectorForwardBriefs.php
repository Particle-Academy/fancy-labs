<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

use RuntimeException;

/** The `connector-forward` briefs (database/data/connector_forward_briefs.php). */
final class ConnectorForwardBriefs
{
    /** @var list<array{slug:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/connector_forward_briefs.php');
    }

    /** @return array{slug:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No connector-forward brief {$slug}.");
    }
}
