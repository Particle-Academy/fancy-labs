<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PwaFixture
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[PwaPackages::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'fixture-tarball' || ($entry['ecosystem'] ?? null) !== 'npm'
            || ($entry['name'] ?? null) !== PwaPackages::NAME || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball'])
            || ($entry['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true))) {
            throw new RuntimeException('Install an exact packed fancy-pwa candidate before this test.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory((new SidecarCandidates)->root(PwaPackages::REPO)))->snapshot($entry)) {
            throw new RuntimeException('The retained fancy-pwa artifact changed.');
        }

        return $entry;
    }

    public static function modules(string $directory, array $candidate): array
    {
        $package = $directory.'/node_modules/'.PwaPackages::NAME;
        $manifest = json_decode(File::get($package.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(File::get($directory.'/node_modules/.package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $actual = $lock['packages']['node_modules/'.PwaPackages::NAME] ?? [];
        if (($manifest['name'] ?? null) !== PwaPackages::NAME || ($manifest['version'] ?? null) !== $candidate['version']
            || ($actual['version'] ?? null) !== $candidate['version'] || ($actual['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException('The installed pwa package is not the retained candidate.');
        }
        $archive = new PharData($candidate['tarball']);
        if (! isset($archive['package/package.json']) || hash('sha256', $archive['package/package.json']->getContent()) !== hash_file('sha256', $package.'/package.json')) {
            throw new RuntimeException('The installed pwa manifest differs from the packed candidate.');
        }
        $expected = [];
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile() && preg_match('#/package/(dist/.*)$#', str_replace('\\', '/', $file->getPathname()), $match) === 1) {
                if ($file->isLink()) {
                    throw new RuntimeException('A linked pwa module is not verifiable.');
                }
                $expected[$match[1]] = hash('sha256', $file->getContent());
            }
        }
        $modules = [];
        foreach (File::allFiles($package.'/dist', true) as $file) {
            $relative = 'dist/'.str_replace('\\', '/', $file->getRelativePathname());
            if (! isset($archive['package/'.$relative]) || ! $archive['package/'.$relative]->isFile()
                || $archive['package/'.$relative]->isLink()
                || hash('sha256', $archive['package/'.$relative]->getContent()) !== hash_file('sha256', $file->getPathname())) {
                throw new RuntimeException('Installed pwa bytes differ from the packed candidate.');
            }
            $modules[$relative] = hash_file('sha256', $file->getPathname());
        }
        foreach (['dist/index.js', 'dist/vite.js', 'dist/sw.js'] as $entry) {
            if (! isset($modules[$entry])) {
                throw new RuntimeException('The pwa candidate is missing '.$entry);
            }
        }
        ksort($modules);
        ksort($expected);
        if ($modules !== $expected) {
            throw new RuntimeException('A packed pwa module is missing from the installed tree.');
        }

        return $modules;
    }

    public static function bundles(string $directory): array
    {
        $files = [];
        foreach (['build-a', 'build-b'] as $build) {
            if (! is_file($directory.'/'.$build.'/index.html') || ! is_file($directory.'/'.$build.'/sw.js')
                || ! is_file($directory.'/'.$build.'/manifest.webmanifest')) {
                throw new RuntimeException('The PWA consumer is missing its production build or plugin outputs.');
            }
            foreach (File::allFiles($directory.'/'.$build, true) as $file) {
                if ($file->isLink()) {
                    throw new RuntimeException('A linked browser bundle is not verifiable.');
                }
                $files[$build.'/'.str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
            }
        }

        ksort($files);

        return $files;
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing pwa evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        $spec = json_decode(File::get(base_path('lanes/pwa/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-pwa-consumer', 'private' => true, 'type' => 'module',
            'dependencies' => [PwaPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']), ...$spec['peer_dependencies']]], JSON_THROW_ON_ERROR));
        foreach (File::allFiles(base_path('lanes/pwa/host'), true) as $file) {
            $target = $directory.'/'.$file->getRelativePathname();
            File::ensureDirectoryExists(dirname($target));
            File::copy($file->getPathname(), $target);
        }
        $run = static function (string $name, array $command, array $extra = []) use ($directory): void {
            $process = new Process($command, $directory, KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true', ...$extra]), null, (int) config('lab.kit_site.build_timeout'));
            $process->run();
            File::put($directory.'/'.$name.'.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
            if (! $process->isSuccessful()) {
                throw new RuntimeException('The pwa consumer '.$name.' failed; see '.$name.'.log.');
            }
        };
        $run('install', [(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund']);
        $modules = self::modules($directory, $candidate);
        foreach (['build-a', 'build-b'] as $build) {
            $run($build, [(string) config('lab.lanes.node'), $directory.'/node_modules/vite/bin/vite.js', 'build', $directory,
                '--config', $directory.'/vite.config.mjs', '--outDir', $directory.'/'.$build],
                ['VITE_BUILD_TAG' => $build, 'VITE_PWA_POLL_INTERVAL' => (string) config('lab.pwa.poll_interval')]);
        }
        if (self::modules($directory, $candidate) !== $modules || self::selected() !== $candidate) {
            throw new RuntimeException('The pwa candidate changed during the consumer build.');
        }

        return ['dir' => $directory, 'candidate' => $candidate, 'modules' => $modules, 'bundles' => self::bundles($directory)];
    }
}
