<?php

declare(strict_types=1);

namespace App\Lab\FunLab;

/**
 * The packages the `fun-lab` benchmark loads, and where each goes. The same
 * season is played through all three; each is credited at its own commit.
 *
 * - `laravel-fun-lab` goes into the benchmark's own Laravel host (the starter
 *   kit with the candidate on a path repository), never into the lab itself:
 *   the lab does not use gamification, so a candidate there would measure
 *   nothing and could break the lab.
 * - `fancy-fun-lab-js` is packed from its commit and installed into the
 *   benchmark's own Node fixture (App\Lab\FunLab\FunLabFixture), never into
 *   the lab's node_modules.
 * - `fancy-fun-lab-py` is pip-installed from its commit into the lab's lanes
 *   venv, which records the commit (PEP 610), as the other Python twins are.
 */
final class FunLabPackages
{
    private const PACKAGES = [
        'laravel-fun-lab' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-fun-lab', 'target' => 'host', 'runtime' => 'php'],
        'fancy-fun-lab-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-fun-lab', 'target' => 'fixture', 'runtime' => 'node'],
        'fancy-fun-lab-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-fun-lab', 'target' => 'venv', 'runtime' => 'python'],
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
        return self::where('host');
    }

    /** @return list<string> */
    public static function fixtureRepos(): array
    {
        return self::where('fixture');
    }

    /** @return list<string> */
    public static function venvRepos(): array
    {
        return self::where('venv');
    }

    /** @return list<string> */
    private static function where(string $target): array
    {
        return array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === $target));
    }
}
