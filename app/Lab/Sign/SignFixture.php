<?php

declare(strict_types=1);

namespace App\Lab\Sign;

use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `sign` benchmark's browser fixture: what a consumer's frontend installs.
 *
 * - `package.json` names the packed fancy-sign-ui candidate as a `file:`
 *   tarball (lab:install-candidate packs it). It has no dependencies of its
 *   own; React and react-fancy, its peers, resolve from the lab's own
 *   node_modules one directory up. Installed with --legacy-peer-deps, so npm
 *   adds nothing it was not asked for.
 * - `app/` is lanes/sign/app, built with the lab's Vite into `dist/`, with
 *   source maps, so browser coverage maps to the package each function is in.
 *
 * The lab's own node_modules is never touched. Built once per key (the
 * candidate's commit and integrity, and the fixture sources); `.fixture.json`
 * is written LAST.
 */
class SignFixture
{
    public const UI = 'fancy-sign-ui';

    private const FORMAT = 1;

    /** The fixture sources, relative to lanes/sign. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.sign.root'), '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[self::UI] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)) {
            return null;
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/sign/'.$source));
        }
        $c = $this->candidate();

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'candidate' => $c === null ? null : ['commit' => $c['commit'], 'integrity' => $c['integrity']],
            'react_fancy_candidate' => ReactFancyCandidate::fingerprint(ReactFancyCandidate::selected()), 'sources' => $sources])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if ($this->candidate() === null) {
            throw new RuntimeException('No fancy-sign-ui candidate is installed: run `php artisan lab:install-candidate fancy-sign-ui <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the sign fixture build lock.');
        }

        try {
            $dir = $this->dir();
            $info = is_file($dir.'/.fixture.json') ? json_decode((string) file_get_contents($dir.'/.fixture.json'), true) : null;
            if (is_array($info)) {
                ReactFancyCandidate::verifySelection($dir, $info['react_fancy_candidate'] ?? null);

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
        $candidate = (array) $this->candidate();
        $peer = ReactFancyCandidate::selected();
        $dependencies = [$candidate['name'] => 'file:'.str_replace('\\', '/', $candidate['tarball'])];
        if ($peer !== null) {
            $dependencies[ReactFancyCandidate::NAME] = 'file:'.str_replace('\\', '/', $peer['tarball']);
        }
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/sign/'.$source), $dir.'/'.$source);
            }
        }
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-sign-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => $dependencies], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = KitProcessEnv::make($dir.'/unused.sqlite');
        $timings = [];
        $step = function (string $name, array $command, array $extra = []) use (&$timings, $dir, $env, $say): void {
            $say("sign fixture: {$name}");
            $t = microtime(true);
            $process = new Process($command, $dir, $env + $extra, null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::append($dir.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
            $timings[$name] = round(microtime(true) - $t, 1);
            if (! $process->isSuccessful()) {
                throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
            }
        };

        $step('npm install', [(string) config('lab.kit_site.npm'), 'install', '--no-audit', '--no-fund', '--legacy-peer-deps']);
        if ($peer !== null) {
            ReactFancyCandidate::verifyInstalled($dir, $peer);
        }

        // Read back: node_modules must hold exactly the tarball packed from the commit.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$candidate['name']]['integrity'] ?? null;
        if ($installed !== $candidate['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-sign-ui: node_modules holds integrity '.($installed ?? 'none').", not the packed {$candidate['integrity']} (commit {$candidate['commit']}).");
        }

        $step('vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/sign/vite.config.mjs')],
            ['SIGN_APP_ROOT' => $dir.'/app', 'SIGN_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }
        ReactFancyCandidate::verifySelection($dir, $peer);

        $info = ['key' => basename($dir), 'candidate' => $candidate, 'react_fancy_candidate' => $peer, 'built_at' => now()->toIso8601String(), 'timings_s' => $timings];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
