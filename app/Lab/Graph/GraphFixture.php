<?php

declare(strict_types=1);

namespace App\Lab\Graph;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use JsonException;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The `graph` benchmark's browser fixture: what a consumer's frontend installs.
 *
 * - `package.json` names the packed fancy-graph candidate as a `file:` tarball
 *   (lab:install-candidate packs it), and @particle-academy/fancy-3d-three at
 *   the version the candidate is BUILT AND TESTED against: read out of that
 *   tarball's own package.json (its devDependency pin, else its peer range),
 *   never typed here. A plain `npm install` then adds the peers a consumer gets
 *   (three, fancy-3d, React).
 * - `app/` is lanes/graph/app (with its data.json), built with the lab's Vite
 *   into `dist/`, with source maps, so browser coverage maps to the package
 *   each function is in.
 *
 * Selected core and adapter packages derive from that retained baseline without
 * resolving peers again. Only selected packed files and bindings change; old
 * fixtures remain available when a candidate selection is restored.
 *
 * The lab's own node_modules is never touched. Built once per key and
 * read-only after; `.fixture.json` is written LAST.
 */
class GraphFixture
{
    public const THREE_ADAPTER = '@particle-academy/fancy-3d-three';

    private const FORMAT = 2;

    /** The fixture sources, relative to lanes/graph. */
    private const SOURCES = ['app/main.tsx', 'app/index.html', 'app/data.json', 'vite.config.mjs'];

    public function __construct(private readonly ?string $root = null) {}

    public function root(): string
    {
        return rtrim($this->root ?? GraphPackages::config()['root'], '/\\');
    }

    /** @return array{name:string, commit:string, tarball:string, integrity:string, version:?string}|null */
    public function candidate(): ?array
    {
        $file = (string) config('lab.certify.candidates');
        $state = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $c = $state[GraphPackages::REPO] ?? null;
        if (! is_array($c) || ($c['kind'] ?? null) !== 'fixture-tarball' || ! is_string($c['tarball'] ?? null) || ! is_string($c['integrity'] ?? null)) {
            return null;
        }

        return ['name' => (string) $c['name'], 'commit' => strtolower((string) $c['commit']), 'tarball' => (string) $c['tarball'],
            'integrity' => (string) $c['integrity'], 'version' => is_string($c['version'] ?? null) ? $c['version'] : null];
    }

    /** fancy-3d-three as the candidate pins it: its devDependency, else its peer range. */
    public function adapterSpec(array $candidate): string
    {
        $selected = GraphAdapterCandidate::selected();
        if ($selected !== null) {
            return 'file:'.str_replace('\\', '/', $selected['tarball']);
        }

        return $this->testedAdapterSpec($candidate);
    }

    /** The baseline always follows the graph's published build/test dependency. */
    private function testedAdapterSpec(array $candidate): string
    {
        try {
            $manifest = json_decode((string) file_get_contents('phar://'.str_replace('\\', '/', (new PharData($candidate['tarball']))->getPath()).'/package/package.json'), true);
        } catch (Throwable $e) {
            throw new RuntimeException("Cannot read package.json in the fancy-graph tarball {$candidate['tarball']}: ".$e->getMessage());
        }
        $spec = $manifest['devDependencies'][self::THREE_ADAPTER] ?? $manifest['peerDependencies'][self::THREE_ADAPTER] ?? null;
        if (! is_string($spec) || $spec === '') {
            throw new RuntimeException('The fancy-graph candidate names no '.self::THREE_ADAPTER.'.');
        }

        return $spec;
    }

    public function key(): string
    {
        return $this->keyFor($this->candidate(), GraphAdapterCandidate::selected(), GraphCoreCandidate::selected());
    }

    private function keyFor(?array $c, ?array $adapter, ?array $core = null): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/graph/'.$source));
        }

        $identity = ['format' => self::FORMAT, 'sources' => $sources,
            'candidate' => $c === null ? null : ['commit' => $c['commit'], 'integrity' => $c['integrity']],
            'adapter' => GraphAdapterCandidate::fingerprint($adapter)];
        // Preserve existing baseline and adapter-only cache keys exactly.
        if ($core !== null) {
            $identity['core'] = GraphCoreCandidate::fingerprint($core);
        }

        return substr(hash('sha256', (string) json_encode($identity)), 0, 12);
    }

    public function dir(): string
    {
        $adapter = GraphAdapterCandidate::selected();
        $core = GraphCoreCandidate::selected();

        return $this->root().'/fixture/'.$this->keyFor($this->candidate(), $adapter, $core).($adapter === null && $core === null ? '' : '/runtime');
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $say ??= static fn (string $m) => null;
        $candidate = $this->candidate();
        $adapter = GraphAdapterCandidate::selected();
        $core = GraphCoreCandidate::selected();
        if ($candidate === null) {
            throw new RuntimeException('No fancy-graph candidate is installed: run `php artisan lab:install-candidate fancy-graph <sha>`.');
        }
        if (! is_file($candidate['tarball'])
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $candidate['tarball'], true)), $candidate['integrity'])) {
            throw new RuntimeException('The fancy-graph candidate tarball is missing or differs from its recorded integrity.');
        }
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the graph fixture build lock.');
        }

        try {
            $dir = $this->root().'/fixture/'.$this->keyFor($candidate, null);
            $built = false;
            if (is_file($dir.'/.fixture.json')) {
                try {
                    $info = json_decode((string) file_get_contents($dir.'/.fixture.json'), true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $error) {
                    throw new RuntimeException('The retained graph fixture record is malformed; reuse refused.', previous: $error);
                }
                if (! is_array($info) || ($info['key'] ?? null) !== basename($dir)
                    || $this->candidateIdentity((array) ($info['candidate'] ?? [])) !== $this->candidateIdentity($candidate)
                    || ! is_file($dir.'/package.json') || ! is_file($dir.'/package-lock.json')
                    || ($info['modules_sha256'] ?? null) !== $this->modulesHash($dir, $candidate)
                    || ($info['package_sha256'] ?? null) !== hash_file('sha256', $dir.'/package.json')
                    || ($info['lock_sha256'] ?? null) !== hash_file('sha256', $dir.'/package-lock.json')
                    || ! is_file($dir.'/dist/index.html')) {
                    throw new RuntimeException('The retained graph fixture does not hold its recorded candidate and dependency bytes.');
                }
            } else {
                $info = $this->build($dir, $candidate, $say);
                $built = true;
            }
            LabGc::touch($dir);
            if ($adapter !== null || $core !== null) {
                return (new GraphAdapterRuntime($this->root()))->ensure($dir, $this->root().'/fixture/'.$this->keyFor($candidate, $adapter, $core),
                    $candidate, $adapter, fn (string $runtime): array => $this->buildAssets($runtime, $say), $core);
            }

            return array_replace($info, ['candidate' => $candidate, 'candidates' => ['fancy-graph' => $candidate + ['ecosystem' => 'npm']],
                'dir' => $dir, 'built_now' => $built]);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array<string,mixed> */
    protected function build(string $dir, array $candidate, callable $say): array
    {
        $adapter = $this->testedAdapterSpec($candidate);
        if (file_exists($dir) || is_link($dir)) {
            throw new RuntimeException('An unfinished graph fixture remains; inspect it before rebuilding.');
        }
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            if ($source !== 'vite.config.mjs') {
                File::copy(base_path('lanes/graph/'.$source), $dir.'/'.$source);
            }
        }
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-graph-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => [$candidate['name'] => 'file:'.str_replace('\\', '/', $candidate['tarball']), self::THREE_ADAPTER => $adapter]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        $timings = [];

        // Resolve the baseline once, without candidate/dependency lifecycle scripts.
        $timings['npm install'] = $this->step($dir, 'npm install',
            [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'], $say);

        // Read back: node_modules must hold exactly the tarball packed from the commit.
        $hidden = json_decode((string) @file_get_contents($dir.'/node_modules/.package-lock.json'), true) ?: [];
        $installed = $hidden['packages']['node_modules/'.$candidate['name']]['integrity'] ?? null;
        if ($installed !== $candidate['integrity']) {
            throw new KitHostBuildFailed('read back', $dir.'/build.log', 'fancy-graph: node_modules holds integrity '.($installed ?? 'none').", not the packed {$candidate['integrity']} (commit {$candidate['commit']}).");
        }
        foreach ([$candidate['name'], self::THREE_ADAPTER, 'three', 'react'] as $name) {
            if (! is_file($dir.'/node_modules/'.$name.'/package.json')) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$name} is not installed: the views cannot be built.");
            }
        }

        $timings += $this->buildAssets($dir, $say);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }

        $lock = json_decode((string) @file_get_contents($dir.'/package-lock.json'), true)['packages'] ?? [];
        $version = static fn (string $name): ?string => $lock['node_modules/'.$name]['version'] ?? null;
        $info = [
            'key' => basename($dir),
            'candidate' => $candidate,
            'candidates' => ['fancy-graph' => $candidate + ['ecosystem' => 'npm']],
            'adapter' => ['spec' => $adapter, 'version' => $version(self::THREE_ADAPTER)],
            'three' => $version('three'),
            'built_at' => now()->toIso8601String(),
            'timings_s' => $timings,
            'modules_sha256' => $this->modulesHash($dir, $candidate),
            'package_sha256' => hash_file('sha256', $dir.'/package.json'),
            'lock_sha256' => hash_file('sha256', $dir.'/package-lock.json'),
        ];
        File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        return $info;
    }

    /** Shared by the initial fixture and its selected-adapter derivation. */
    protected function buildAssets(string $dir, callable $say): array
    {
        return ['vite build' => $this->step($dir, 'vite build',
            [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/graph/vite.config.mjs')], $say,
            ['GRAPH_APP_ROOT' => $dir.'/app', 'GRAPH_OUT' => $dir.'/dist'])];
    }

    private function modulesHash(string $dir, array $candidate): string
    {
        return (new FixtureCandidateHistory($dir))->snapshot([
            'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $candidate['name'],
            'commit' => $candidate['commit'], 'path' => $dir.'/node_modules',
        ])['sha256'];
    }

    private function candidateIdentity(array $candidate): array
    {
        return ['name' => $candidate['name'] ?? null, 'commit' => $candidate['commit'] ?? null,
            'integrity' => $candidate['integrity'] ?? null, 'version' => $candidate['version'] ?? null];
    }

    private function step(string $dir, string $name, array $command, callable $say, array $extra = []): float
    {
        $say("graph fixture: {$name}");
        $started = microtime(true);
        $process = new Process($command, $dir, array_replace(KitProcessEnv::make($dir.'/unused.sqlite'), $extra),
            null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### {$name}: ".implode(' ', $command)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        return round(microtime(true) - $started, 1);
    }
}
