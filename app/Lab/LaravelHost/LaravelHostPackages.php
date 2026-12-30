<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use RuntimeException;

/**
 * The packages the `laravel-host` benchmarks certify, one test each (owner,
 * 2026-11-19, q_cd142dc2: so one package's defect never blocks another's
 * release), keyed by repo.
 *
 * None is a lab dependency and none is declared: what a run covers is derived
 * from what it LOADED (UsedPackages). `lab:install-candidate <repo> <sha>`
 * keeps the candidate's tree (App\Lab\Sidecar\SidecarCandidates), and each
 * package's host requires it through a Composer `path` repository
 * (SidecarHost::forLaravelHost):
 *
 * | repo | Composer name | reference | test | lane directory |
 * |---|---|---|---|---|
 * | fancy-seo | particle-academy/fancy-seo | fancy-seo-v1 | fancy-seo-host-v1 | lanes/laravel-host/fancy-seo |
 * | laravel-courses | particle-academy/laravel-courses | laravel-courses-v1 | laravel-courses-host-v1 | lanes/laravel-host/laravel-courses |
 * | fancy-mlm-php | particle-academy/fancy-mlm | fancy-mlm-v1 | fancy-mlm-host-v1 | lanes/laravel-host/fancy-mlm |
 * | fancy-x-files | particle-academy/fancy-x-files | fancy-x-files-v1 | fancy-x-files-host-v1 | lanes/laravel-host/fancy-x-files |
 * | fancy-live | particle-academy/fancy-live | fancy-live-v1 | fancy-live-host-v1 | lanes/laravel-host/fancy-live |
 *
 * Each lane directory holds the package's script (scenarios.json), its
 * in-process driver (drive.php), its client leg over HTTP (live.php) and the
 * host overlay (host/): the half a consumer writes, copied over the starter
 * kit, additive only, with one service provider registered.
 */
final class LaravelHostPackages
{
    /** @var array<string, array{ecosystem:string, name:string, reference:string, slug:string, lane:string, provider:string, checks:class-string}> */
    private const PACKAGES = [
        'teachers-aid' => ['ecosystem' => 'packagist', 'name' => TeachersAidChecks::NAME, 'reference' => TeachersAidChecks::REFERENCE, 'slug' => TeachersAidChecks::SLUG,
            'lane' => 'teachers-aid', 'provider' => 'App\Providers\LabTeachersAidProvider', 'checks' => TeachersAidChecks::class],
        'laravel-feature-management-system' => ['ecosystem' => 'packagist', 'name' => FmsHttpChecks::NAME, 'reference' => FmsHttpRunner::REFERENCE, 'slug' => FmsHttpRunner::SLUG,
            'lane' => 'laravel-fms', 'provider' => 'App\Providers\LabFmsProvider', 'checks' => FmsHttpChecks::class],
        'fancy-audit-log' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-audit-log', 'reference' => 'audit-log-v1', 'slug' => 'audit-log-host-v1',
            'lane' => 'audit-log', 'provider' => 'App\Providers\LabAuditLogProvider', 'checks' => AuditLogChecks::class],
        'fancy-seo' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-seo', 'reference' => 'fancy-seo-v1', 'slug' => 'fancy-seo-host-v1',
            'lane' => 'fancy-seo', 'provider' => 'App\Providers\LabSeoProvider', 'checks' => FancySeoChecks::class],
        'laravel-courses' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-courses', 'reference' => 'laravel-courses-v1', 'slug' => 'laravel-courses-host-v1',
            'lane' => 'laravel-courses', 'provider' => 'App\Providers\LabCoursesProvider', 'checks' => LaravelCoursesChecks::class],
        'fancy-mlm-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-mlm', 'reference' => 'fancy-mlm-v1', 'slug' => 'fancy-mlm-host-v1',
            'lane' => 'fancy-mlm', 'provider' => 'App\Providers\LabMlmProvider', 'checks' => FancyMlmChecks::class],
        'fancy-live' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-live', 'reference' => 'fancy-live-v1', 'slug' => 'fancy-live-host-v1',
            'lane' => 'fancy-live', 'provider' => 'App\Providers\LabLiveProvider', 'checks' => FancyLiveChecks::class],
        'fancy-x-files' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-x-files', 'reference' => 'fancy-x-files-v1', 'slug' => 'fancy-x-files-host-v1',
            'lane' => 'fancy-x-files', 'provider' => 'App\Providers\LabXFilesProvider', 'checks' => FancyXFilesChecks::class],
    ];

    /** @return array<string, array{ecosystem:string, name:string}> */
    public static function all(): array
    {
        return array_map(static fn (array $p): array => ['ecosystem' => $p['ecosystem'], 'name' => $p['name']], self::PACKAGES);
    }

    /** @return array{ecosystem:string, name:string}|null */
    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }

    /** @return array{ecosystem:string, name:string, reference:string, slug:string, lane:string, provider:string, checks:class-string} */
    public static function spec(string $repo): array
    {
        return self::PACKAGES[$repo] ?? throw new RuntimeException("{$repo} is not a laravel-host package.");
    }

    /** The repo a lane reference certifies, or null. */
    public static function forReference(?string $reference): ?string
    {
        foreach (self::PACKAGES as $repo => $p) {
            if ($p['reference'] === $reference) {
                return $repo;
            }
        }

        return null;
    }

    /** The repo a test slug certifies, or null. */
    public static function forSlug(?string $slug): ?string
    {
        foreach (self::PACKAGES as $repo => $p) {
            if ($p['slug'] === $slug) {
                return $repo;
            }
        }

        return null;
    }

    /** @return list<string> */
    public static function references(): array
    {
        return array_values(array_column(self::PACKAGES, 'reference'));
    }

    /** The package's lane directory, absolute. */
    public static function laneDir(string $repo): string
    {
        return base_path('lanes/laravel-host/'.self::spec($repo)['lane']);
    }

    /** Where this package's host is built: one root per package, so building one never evicts another's. */
    public static function root(string $repo): string
    {
        return rtrim((string) config('lab.laravel_host.root'), '/\\').'/'.self::spec($repo)['lane'];
    }
}
