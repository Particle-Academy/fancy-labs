<?php

declare(strict_types=1);

namespace App\Lab\LaravelJobs;

/**
 * The packages the `laravel-jobs` benchmark's FIXTURES load, keyed by repo.
 *
 * None is a lab dependency and none is declared: what a run covers is derived
 * from what it LOADED (UsedPackages). This map only says where
 * `lab:install-candidate <repo> <sha>` puts each one (App\Lab\Sidecar\SidecarCandidates):
 *
 * | repo | goes to | loaded by |
 * |---|---|---|
 * | laravel-jobs | a source tree the Laravel host requires through a Composer path repository (SidecarHost::forLaravelJobs) | lanes/laravel-jobs/drive.php, and the host serving lanes/laravel-jobs/drive.mjs |
 * | job-board | a tarball packed from the commit, installed into a retained private runtime with its peers, never the lab's node_modules | lanes/laravel-jobs/drive.mjs |
 */
final class LaravelJobsPackages
{
    /** @var array<string, array{ecosystem:string, name:string}> */
    private const PACKAGES = [
        'laravel-jobs' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/laravel-jobs'],
        'job-board' => ['ecosystem' => 'npm', 'name' => '@particle-academy/job-board'],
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
