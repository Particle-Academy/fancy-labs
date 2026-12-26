<?php

declare(strict_types=1);

namespace App\Lab\Pixel;

/**
 * The packages the `pixel` benchmark loads, and where each goes.
 *
 * - `fancy-pixel` is packed from its commit and installed into the
 *   benchmark's own fixture project (App\Lab\Pixel\PixelFixture), never into
 *   the lab's node_modules. The browser loads its global build exactly as a
 *   consumer's `<script>` tag does. It bundles fancy-heuristics-js, the
 *   collector; that is credited from browser coverage, not installed apart.
 * - `fancy-heuristics` is kept as a tree at its commit and required from a path
 *   repository into the benchmark's own Composer host
 *   (App\Lab\Pixel\PixelHost), never into the lab. Its HeuristicsPixelDetector
 *   is what a host uses to verify a site still carries the badge.
 */
final class PixelPackages
{
    private const PACKAGES = [
        'fancy-pixel' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-pixel', 'target' => 'fixture', 'runtime' => 'node'],
        'fancy-heuristics' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-heuristics', 'target' => 'host', 'runtime' => 'php'],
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
