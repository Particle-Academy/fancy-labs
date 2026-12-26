<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use RuntimeException;

/** The `language-twins` briefs (database/data/language_twins_briefs.php), one test per family. */
final class TwinBriefs
{
    /** @return list<array{slug:string, family:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return require database_path('data/language_twins_briefs.php');
    }

    /** @return array{slug:string, family:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No language-twins brief {$slug}.");
    }
}
