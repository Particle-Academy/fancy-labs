<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

/**
 * The packages the `http-guard` benchmark's FIXTURES load, keyed by repo.
 *
 * None is a lab dependency and none is declared: what a run covers is derived
 * from what it LOADED (UsedPackages). This map only says where
 * `lab:install-candidate <repo> <sha>` puts each one (App\Lab\Sidecar\SidecarCandidates):
 *
 * | repo | goes to | loaded by |
 * |---|---|---|
 * | fancy-http-guard | a source tree the Laravel host requires through a Composer path repository (SidecarHost::forHttpGuard) | lanes/http-guard/laravel-host.php |
 * | fancy-http-guard-py | the lanes virtualenv, from git (PEP 610 records the commit) | lanes/http-guard/python/host.py |
 * | fancy-http-errors | the lab's node_modules, as a tarball packed from the commit, without touching package.json | lanes/http-guard/normalise.mjs |
 */
final class HttpGuardPackages
{
    /** @var array<string, array{ecosystem:string, name:string}> */
    private const PACKAGES = [
        'fancy-http-guard' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-http-guard'],
        'fancy-http-guard-py' => ['ecosystem' => 'pypi', 'name' => 'fancy-http-guard'],
        'fancy-http-errors' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-http-errors'],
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
}
