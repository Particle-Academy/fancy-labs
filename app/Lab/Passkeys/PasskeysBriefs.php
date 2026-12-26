<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

use RuntimeException;

/**
 * The `passkeys` briefs: database/data/passkeys_briefs.php (seeded approved by
 * migration 2026_11_13_001000) and database/data/passkeys_python_briefs.php (the
 * Python leg, drafted and left for a person to approve: kept out of all() so that
 * migration never approves it).
 */
final class PasskeysBriefs
{
    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @var list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $python = null;

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/passkeys_briefs.php');
    }

    /** @return list<array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string}> the Python leg */
    public static function python(): array
    {
        return self::$python ??= require database_path('data/passkeys_python_briefs.php');
    }

    /** @return array{slug:string, backend:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach ([...self::all(), ...self::python()] as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No passkeys brief {$slug}.");
    }
}
