<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\KitSite\KitProcessEnv;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use PharData;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Install the packed artifact in a fresh consumer, never into shared node_modules. */
final class CollectorFixture
{
    public const BUNDLES = ['npm' => 'dist/index.js', 'script' => 'dist/fancy-heuristics.global.min.js'];

    public static function selected(): array
    {
        $entry = (new CandidateInstaller)->state()[CollectorPackages::REPO] ?? null;
        if (! is_array($entry) || ($entry['ecosystem'] ?? null) !== 'npm' || ($entry['kind'] ?? null) !== 'fixture-tarball'
            || ($entry['name'] ?? null) !== CollectorPackages::NAME || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1) {
            throw new RuntimeException('Install an exact fancy-heuristics-js candidate before running the collector test.');
        }
        $snapshot = (new FixtureCandidateHistory((new SidecarCandidates)->root(CollectorPackages::REPO)))->snapshot($entry);
        if (($entry['artifact'] ?? null) !== $snapshot || ! is_string($entry['integrity'] ?? null)
            || 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)) !== $entry['integrity']) {
            throw new RuntimeException('The retained collector candidate bytes or integrity changed.');
        }

        return $entry;
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing collector fixture evidence is preserved.');
        }
        File::ensureDirectoryExists($directory);
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-heuristics-collector', 'private' => true, 'type' => 'module',
            'dependencies' => [CollectorPackages::NAME => 'file:'.str_replace('\\', '/', $candidate['tarball'])]], JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund', '--omit=optional'],
            $directory, KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::put($directory.'/install.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The collector consumer did not install; see install.log.');
        }
        $path = $directory.'/node_modules/'.CollectorPackages::NAME;
        $manifest = json_decode(File::get($path.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        $lock = json_decode(File::get($directory.'/node_modules/.package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $installed = $lock['packages']['node_modules/'.CollectorPackages::NAME] ?? [];
        if (($manifest['name'] ?? null) !== CollectorPackages::NAME || ($manifest['version'] ?? null) !== $candidate['version']
            || ($installed['version'] ?? null) !== $candidate['version'] || ($installed['integrity'] ?? null) !== $candidate['integrity']) {
            throw new RuntimeException('The installed collector differs from its exact retained artifact.');
        }
        $bundles = $modules = [];
        $archive = new PharData($candidate['tarball']);
        foreach (glob($path.'/dist/*.js') as $module) {
            $relative = 'dist/'.basename($module);
            $packed = $archive['package/'.$relative];
            if (! $packed->isFile() || $packed->isLink() || hash('sha256', $packed->getContent()) !== hash_file('sha256', $module)) {
                throw new RuntimeException('The installed collector module differs from its packed bytes.');
            }
            $modules[$relative] = ['sha256' => hash_file('sha256', $module), 'bytes' => filesize($module)];
        }
        foreach (self::BUNDLES as $key => $file) {
            if (! is_file($path.'/'.$file)) {
                throw new RuntimeException('The installed collector has no '.$file.'.');
            }
            $bundles[$key] = ['file' => $file, 'sha256' => hash_file('sha256', $path.'/'.$file), 'bytes' => filesize($path.'/'.$file)];
        }
        if (self::selected() !== $candidate) {
            throw new RuntimeException('The collector candidate changed during installation.');
        }

        return ['dir' => $directory, 'candidate' => $candidate, 'bundles' => $bundles, 'modules' => $modules,
            'identity' => array_intersect_key($candidate, array_flip(['name', 'version', 'commit', 'integrity'])),
            'script_has_import' => preg_match('/\bimport\s*(?:\(|[\{\*\x22\x27])/', File::get($path.'/'.self::BUNDLES['script'])) === 1];
    }
}
