<?php

declare(strict_types=1);

namespace App\Lab\Map;

/**
 * The package the `map` benchmark certifies, and what its consumer installs.
 *
 * `fancy-map` is packed from its commit and installed into the benchmark's own
 * fixture project (App\Lab\Map\MapFixture), never into the lab's node_modules.
 *
 * Leaflet is the engine that project adds, as the package's README tells a
 * consumer to. The owner approved it for lab tests only, until our own map
 * engine exists (2026-12-23, q_1433774f-9580-4e6e-8465-1c8ffa2644f6). It must
 * not return to the generated lab sites.
 */
final class MapPackages
{
    public const REPO = 'fancy-map';

    public const NAME = '@particle-academy/fancy-map';

    public const ENGINE = ['leaflet' => '^1.9.4'];

    /** @return array<string, array{ecosystem:string, name:string, target:string, runtime:string}> */
    public static function all(): array
    {
        return [self::REPO => ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node']];
    }

    /** @return array{ecosystem:string, name:string, target:string, runtime:string}|null */
    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }
}
