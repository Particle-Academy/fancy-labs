<?php

declare(strict_types=1);

namespace App\Lab\Sign;

/**
 * The packages the `sign` benchmark loads, and where each goes.
 *
 * - `fancy-sign-php` and `fine-print` go into the benchmark's own Laravel host
 *   (the starter kit with both candidates on path repositories), never into the
 *   lab itself. fine-print is a candidate too because fancy-sign needs its
 *   signing fields and incremental updates (0.8.0), so a run measures the two
 *   together, at the commits it loaded.
 * - `fancy-sign-ui` is packed from its commit and installed into the
 *   benchmark's own browser fixture (App\Lab\Sign\SignFixture), never into the
 *   lab's node_modules.
 */
final class SignPackages
{
    private const PACKAGES = [
        'fancy-sign-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-sign', 'target' => 'host', 'runtime' => 'php'],
        'fine-print' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fine-print', 'target' => 'host', 'runtime' => 'php'],
        'fancy-sign-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-sign-ui', 'target' => 'fixture', 'runtime' => 'node'],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string, runtime:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string, runtime:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /** @return list<string> */
    public static function hostRepos(): array
    {
        return array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === 'host'));
    }
}
