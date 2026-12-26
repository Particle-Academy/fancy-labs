<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use RuntimeException;

final class ScreensBriefs
{
    public const SLUG = 'screens-consumer-v1';

    public static function all(): array
    {
        return require database_path('data/screens_briefs.php');
    }

    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException('No screens consumer brief '.$slug.'.');
    }
}
