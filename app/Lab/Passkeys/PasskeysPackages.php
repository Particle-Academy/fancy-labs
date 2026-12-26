<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

/**
 * The packages the `passkeys` benchmark's FIXTURES load, keyed by repo.
 *
 * None is a lab dependency, and nothing is declared: what a run covers is
 * derived from what it loaded (UsedPackages). This map only says where
 * `lab:install-candidate <repo> <sha>` puts each one:
 *
 * | repo | goes to |
 * |---|---|
 * | fancy-passkeys-php | a source tree the Laravel HOST requires through a Composer path repository |
 * | fancy-passkeys-js | a tarball packed from the commit, installed only into the fixture project (never the lab's node_modules) |
 * | fancy-passkeys-ui | the same, for the browser app |
 * | fancy-passkeys-py | a virtualenv of its own, which the Python host runs from |
 *
 * `target: fixture` is what keeps the lab's own node_modules untouched: an
 * `npm install --no-save` there prunes every other --no-save candidate.
 */
final class PasskeysPackages
{
    /** @var array<string, array{ecosystem:string, name:string, target:string}> */
    private const PACKAGES = [
        'fancy-passkeys-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-passkeys', 'target' => 'host'],
        'fancy-passkeys-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-passkeys', 'target' => 'fixture'],
        'fancy-passkeys-ui' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-passkeys-ui', 'target' => 'fixture'],
        'fancy-passkeys-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-passkeys', 'target' => 'venv'],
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
