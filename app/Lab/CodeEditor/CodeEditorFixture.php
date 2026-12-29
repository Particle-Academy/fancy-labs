<?php

declare(strict_types=1);

namespace App\Lab\CodeEditor;

use App\Lab\KitSite\KitSiteHost;
use App\Lab\KitSite\SiteCandidateHistory;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

final class CodeEditorFixture
{
    public const REPO = 'fancy-code';

    public const NAME = '@particle-academy/fancy-code';

    public static function selected(): array
    {
        $host = new KitSiteHost;
        $entry = $host->candidates()[self::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? 'npm') !== 'npm'
            || ($entry['name'] ?? null) !== self::NAME || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['version'] ?? null) || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball'])
            || ($entry['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true))) {
            throw new RuntimeException('Select an exact fancy-code candidate with --into=site-project before this test.');
        }
        (new SiteCandidateHistory($host->root()))->snapshot($entry);

        return $entry;
    }

    public static function modules(string $directory, array $candidate): array
    {
        $package = $directory.'/node_modules/'.self::NAME;
        $manifest = json_decode(File::get($package.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(File::get($directory.'/node_modules/.package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $actual = $lock['packages']['node_modules/'.self::NAME] ?? [];
        if (($manifest['name'] ?? null) !== self::NAME || ($manifest['version'] ?? null) !== $candidate['version']
            || ($actual['version'] ?? null) !== $candidate['version'] || ($actual['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException('The installed code-editor package is not the retained candidate.');
        }
        $archive = new PharData($candidate['tarball']);
        if (! isset($archive['package/package.json']) || hash('sha256', $archive['package/package.json']->getContent()) !== hash_file('sha256', $package.'/package.json')) {
            throw new RuntimeException('The installed code-editor manifest differs from the packed candidate.');
        }
        $expected = [];
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile() && preg_match('#/package/(dist/.*)$#', str_replace('\\', '/', $file->getPathname()), $match) === 1) {
                if ($file->isLink()) {
                    throw new RuntimeException('A linked code-editor module is not verifiable.');
                }
                $expected[$match[1]] = hash('sha256', $file->getContent());
            }
        }
        $modules = [];
        foreach (File::allFiles($package.'/dist', true) as $file) {
            $relative = 'dist/'.str_replace('\\', '/', $file->getRelativePathname());
            if ($file->isLink() || ! isset($archive['package/'.$relative]) || ! $archive['package/'.$relative]->isFile()
                || $archive['package/'.$relative]->isLink()
                || hash('sha256', $archive['package/'.$relative]->getContent()) !== hash_file('sha256', $file->getPathname())) {
                throw new RuntimeException('Installed code-editor bytes differ from the packed candidate.');
            }
            $modules[$relative] = hash_file('sha256', $file->getPathname());
        }
        foreach (['dist/index.js', 'dist/styles.css'] as $entry) {
            if (! isset($modules[$entry])) {
                throw new RuntimeException('The code-editor candidate is missing '.$entry);
            }
        }
        ksort($modules);
        ksort($expected);
        if ($modules !== $expected) {
            throw new RuntimeException('A packed code-editor module is missing from the installed tree.');
        }

        return $modules;
    }

    public static function bundles(string $directory): array
    {
        if (! is_file($directory.'/dist/index.html')) {
            throw new RuntimeException('The code-editor consumer has no built entry.');
        }
        $files = [];
        foreach (File::allFiles($directory.'/dist', true) as $file) {
            if ($file->isLink()) {
                throw new RuntimeException('A linked browser bundle is not verifiable.');
            }
            $files[str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        ksort($files);

        return $files;
    }

    public static function loadedModules(string $directory, array $modules): array
    {
        $file = $directory.'/dist/code-editor-modules.json';
        $loaded = is_file($file) ? json_decode(File::get($file), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($loaded) || ! isset($loaded['dist/index.js'])) {
            throw new RuntimeException('The browser bundle did not load the verified editor entry.');
        }
        foreach ($loaded as $path => $hash) {
            if (! is_string($hash) || ! isset($modules[$path]) || ! hash_equals($modules[$path], $hash)) {
                throw new RuntimeException('A bundled editor module came from outside the verified candidate bytes.');
            }
        }

        return $loaded;
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing code-editor evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        $spec = json_decode(File::get(base_path('lanes/code-editor/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-code-editor-consumer', 'private' => true, 'type' => 'module',
            'dependencies' => [self::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']), ...$spec['peer_dependencies']]], JSON_THROW_ON_ERROR));
        foreach (File::allFiles(base_path('lanes/code-editor/host'), true) as $file) {
            $target = $directory.'/'.$file->getRelativePathname();
            File::ensureDirectoryExists(dirname($target));
            File::copy($file->getPathname(), $target);
        }
        $run = static function (string $name, array $command) use ($directory): void {
            $process = new Process($command, $directory, KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true', 'FLABS_EDITOR_BUILD_ROOT' => base_path()]), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::put($directory.'/'.$name.'.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
            if (! $process->isSuccessful()) {
                throw new RuntimeException('The code-editor consumer '.$name.' failed; see '.$name.'.log.');
            }
        };
        $run('install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund']);
        $modules = self::modules($directory, $candidate);
        $run('build', [(string) config('lab.lanes.node'), base_path('node_modules/vite/bin/vite.js'), 'build', $directory, '--config', $directory.'/vite.config.mjs']);
        self::loadedModules($directory, $modules);
        if (self::modules($directory, $candidate) !== $modules || self::selected() !== $candidate) {
            throw new RuntimeException('The code-editor candidate changed during the consumer build.');
        }

        return ['dir' => $directory, 'candidate' => $candidate, 'modules' => $modules, 'bundles' => self::bundles($directory)];
    }
}
