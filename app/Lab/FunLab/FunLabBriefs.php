<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

use RuntimeException;

/** The `fun-lab` benchmark's briefs (database/data/fun_lab_briefs.php). */
final class FunLabBriefs
{
    /** @var list<array<string, string>>|null */
    private static ?array $briefs = null;

    /** @return list<array<string, string>> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/fun_lab_briefs.php');
    }

    /** @return array<string, string> */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No fun-lab brief {$slug}.");
    }
}
