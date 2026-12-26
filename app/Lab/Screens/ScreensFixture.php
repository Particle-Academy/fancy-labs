<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** A retained consumer installation; neither shared npm nor canonical code is changed. */
class ScreensFixture
{
    private const SOURCES = ['app/index.html', 'app/main.tsx', 'ssr.mjs', 'vite.config.mjs', 'dependency-guard.mjs'];

    public function key(array $candidate): string
    {
        $files = [];
        foreach (self::SOURCES as $path) {
            $files[$path] = hash_file('sha256', base_path('lanes/screens/'.$path));
        }

        return substr(hash('sha256', json_encode(['v' => 3, 'sources' => $files,
            'candidate' => array_intersect_key($candidate, array_flip(['name', 'commit', 'integrity', 'version', 'artifact']))], JSON_THROW_ON_ERROR)), 0, 24);
    }

    public function ensure(?callable $say = null): array
    {
        $candidate = ScreensCandidate::selected();
        if ($candidate === null) {
            throw new RuntimeException('No fancy-screens candidate is installed; use lab:install-candidate fancy-screens <sha>.');
        }
        $say ??= static fn (string $message) => null;
        $root = rtrim(ScreensPackages::config()['root'], '/\\');
        File::ensureDirectoryExists($root);
        if (SafePaths::isLink($root.'/fixture', $root)) {
            throw new RuntimeException('A linked fixture parent cannot receive screens builds.');
        }
        File::ensureDirectoryExists($root.'/fixture');
        $lock = fopen($root.'/fixture.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot acquire the screens fixture build lock.');
        }
        try {
            $key = $this->key($candidate);
            $dir = $root.'/fixture/'.$key;
            if (SafePaths::isLink($dir, $root.'/fixture')) {
                throw new RuntimeException('A linked screens fixture cannot be reused.');
            }
            if (is_file($dir.'/.fixture.json')) {
                $info = json_decode((string) file_get_contents($dir.'/.fixture.json'), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($info) || ($info['key'] ?? null) !== $key || ($info['candidate'] ?? null) !== $candidate
                    || ! is_file($dir.'/dist/index.html') || ($info['modules_sha256'] ?? null) !== $this->modulesHash($dir, $candidate)
                    || ! is_dir($dir.'/adapter/node_modules') || ($info['adapter_modules_sha256'] ?? null) !== $this->modulesHash($dir.'/adapter', $candidate)) {
                    throw new RuntimeException('The retained screens fixture no longer matches its selected candidate or dependency bytes.');
                }
                ScreensSources::verify($dir);
            } else {
                if (file_exists($dir)) {
                    throw new RuntimeException('An unfinished screens fixture remains; inspect it before rebuilding.');
                }
                File::ensureDirectoryExists($dir.'/app');
                foreach (self::SOURCES as $path) {
                    File::copy(base_path('lanes/screens/'.$path), $dir.'/'.$path);
                }
                $manifest = json_decode(ScreensCandidate::files($candidate)['package.json'], true, flags: JSON_THROW_ON_ERROR);
                $peers = [];
                foreach (['react', 'react-dom', 'zustand'] as $peer) {
                    $range = $manifest['peerDependencies'][$peer] ?? null;
                    if (! is_string($range) || $range === '') {
                        throw new RuntimeException('The screens candidate declares no '.$peer.' consumer range.');
                    }
                    $peers[$peer] = $range;
                }
                File::put($dir.'/package.json', json_encode(['name' => 'flabs-screens-consumer', 'private' => true, 'type' => 'module',
                    'dependencies' => [ScreensPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']), ...$peers]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                $optional = $manifest['peerDependencies']['@particle-academy/react-fancy'] ?? null;
                if (! is_string($optional) || $optional === '') {
                    throw new RuntimeException('The screens adapter declares no react-fancy consumer range.');
                }
                File::ensureDirectoryExists($dir.'/adapter');
                foreach (['ssr.mjs', 'dependency-guard.mjs'] as $path) {
                    File::copy($dir.'/'.$path, $dir.'/adapter/'.$path);
                }
                File::put($dir.'/adapter/package.json', json_encode(['name' => 'flabs-screens-adapter-consumer', 'private' => true, 'type' => 'module',
                    'dependencies' => [ScreensPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']), ...$peers,
                        '@particle-academy/react-fancy' => $optional]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
                $this->installAndBuild($dir, $say);
                ScreensCandidate::verifyInstalled($dir, $candidate);
                ScreensCandidate::verifyInstalled($dir.'/adapter', $candidate);
                if (! is_file($dir.'/dist/index.html')) {
                    throw new RuntimeException('The screens consumer build produced no index.html.');
                }
                $info = ['key' => $key, 'candidate' => $candidate, 'candidates' => [ScreensPackages::REPO => $candidate],
                    'built_at' => now()->toIso8601String(), 'modules_sha256' => $this->modulesHash($dir, $candidate),
                    'adapter_modules_sha256' => $this->modulesHash($dir.'/adapter', $candidate)];
                $info = ScreensSources::record($dir, $info);
                File::put($dir.'/.fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            }
            ScreensCandidate::verifyInstalled($dir, $candidate);
            ScreensCandidate::verifyInstalled($dir.'/adapter', $candidate);
            LabGc::touch($dir);

            return $info + ['dir' => $dir];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function installAndBuild(string $dir, callable $say): void
    {
        $this->step($dir, 'npm install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'], $say);
        $this->step($dir, 'vite build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', '--config', base_path('lanes/screens/vite.config.mjs')], $say,
            ['SCREENS_APP_ROOT' => $dir.'/app', 'SCREENS_OUT' => $dir.'/dist']);
        $this->step($dir.'/adapter', 'npm install optional adapter', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'], $say);
    }

    private function step(string $dir, string $label, array $command, callable $say, array $extra = []): void
    {
        $say('screens fixture: '.$label);
        $process = new Process($command, $dir, array_replace(KitProcessEnv::make($dir.'/unused.sqlite'), $extra), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::append($dir.'/build.log', "\n### {$label}\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed($label, $dir.'/build.log', trim(substr($process->getErrorOutput() ?: $process->getOutput(), -1500)));
        }
    }

    private function modulesHash(string $dir, array $candidate): string
    {
        return (new FixtureCandidateHistory($dir))->snapshot(['ecosystem' => 'npm', 'kind' => 'isolated-npm',
            'name' => $candidate['name'], 'commit' => $candidate['commit'], 'path' => $dir.'/node_modules'])['sha256'];
    }
}
