<?php

declare(strict_types=1);

namespace App\Lab\LanguageTwins;

use RuntimeException;

/**
 * The families the `language-twins` benchmark compares, and which package
 * speaks for each runtime.
 *
 * A TARGET is a package this benchmark is the lab suite of: its candidate is
 * required (`lab:install-candidate <repo> <sha>`), and SidecarCandidates keeps
 * it here. An ORIGINAL is the package a target was ported from. Another
 * benchmark already owns its candidate, so it runs at its newest release
 * unless that candidate is installed.
 *
 * | ecosystem | how a candidate is kept | loaded by |
 * |---|---|---|
 * | packagist | a source tree, required by path into the family's own Composer project (TwinHost) | drive.php |
 * | npm | a tarball packed from the commit, installed into the family's own Node project (TwinHost) | drive.mjs |
 * | pypi | a private venv holding the commit (SidecarCandidates) | drive.py |
 *
 * fancy-formula is one repo with two packages. Its candidate is the source tree
 * plus, from the same commit, the packed npm package (`npm` in its record).
 */
final class TwinPackages
{
    private const FAMILIES = [
        'x-files' => [
            'php' => ['repo' => 'fancy-x-files', 'name' => 'particle-academy/fancy-x-files', 'target' => false],
            'node' => ['repo' => 'fancy-x-files-js', 'name' => '@particle-academy/fancy-x-files', 'target' => true],
            'python' => ['repo' => 'fancy-x-files-py', 'name' => 'fancy-x-files', 'target' => true],
        ],
        'mlm' => [
            'php' => ['repo' => 'fancy-mlm-php', 'name' => 'particle-academy/fancy-mlm', 'target' => false],
            'node' => ['repo' => 'fancy-mlm-js', 'name' => '@particle-academy/fancy-mlm', 'target' => true],
            'python' => ['repo' => 'fancy-mlm-py', 'name' => 'fancy-mlm', 'target' => true],
        ],
        'seo' => [
            'php' => ['repo' => 'fancy-seo', 'name' => 'particle-academy/fancy-seo', 'target' => false],
            'node' => ['repo' => 'fancy-seo-js', 'name' => '@particle-academy/fancy-seo', 'target' => true],
        ],
        'git' => [
            'php' => ['repo' => 'fancy-git-php', 'name' => 'particle-academy/fancy-git', 'target' => false],
            'node' => ['repo' => 'fancy-git-js', 'name' => '@particle-academy/fancy-git', 'target' => false],
            'python' => ['repo' => 'fancy-git-py', 'name' => 'fancy-git-core', 'target' => true],
        ],
        'git-github' => [
            'php' => ['repo' => 'fancy-git-github-php', 'name' => 'particle-academy/fancy-git-github', 'target' => false],
            'node' => ['repo' => 'fancy-git-github-js', 'name' => '@particle-academy/fancy-git-github', 'target' => false],
            'python' => ['repo' => 'fancy-git-github-py', 'name' => 'fancy-git-github', 'target' => true],
        ],
        'git-gitlab' => [
            'php' => ['repo' => 'fancy-git-gitlab-php', 'name' => 'particle-academy/fancy-git-gitlab', 'target' => false],
            'node' => ['repo' => 'fancy-git-gitlab-js', 'name' => '@particle-academy/fancy-git-gitlab', 'target' => false],
            'python' => ['repo' => 'fancy-git-gitlab-py', 'name' => 'fancy-git-gitlab', 'target' => true],
        ],
        'git-bitbucket' => [
            'php' => ['repo' => 'fancy-git-bitbucket-php', 'name' => 'particle-academy/fancy-git-bitbucket', 'target' => false],
            'node' => ['repo' => 'fancy-git-bitbucket-js', 'name' => '@particle-academy/fancy-git-bitbucket', 'target' => false],
            'python' => ['repo' => 'fancy-git-bitbucket-py', 'name' => 'fancy-git-bitbucket', 'target' => true],
        ],
        'formula' => [
            'php' => ['repo' => 'fancy-formula', 'name' => 'particle-academy/fancy-formula', 'target' => true],
            'node' => ['repo' => 'fancy-formula', 'name' => '@particle-academy/fancy-formula', 'target' => true],
        ],
    ];

    /** The framework an original integrates with, which its Composer project needs to boot. */
    public const HOST_REQUIRE = ['seo' => ['laravel/framework:^13.0']];

    /** The families that talk to a Git host, and which of the fake hosts (TwinGitHost) each one is given. */
    public const GIT_HOSTS = ['git-github' => 'github', 'git-gitlab' => 'gitlab', 'git-bitbucket' => 'bitbucket'];

    /**
     * The family whose package each of these builds on. Its code runs in every
     * case here too, so its candidate, when one is installed, is installed
     * beside the adapter; otherwise the adapter resolves the newest release.
     */
    private const CORES = ['git-github' => 'git', 'git-gitlab' => 'git', 'git-bitbucket' => 'git'];

    /**
     * The kit's own packages a Python candidate depends on, installed at their
     * newest release beside it: its environment starts from the lanes' one,
     * which holds the lanes' dependencies and not these.
     */
    private const REQUIRES = ['fancy-git-github-py' => ['fancy-git-core'], 'fancy-git-gitlab-py' => ['fancy-git-core'], 'fancy-git-bitbucket-py' => ['fancy-git-core']];

    private const ECOSYSTEMS = ['php' => 'packagist', 'node' => 'npm', 'python' => 'pypi'];

    /** @return list<string> */
    public static function families(): array
    {
        return array_keys(self::FAMILIES);
    }

    public static function assertFamily(string $family): string
    {
        return isset(self::FAMILIES[$family]) ? $family : throw new RuntimeException("No language-twins family {$family}.");
    }

    /** @return array<string, array{repo:string, name:string, target:bool}> the packages of a family, by runtime */
    public static function legs(string $family): array
    {
        return self::FAMILIES[self::assertFamily($family)];
    }

    /** @return list<string> the repos whose candidate a family's test needs */
    public static function targets(string $family): array
    {
        return array_values(array_unique(array_column(array_filter(self::legs($family), static fn (array $leg): bool => $leg['target']), 'repo')));
    }

    /** @return list<string> every repo a family's test runs */
    public static function repos(string $family): array
    {
        return array_values(array_unique(array_column(self::legs($family), 'repo')));
    }

    /**
     * Where a target's candidate goes, or null for a repo this benchmark does
     * not own (an original included).
     *
     * @return array{ecosystem:string, name:string, target:string, runtime:string, family:string, companion_npm?:string, requires?:list<string>}|null
     */
    public static function find(string $repo): ?array
    {
        foreach (self::FAMILIES as $family => $legs) {
            $own = array_filter($legs, static fn (array $leg): bool => $leg['target'] && $leg['repo'] === $repo);
            if ($own === []) {
                continue;
            }
            $runtime = array_key_first($own);

            return ['ecosystem' => self::ECOSYSTEMS[$runtime], 'name' => $own[$runtime]['name'], 'runtime' => $runtime, 'family' => $family,
                'target' => ['php' => 'host', 'node' => 'fixture', 'python' => 'venv'][$runtime]]
                + ($runtime === 'php' && isset($own['node']) ? ['companion_npm' => $own['node']['name']] : [])
                + (isset(self::REQUIRES[$repo]) ? ['requires' => self::REQUIRES[$repo]] : []);
        }

        return null;
    }

    /** @return array<string, array<string,mixed>> every target, by repo */
    public static function all(): array
    {
        $out = [];
        foreach (self::families() as $family) {
            foreach (self::targets($family) as $repo) {
                $out[$repo] = self::find($repo);
            }
        }

        return $out;
    }

    /**
     * The candidate record one runtime of a family runs, or null when none is
     * installed in a shape that runtime can use.
     *
     * @param  array<string, array<string,mixed>>  $state  CandidateInstaller::state()
     * @return array{repo:string, name:string, commit:string, version:?string, entry:array<string,mixed>, path?:string, tarball?:string, integrity?:string}|null
     */
    public static function candidate(string $family, string $runtime, array $state): ?array
    {
        $leg = self::legs($family)[$runtime] ?? throw new RuntimeException("The {$family} family has no {$runtime} package.");
        $entry = $state[$leg['repo']] ?? null;
        if (! is_array($entry) || ! is_string($entry['commit'] ?? null)) {
            return null;
        }
        $kind = $entry['kind'] ?? null;
        $base = ['repo' => $leg['repo'], 'name' => $leg['name'], 'commit' => strtolower($entry['commit']), 'entry' => $entry];
        if ($runtime === 'node') {
            $pack = $kind === 'fixture-tarball' ? $entry : ($kind === 'host-path' ? ($entry['npm'] ?? null) : null);

            return is_array($pack) && ($pack['name'] ?? null) === $leg['name'] && is_string($pack['tarball'] ?? null) && is_string($pack['integrity'] ?? null)
                ? $base + ['version' => is_string($pack['version'] ?? null) ? $pack['version'] : null, 'tarball' => $pack['tarball'], 'integrity' => $pack['integrity']]
                : null;
        }

        return $kind === ($runtime === 'php' ? 'host-path' : 'isolated-python') && ($entry['name'] ?? null) === $leg['name'] && is_string($entry['path'] ?? null)
            ? $base + ['version' => is_string($entry['version'] ?? null) ? $entry['version'] : null, 'path' => $entry['path']]
            : null;
    }

    /**
     * The candidate of the package a PHP or Node project's own one builds on,
     * or null when the family has none or no candidate of it is installed.
     *
     * @param  array<string, array<string,mixed>>  $state  CandidateInstaller::state()
     * @return array{repo:string, name:string, commit:string, version:?string, entry:array<string,mixed>, path?:string, tarball?:string, integrity?:string}|null
     */
    public static function core(string $family, string $runtime, array $state): ?array
    {
        $core = self::CORES[self::assertFamily($family)] ?? null;

        return $core === null || $runtime === 'python' ? null : self::candidate($core, $runtime, $state);
    }

    /**
     * A target counts as installed only when every runtime it speaks for has its candidate.
     *
     * @param  array<string, array<string,mixed>>  $state
     */
    public static function installed(string $family, string $repo, array $state): bool
    {
        foreach (self::legs($family) as $runtime => $leg) {
            if ($leg['repo'] === $repo && self::candidate($family, $runtime, $state) === null) {
                return false;
            }
        }

        return true;
    }
}
