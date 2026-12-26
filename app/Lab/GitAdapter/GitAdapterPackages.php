<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

/**
 * The packages the `git-adapter` benchmark loads, keyed by repo, and where
 * `lab:install-candidate <repo> <sha>` puts each (App\Lab\Sidecar\SidecarCandidates).
 *
 * None is a lab dependency and none is declared: what a run covers is derived
 * from what it LOADED (UsedPackages).
 *
 * | repo | goes to | loaded by |
 * |---|---|---|
 * | fancy-git-{github,gitlab,bitbucket}-php | a source tree the provider's own Composer host requires through a path repository (GitAdapterHost) | lanes/git-adapter/drive.php |
 * | fancy-git-{github,gitlab,bitbucket}-js | a tarball packed from the commit, installed into the provider's own Node fixture (GitAdapterFixture), never the lab's node_modules | lanes/git-adapter/drive.mjs |
 * | fancy-git-php, fancy-git-js | the core contracts, the same way, when a candidate is installed; otherwise the released version each adapter resolves | both drivers |
 *
 * `provider` null marks a core package: every provider's host or fixture takes
 * its candidate when one is installed.
 */
final class GitAdapterPackages
{
    public const PROVIDERS = ['github', 'gitlab', 'bitbucket'];

    /** @var array<string, array{ecosystem:string, name:string, target:string, runtime:string, provider:?string}> */
    private const PACKAGES = [
        'fancy-git-github-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-git-github', 'target' => 'fixture', 'runtime' => 'node', 'provider' => 'github'],
        'fancy-git-github-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-github', 'target' => 'host', 'runtime' => 'php', 'provider' => 'github'],
        'fancy-git-gitlab-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-git-gitlab', 'target' => 'fixture', 'runtime' => 'node', 'provider' => 'gitlab'],
        'fancy-git-gitlab-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-gitlab', 'target' => 'host', 'runtime' => 'php', 'provider' => 'gitlab'],
        'fancy-git-bitbucket-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-git-bitbucket', 'target' => 'fixture', 'runtime' => 'node', 'provider' => 'bitbucket'],
        'fancy-git-bitbucket-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git-bitbucket', 'target' => 'host', 'runtime' => 'php', 'provider' => 'bitbucket'],
        'fancy-git-js' => ['ecosystem' => 'npm', 'name' => '@particle-academy/fancy-git', 'target' => 'fixture', 'runtime' => 'node', 'provider' => null],
        'fancy-git-php' => ['ecosystem' => 'packagist', 'name' => 'particle-academy/fancy-git', 'target' => 'host', 'runtime' => 'php', 'provider' => null],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string, runtime:string, provider:?string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string, runtime:string, provider:?string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /**
     * The repos one provider's host (target `host`) or fixture (`fixture`)
     * may load: its adapter first, then the core.
     *
     * @return list<string>
     */
    public static function reposFor(string $provider, string $target): array
    {
        $own = array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === $target && $p['provider'] === $provider));
        $core = array_keys(array_filter(self::PACKAGES, static fn (array $p): bool => $p['target'] === $target && $p['provider'] === null));

        return [...$own, ...$core];
    }

    /** The adapter repo of one provider in one target (`host` is PHP, `fixture` is TypeScript). */
    public static function adapter(string $provider, string $target): string
    {
        return self::reposFor($provider, $target)[0];
    }
}
