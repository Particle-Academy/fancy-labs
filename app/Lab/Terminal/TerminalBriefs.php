<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

use RuntimeException;

final class TerminalBriefs
{
    public static function all(): array
    {
        return require database_path('data/terminal_briefs.php');
    }

    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException('Unknown terminal consumer brief '.$slug.'.');
    }
}
