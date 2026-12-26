<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

use App\Lab\Certify\ReactFancyCandidate;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `passkeys` benchmark's Node fixture project: what a consumer's frontend
 * (and, for the Node lane, its server) installs.
 *
 * - `package.json` names the packed candidates of fancy-passkeys-ui and
 *   fancy-passkeys-js as `file:` tarballs (lab:install-candidate packs them,
 *   App\Lab\Sidecar\SidecarCandidates) plus the two WebAuthn libraries they
 *   peer on, at the versions in VERSIONS (owner-approved, recorded in the
 *   envelope's third-party allowlist on 2026-11-13). Installed with
 *   --legacy-peer-deps, so npm adds nothing it was not asked for; React
 *   resolves from the lab's own node_modules, one directory up, and so does
 *   react-fancy unless a packed site-project candidate of it is selected: that
 *   tarball is then installed here (App\Lab\Certify\ReactFancyCandidate).
 * - `app/` is lanes/passkeys/app, built with the lab's Vite into `dist/`, with
 *   source maps, so browser coverage maps to the package each function is in.
 * - `node-host.mjs` is lanes/passkeys/node-host.mjs, run from here so its bare
 *   imports resolve to the candidates.
 *
 * The lab's own node_modules is never touched: an `npm install` there prunes
 * every other `--no-save` candidate (the sidecar-auth Node leg).
 *
 * Built once per key (the candidates' commits and integrity, the versions, and
 * the fixture sources) and read-only after. `.fixture.json` is written LAST: a
 * directory without it is a build that did not finish, and is rebuilt.
 */
class PasskeysFixture
{
    /** The WebAuthn peers, at the versions the candidates' own suites run against. */
    public const VERSIONS = ['@simplewebauthn/server' => '13.3.3', '@simplewebauthn/browser' => '13.3.0'];

    public const UI = 'fancy-passkeys-ui';

    public const JS = 'fancy-passkeys-js';

    private const FORMAT = 1;

    /** The fixture sources copied in, relative to lanes/passkeys. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'node-host.mjs', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? (string) config('lab.passkeys.root'), '/\\');
    }

    /** @return array<string, array{name:string, commit:string, tarball:string, integrity:string, version:?string}> the packed npm candidates, by repo */
    public function candidates(): array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];
        foreach ([self::UI, self::JS] as $repo) {
            $c = $state[$repo] ?? null;
            if (is_array($c) && ($c['kind'] ?? null) === 'fixture-tarball' && is_string($c['tarball'] ?? null) && is_string($c['integrity'] ?? null)) {
                $out[$repo] = ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
                    'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
            }
        }

        return $out;
    }

    public function key(): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/passkeys/'.$source));
        }
        $candidates = array_map(static fn (array $c): array => ['commit' => $c['commit'], 'integrity' => $c['integrity']], $this->candidates());

        return substr(hash('sha256', (string) json_encode(['format' => self::FORMAT, 'candidates' => $candidates, 'versions' => self::VERSIONS,
            'react_fancy_candidate' => ReactFancyCandidate::fingerprint(ReactFancyCandidate::selected()), 'sources' => $sources])), 0, 12);
    }

    public function dir(): string
    {
        return $this->root().'/fixture/'.$this->key();
    }

    /**
     * The built fixture, building it first when its key has none.
     *
     * @param  callable(string):void|null  $say
     * @return array<string,mixed>
     */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        if (! isset($this->candidates()[self::UI])) {
            throw new RuntimeException('No fancy-passkeys-ui candidate is installed: run `php artisan lab:install-candidate fancy-passkeys-ui <sha>`.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the passkeys fixture build lock.');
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
        $candidates = $this->candidates();
        $peer = ReactFancyCandidate::selected();
        File::deleteDirectory($dir);
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/passkeys/'.$source), $dir.'/'.$source);
            }
        }

        $dependencies = self::VERSIONS;
        foreach ($candidates as $c) {
            $dependencies[$c['name']] = 'file:'.str_replace('\\', '/', $c['tarball']);
        }
        if ($peer !== null) {
            $dependencies[ReactFancyCandidate::NAME] = 'file:'.str_replace('\\', '/', $peer['tarball']);
        }
        ksort($dependencies);
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-passkeys-fixture', 'private' => true, 'type' => 'module', 'dependencies' => $dependencies],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $env = KitProcessEnv::make($dir.'/unused.sqlite');
        $timings = [];
        $step = function (string $name, array $command, array $extra = []) use (&$timings, $dir, $env, $say): void {
            $say("passkeys fixture: {$name}");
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

        // Read back: node_modules must hold exactly the tarballs packed from the commits.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        foreach ($candidates as $repo => $c) {
            $installed = $hidden['packages']['node_modules/'.$c['name']]['integrity'] ?? null;
            if ($installed !== $c['integrity']) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$repo}: node_modules holds integrity ".($installed ?? 'none').", not the packed {$c['integrity']} (commit {$c['commit']}).");
            }
        }

        $step('vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/passkeys/vite.config.mjs')],
            ['PK_APP_ROOT' => $dir.'/app', 'PK_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }
        ReactFancyCandidate::verifySelection($dir, $peer);

        $info = [
            'key' => basename($dir),
            'candidates' => $candidates,
            'versions' => self::VERSIONS,
            'react_fancy_candidate' => $peer,
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
        ];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
        foreach (glob($this->root().'/fixture/*', GLOB_ONLYDIR) ?: [] as $old) {
            if ($old !== $dir) {
                File::deleteDirectory($old);
            }
        }

        return $info;
    }
}
