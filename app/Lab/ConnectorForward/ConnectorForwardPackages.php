<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

/**
 * The package the `connector-forward` benchmark certifies: fancy-connector-core,
 * ONE repo that publishes TWO packages: the Composer package
 * particle-academy/fancy-connector-core, and the npm package of the same name
 * under the @particle-academy scope.
 *
 * Every other fixture benchmark has one repo per twin. This one does not, so
 * the candidate is installed ONCE, as the tree kept at the commit
 * (`lab:install-candidate fancy-connector-core <sha>`, a `host-path` record,
 * App\Lab\Sidecar\SidecarCandidates), and both twins come from that tree:
 *
 * | twin | built how | loaded by |
 * |---|---|---|
 * | PHP | the tree, required through a Composer `path` repository by the benchmark's own host (ConnectorForwardHost) | lanes/connector-forward/drive.php |
 * | TypeScript | the same tree, built and packed by its own scripts (`npm install` without a source lockfile, otherwise `npm ci`, then `npm run build` and `npm pack`) inside the benchmark's fixture, then installed there from the tarball (ConnectorForwardFixture), never into the lab's node_modules | lanes/connector-forward/drive.mjs |
 *
 * None is a lab dependency and none is declared: what a run covers is derived
 * from what it LOADED (UsedPackages), and a run must have loaded BOTH packages,
 * both credited to the one repo at the one commit.
 */
final class ConnectorForwardPackages
{
    public const REPO = 'fancy-connector-core';

    public const COMPOSER_NAME = 'particle-academy/fancy-connector-core';

    public const NPM_NAME = '@particle-academy/fancy-connector-core';

    /** @var array<string, array{ecosystem:string, name:string, target:string, npm:string}> */
    private const PACKAGES = [
        self::REPO => ['ecosystem' => 'packagist', 'name' => self::COMPOSER_NAME, 'target' => 'host', 'npm' => self::NPM_NAME],
    ];

    /** @return array<string, array{ecosystem:string, name:string, target:string, npm:string}> */
    public static function all(): array
    {
        return self::PACKAGES;
    }

    /** @return array{ecosystem:string, name:string, target:string, npm:string}|null */
    public static function find(string $repo): ?array
    {
        return self::PACKAGES[$repo] ?? null;
    }

    /**
     * The installed candidate (the kept tree), or null.
     *
     * @return array{name:string, commit:string, path:string, version:?string}|null
     */
    public static function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::REPO] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'host-path' || ! is_string($c['path'] ?? null) || ! is_string($c['commit'] ?? null)
            || strtolower((string) ($c['name'] ?? '')) !== self::COMPOSER_NAME) {
            return null;
        }

        return ['name' => self::COMPOSER_NAME, 'commit' => strtolower($c['commit']), 'path' => (string) $c['path'],
            'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    /** The refusal when no candidate is installed. */
    public static function missing(): string
    {
        return 'No '.self::REPO.' candidate is installed: run `php artisan lab:install-candidate '.self::REPO.' <sha>`.';
    }

    /** A hash of a committed overlay directory's paths and bytes, for host and fixture keys. */
    public static function overlayHash(string $dir): string
    {
        $files = [];
        if (is_dir($dir)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($items as $item) {
                if ($item->isFile()) {
                    $files[str_replace('\\', '/', substr($item->getPathname(), strlen($dir) + 1))] = hash_file('sha256', $item->getPathname());
                }
            }
        }
        ksort($files, SORT_STRING);

        return hash('sha256', (string) json_encode($files));
    }
}
