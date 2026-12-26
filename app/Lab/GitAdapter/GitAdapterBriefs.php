<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use RuntimeException;

/** The `git-adapter` briefs (database/data/git_adapter_briefs.php), one per provider. */
final class GitAdapterBriefs
{
    /** @var list<array{slug:string, provider:string, title:string, brief:string, structural:string, semantic:string}>|null */
    private static ?array $briefs = null;

    /** @return list<array{slug:string, provider:string, title:string, brief:string, structural:string, semantic:string}> */
    public static function all(): array
    {
        return self::$briefs ??= require database_path('data/git_adapter_briefs.php');
    }

    /** @return array{slug:string, provider:string, title:string, brief:string, structural:string, semantic:string} */
    public static function find(string $slug): array
    {
        foreach (self::all() as $brief) {
            if ($brief['slug'] === $slug) {
                return $brief;
            }
        }

        throw new RuntimeException("No git-adapter brief {$slug}.");
    }
}
