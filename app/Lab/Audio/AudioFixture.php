<?php

declare(strict_types=1);

namespace App\Lab\Audio;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

final class AudioFixture
{
    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[AudioPackages::REPO] ?? null;
        if (! is_array($entry) || ($entry['kind'] ?? null) !== 'fixture-tarball' || ($entry['ecosystem'] ?? null) !== 'npm'
            || ($entry['name'] ?? null) !== AudioPackages::NAME || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball'])
            || ($entry['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true))) {
            throw new RuntimeException('Install an exact packed fancy-audio candidate before this test.');
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory((new SidecarCandidates)->root(AudioPackages::REPO)))->snapshot($entry)) {
            throw new RuntimeException('The retained fancy-audio artifact changed.');
        }

        return $entry;
    }

    public static function modules(string $directory, array $candidate): array
    {
        $package = $directory.'/node_modules/'.AudioPackages::NAME;
        $manifest = json_decode(File::get($package.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(File::get($directory.'/node_modules/.package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $actual = $lock['packages']['node_modules/'.AudioPackages::NAME] ?? [];
        if (($manifest['name'] ?? null) !== AudioPackages::NAME || ($manifest['version'] ?? null) !== $candidate['version']
            || ($actual['version'] ?? null) !== $candidate['version'] || ($actual['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException('The installed audio package is not the retained candidate.');
        }
        $archive = new PharData($candidate['tarball']);
        if (! isset($archive['package/package.json']) || hash('sha256', $archive['package/package.json']->getContent()) !== hash_file('sha256', $package.'/package.json')) {
            throw new RuntimeException('The installed audio manifest differs from the packed candidate.');
        }
        $expected = [];
        foreach (new \RecursiveIteratorIterator($archive) as $file) {
            if ($file->isFile() && preg_match('#/package/(dist/.*)$#', str_replace('\\', '/', $file->getPathname()), $match) === 1) {
                if ($file->isLink()) {
                    throw new RuntimeException('A linked audio module is not verifiable.');
                }
                $expected[$match[1]] = hash('sha256', $file->getContent());
            }
        }
        $modules = [];
        foreach (File::allFiles($package.'/dist', true) as $file) {
            $relative = 'dist/'.str_replace('\\', '/', $file->getRelativePathname());
            if (is_link($file->getPathname()) || ! isset($archive['package/'.$relative]) || ! $archive['package/'.$relative]->isFile()
                || $archive['package/'.$relative]->isLink()
                || hash('sha256', $archive['package/'.$relative]->getContent()) !== hash_file('sha256', $file->getPathname())) {
                throw new RuntimeException('Installed audio bytes differ from the packed candidate.');
            }
            $modules[$relative] = hash_file('sha256', $file->getPathname());
        }
        foreach (['dist/index.js', 'dist/analysis.js', 'dist/modulate.js', 'dist/worklet.js'] as $entry) {
            if (! isset($modules[$entry])) {
                throw new RuntimeException('The audio candidate is missing '.$entry);
            }
        }
        ksort($modules);
        ksort($expected);
        if ($modules !== $expected) {
            throw new RuntimeException('A packed audio module is missing from the installed tree.');
        }

        return $modules;
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing audio evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        $spec = json_decode(File::get(base_path('lanes/audio-consumer/scenarios.json')), true, flags: JSON_THROW_ON_ERROR);
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-audio-consumer', 'private' => true, 'type' => 'module',
            'dependencies' => [AudioPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball']), ...$spec['peer_dependencies']]], JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'],
            $directory, KitProcessEnv::make($directory.'/unused.sqlite', ['NPM_CONFIG_IGNORE_SCRIPTS' => 'true']), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::put($directory.'/install.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The audio consumer install failed; see install.log.');
        }
        File::copy(base_path('lanes/audio-consumer/page.mjs'), $directory.'/page.mjs');
        $modules = self::modules($directory, $candidate);
        if (self::selected() !== $candidate) {
            throw new RuntimeException('The selected audio artifact changed during installation.');
        }

        return ['dir' => $directory, 'candidate' => $candidate, 'modules' => $modules, 'page_sha256' => hash_file('sha256', $directory.'/page.mjs')];
    }
}
