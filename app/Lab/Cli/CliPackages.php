<?php

declare(strict_types=1);

namespace App\Lab\Cli;

/**
 * The package the `cli` benchmark's FIXTURE loads, keyed by repo.
 *
 * | repo | goes to |
 * |---|---|
 * | fancy-ui-cli | a tarball packed from the commit (published as `fancy-cli`, not the repo name), installed only into the fixture project |
 *
 * `target: fixture` keeps the lab's own node_modules untouched: an
 * `npm install --no-save` there prunes every other --no-save candidate. Nothing
 * here declares coverage: what a run covers is what it ran (CliRunner::credit).
 */
final class CliPackages
{
    /** @var array<string, array{ecosystem:string, name:string, target:string}> */
    private const PACKAGES = [
        'fancy-ui-cli' => ['ecosystem' => 'npm', 'name' => 'fancy-cli', 'target' => 'fixture'],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }
}
