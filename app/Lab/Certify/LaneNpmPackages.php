<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/** Node writers and engines use retained builds rather than swapping shared git installs. */
final class LaneNpmPackages
{
    public static function find(string $repo): ?array
    {
        $package = CertifiedPackages::find($repo);

        return ($package['ecosystem'] ?? null) === 'npm' && in_array($package['lab'] ?? null, ['documents', 'flow'], true) ? $package : null;
    }

    public static function repoForKind(string $kind): ?string
    {
        foreach (CertifiedPackages::all() as $repo => $package) {
            if (self::find($repo) !== null && ($package['kind'] ?? null) === $kind) {
                return $repo;
            }
        }

        return null;
    }

    public static function candidateRoot(): string
    {
        return rtrim((string) config('lab.lanes.npm_candidates', storage_path('app/lanes/npm-candidates')), '/\\');
    }
}
