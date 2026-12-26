<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

/**
 * The packages the `sidecar-auth` benchmark's FIXTURES install, keyed by repo.
 *
 * They are not lab dependencies and are not in CertifiedPackages: nothing is
 * declared. What a run covers is derived from what it loaded (UsedPackages).
 * This map only says where `lab:install-candidate <repo> <sha>` puts each one:
 *
 * | repo | goes to |
 * |---|---|
 * | fancy-service-token | a source tree the sidecar HOST requires through a Composer path repository (SidecarHost) |
 * | fancy-service-token-py | the lanes virtualenv, from git (PEP 610 records the commit) |
 * | fancy-service-token-js | the lab's node_modules, as a tarball packed from the commit, without touching package.json |
 */
final class SidecarPackages
{
    /** @var array<string, array{ecosystem:string, name:string}> */
    private const PACKAGES = [
        'fancy-service-token' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-service-token'],
        'fancy-service-token-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-service-token'],
        'fancy-service-token-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-service-token'],
    ];

    /** @return array<string, array{ecosystem:string, name:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /** The repo of a package name in an ecosystem, or null. */
    public static function repoOf(string $name, string $ecosystem): ?string
    {
        foreach (self::PACKAGES as $repo => $p) {
            if ($p['ecosystem'] === $ecosystem && strtolower($p['name']) === strtolower($name)) {
                return $repo;
            }
        }

        return null;
    }
}
