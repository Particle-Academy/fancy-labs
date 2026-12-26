<?php

declare(strict_types=1);

namespace App\Lab\Map;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\LabGc;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * The `map` benchmark's fixture: a small consumer project that installs the
 * packed fancy-map candidate, React at the candidate's own peer range and
 * Leaflet, and builds lanes/map/app with the lab's Vite.
 *
 * Built once per key and read-only after; `.fixture.json` is written LAST. The
 * lab's own package.json and node_modules are never touched.
 */
class MapFixture
{
    /** The fixture sources, relative to lanes/map. */
    private const SOURCES = ['app/index.html', 'app/main.tsx', 'app/scene.mjs', 'ssr.mjs', 'vite.config.mjs'];

    public function root(): string
    {
        return rtrim((string) config('lab.map.root'), '/\\');
    }

    /** @param array<string,mixed> $candidate */
    public function key(array $candidate): string
    {
        $sources = [];
        foreach (self::SOURCES as $source) {
            $sources[$source] = hash_file('sha256', base_path('lanes/map/'.$source));
        }

        return substr(hash('sha256', (string) json_encode(['format' => 1, 'sources' => $sources, 'engine' => MapPackages::ENGINE,
            'candidate' => MapCandidate::fingerprint($candidate)])), 0, 16);
    }

    /** @return array<string,mixed> */
    public function ensure(?callable $say = null): array
    {
        $candidate = MapCandidate::selected();
        if ($candidate === null) {
            throw new RuntimeException('No fancy-map candidate is installed: run `php artisan lab:install-candidate fancy-map <sha>`.');
        }
        $say ??= static fn (string $m) => null;
        File::ensureDirectoryExists($this->root().'/fixture');
        $lock = fopen($this->root().'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot take the map fixture build lock.');
        }

        try {
            $dir = $this->root().'/fixture/'.$this->key($candidate);
            if (! is_file($dir.'/.fixture.json')) {
                $this->build($dir, $candidate, $say);
            }
            $info = json_decode((string) file_get_contents($dir.'/.fixture.json'), true);
            $info = (is_array($info) ? $info : []) + ['dir' => $dir];
            self::verify($info);
            if (MapCandidate::fingerprint($info['candidate']) !== MapCandidate::fingerprint($candidate)) {
                throw new RuntimeException('The retained map fixture holds another candidate.');
            }
            LabGc::touch($dir);

            return $info;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * The project still holds the candidate's packed bytes, and the dependency
     * and bundle bytes it was built with. Asked before a run and after it.
     *
     * @param  array<string,mixed>  $info
     */
    public static function verify(array $info): void
    {
        $dir = $info['dir'] ?? null;
        if (! is_string($dir) || ! is_array($info['candidate'] ?? null)) {
            throw new RuntimeException('The map fixture has no recorded candidate.');
        }
        MapCandidate::verifyInstalled($dir, $info['candidate']);
        if (($info['hashes'] ?? null) !== self::hashes($dir, $info['candidate'])) {
            throw new RuntimeException('The map fixture changed after it was built.');
        }
    }

    /** @param array<string,mixed> $candidate */
    private function build(string $dir, array $candidate, callable $say): void
    {
        if (file_exists($dir)) {
            throw new RuntimeException('An unfinished map fixture remains; inspect it before rebuilding: '.$dir);
        }
        File::ensureDirectoryExists($dir.'/app');
        foreach (self::SOURCES as $source) {
            File::copy(base_path('lanes/map/'.$source), $dir.'/'.$source);
        }
        $peers = json_decode(MapCandidate::files($candidate)['package.json'], true)['peerDependencies'] ?? [];
        if (! isset($peers['react'], $peers['react-dom'], $peers['leaflet'])) {
            throw new RuntimeException('The fancy-map candidate does not declare react, react-dom and leaflet as peers.');
        }
        File::put($dir.'/package.json', json_encode(['name' => 'flabs-map-fixture', 'private' => true, 'type' => 'module',
            'dependencies' => [MapPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']),
                'react' => $peers['react'], 'react-dom' => $peers['react-dom'], ...MapPackages::ENGINE]],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");

        $timings = ['npm install' => $this->step($dir, 'npm install',
            [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'], $say)];
        $versions = [];
        foreach ([MapPackages::NAME, 'react', 'react-dom', 'leaflet'] as $name) {
            $manifest = $dir.'/node_modules/'.$name.'/package.json';
            if (! is_file($manifest)) {
                throw new KitHostBuildFailed('read back', $dir.'/build.log', "{$name} is not installed in the map fixture.");
            }
            $versions[$name] = json_decode((string) file_get_contents($manifest), true)['version'] ?? null;
        }
        $timings['vite build'] = $this->bundle($dir, $say);

        File::put($dir.'/.fixture.json', json_encode(['key' => basename($dir), 'candidate' => $candidate, 'versions' => $versions,
            'built_at' => now()->toIso8601String(), 'timings_s' => $timings, 'hashes' => self::hashes($dir, $candidate)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
    }

    /** Build the consumer page into dist/. Also used on a copy with a planted defect (tests/Support/map-controls.php). */
    public function bundle(string $dir, callable $say): float
    {
        $took = $this->step($dir, 'vite build',
            [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/map/vite.config.mjs')], $say,
            ['MAP_APP_ROOT' => $dir.'/app', 'MAP_OUT' => $dir.'/dist']);
        if (! is_file($dir.'/dist/index.html')) {
            throw new KitHostBuildFailed('vite build', $dir.'/build.log', 'The build wrote no dist/index.html.');
        }

        return $took;
    }

    /**
     * @param  array<string,mixed>  $candidate
     * @return array<string,string>
     */
    private static function hashes(string $dir, array $candidate): array
    {
        $out = [];
        foreach (['node_modules', 'dist'] as $tree) {
            $out[$tree] = (new FixtureCandidateHistory($dir))->snapshot(['ecosystem' => 'npm', 'kind' => 'isolated-npm',
                'name' => $candidate['name'], 'commit' => $candidate['commit'], 'path' => $dir.'/'.$tree])['sha256'];
        }
        foreach (['ssr.mjs', 'app/scene.mjs'] as $file) {
            $out[$file] = (string) hash_file('sha256', $dir.'/'.$file);
        }

        return $out;
    }

    /** @param list<string> $command */
    private function step(string $dir, string $name, array $command, callable $say, array $extra = []): float
    {
        $say("map fixture: {$name}");
        $started = microtime(true);
        $process = new Process($command, $dir, array_replace(KitProcessEnv::make($dir.'/unused.sqlite'), $extra), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### {$name}\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed($name, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }

        return round(microtime(true) - $started, 1);
    }
}
