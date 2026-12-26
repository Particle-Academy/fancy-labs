<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

use RuntimeException;

/**
 * The `cowork` briefs: database/data/cowork_briefs.php (seeded approved by
 * migration 2026_11_14_000100), database/data/cowork_node_briefs.php and
 * database/data/cowork_python_briefs.php (the Node and Python legs, drafted and
 * left for a person to approve: kept out of all() so that migration never
 * approves them).
 */
final class CoworkBriefs
{
    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $node = null;

    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $python = null;

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/cowork_briefs.php');
    }

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> the Node leg */
    public static function node(): array
    {
        return self::$node ??= require database_path('data/cowork_node_briefs.php');
    }

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> the Python leg */
    public static function python(): array
    {
        return self::$python ??= require database_path('data/cowork_python_briefs.php');
    }

    /** @return array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach ([...self::all(), ...self::node(), ...self::python()] as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No cowork brief {$slug}.");
    }
}
