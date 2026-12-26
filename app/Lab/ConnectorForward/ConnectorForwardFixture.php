<?php

declare(strict_types=1);

namespace App\Lab\ConnectorForward;

use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\ScriptFreeNpmPack;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The Node Inbox host of the `connector-forward` benchmark: what a consumer's
 * Node project installs, plus the half a consumer writes.
 *
 * fancy-connector-core is one repo for both twins, so the npm package is made
 * from the SAME kept tree the PHP host requires: copied into a scratch
 * directory, built by the repo's own scripts (`npm install` without a source
 * lockfile, otherwise `npm ci`, then `npm run build`),
 * packed with `npm pack`, and the scratch directory deleted. The fixture's
 * package.json then names the tarball as a `file:` dependency, and
 * `npm install` installs it. The read-back requires node_modules to hold
 * exactly the packed integrity, which is recorded in `.fixture.json` and is
 * what UsedPackages credits at the candidate's commit.
 *
 * The overlay lanes/connector-forward/host/js (inbox.mjs) is copied in: it
 * imports the package by its bare name, as a consumer's code does. The lab's
 * own node_modules is never touched. Keyed on the commit and the overlay's
 * bytes; `.fixture.json` is written LAST.
 */
class ConnectorForwardFixture
{
    private const FORMAT = 1;

    public const MARKER = '.fixture.json';

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.connector_forward.root'), '/\\');
    }

    public static function overlay(): string
    {
        return base_path('lanes/connector-forward/host/js');
    }

    public function key(): string
    {
        $c = ConnectorForwardPackages::candidate();

        return 'fixture-'.substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'commit' => $c['commit'] ?? null,
            'overlay' => ConnectorForwardPackages::overlayHash(self::overlay())])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if (ConnectorForwardPackages::candidate() === null) {
            throw new RuntimeException(ConnectorForwardPackages::missing());
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the connector-forward fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/'.self::MARKER) ? json_decode((string) file_get_contents($dir.'/'.self::MARKER), true) : null;
            if (is_array($info)) {
                LabGc::touch($dir);

                return $info + ['dir' => $dir, 'built_now' => false];
            }

            return $this->build($dir, $say) + ['dir' => $dir, 'built_now' => true];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> */
    private function build(string $dir, callable $say): array
    {
        $candidate = ConnectorForwardPackages::candidate() ?? throw new RuntimeException(ConnectorForwardPackages::missing());
        if (! is_dir($candidate['path']) || ! is_file($candidate['path'].'/package.json')) {
            throw new RuntimeException("The {$candidate['commit']} candidate tree is missing or holds no package.json: reinstall it.");
        }
        $npm = (string) config('lab.kit_site.npm');
        $timings = [];
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir);
        $src = $dir.'.pack';
        File::deleteDirectory($src);

        $step = function (string $name, array $command, string $cwd) use (&$timings, $dir, $say): string {
            $say("connector-forward fixture: {$name}");
            $t = microtime(true);
            $process = new Process($command, $cwd, KitProcessEnv::make($dir.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($dir.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }

            return $process->getOutput();
        };

        ScriptFreeNpmPack::assertSupported($npm, fn (array $command): string => $step('npm version', $command, $dir));

        try {
            // The candidate tree is never written to: it is what the PHP host requires.
            File::copyDirectory($candidate['path'], $src);
            // fancy-connector-core commits no lockfile, so it is built the way its
            // own publish workflow builds it: `npm install` (`npm ci` refuses
            // without one). The same rule as SidecarCandidates::pack.
            is_file($src.'/package-lock.json') || is_file($src.'/npm-shrinkwrap.json')
                ? $step('npm ci', [$npm, 'ci', '--no-audit', '--no-fund'], $src)
                : $step('npm install (the repo commits no lockfile)', [$npm, 'install', '--no-audit', '--no-fund'], $src);
            $step('npm run build', [$npm, 'run', 'build'], $src);
            $packed = ScriptFreeNpmPack::run($npm, $dir, fn (array $command): string => $step('npm pack', $command, $src));
        } finally {
            File::deleteDirectory($src);
        }
        $pack = is_array($packed) ? ($packed[0] ?? null) : null;
        if (! is_array($pack) || ($pack['name'] ?? null) !== ConnectorForwardPackages::NPM_NAME || ! is_string($pack['integrity'] ?? null) || ! is_string($pack['filename'] ?? null)) {
            throw new KitHostBuildFailed('npm pack', $dir.'/build.log', 'npm pack did not report the tarball and integrity for '.ConnectorForwardPackages::NPM_NAME.'.');
        }
        $tarball = $dir.'/'.$pack['filename'];

        File::copyDirectory(self::overlay(), $dir);
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-connector-forward-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => [ConnectorForwardPackages::NPM_NAME => 'file:./'.$pack['filename']]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        $step('npm install', [$npm, 'install', '--no-audit', '--no-fund'], $dir);

        // Read back: node_modules must hold exactly the tarball packed from the commit.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.ConnectorForwardPackages::NPM_NAME]['integrity'] ?? null;
        if ($installed !== $pack['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'node_modules holds integrity '.($installed ?? 'none').", not the packed {$pack['integrity']} (commit {$candidate['commit']}).");
        }

        $info = ['key' => basename($dir), 'candidates' => [ConnectorForwardPackages::REPO => ['name' => ConnectorForwardPackages::NPM_NAME, 'commit' => $candidate['commit'],
            'tarball' => $tarball, 'integrity' => (string) $pack['integrity'], 'version' => (string) ($pack['version'] ?? '')]],
            'overlay' => ConnectorForwardPackages::overlayHash(self::overlay()), 'built_at' => now()->toIso8601String(), 'timings_s' => $timings];
        File::put($dir.'/'.self::MARKER, json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/fixture-*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir && ! str_ends_with($old, '.pack')) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
