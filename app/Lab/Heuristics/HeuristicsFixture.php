<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Released browser peers in a fresh per-run directory; no candidate or shared install is changed. */
final class HeuristicsFixture
{
    public function prepare(string $directory): array
    {
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing heuristics fixture evidence is preserved; choose a fresh run directory.');
        }
        File::ensureDirectoryExists($directory);
        $versions = ['@particle-academy/fancy-heuristics-js' => '0.4.0', '@particle-academy/fancy-pixel' => '0.6.0'];
        File::put($directory.'/package.json', json_encode(['name' => 'flabs-heuristics-browser', 'private' => true, 'dependencies' => $versions], JSON_THROW_ON_ERROR));
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund', '--omit=optional'],
            $directory, KitProcessEnv::make($directory.'/unused.sqlite'), null, (int) config('lab.heuristics_python.prepare_timeout'));
        $process->run();
        File::put($directory.'/install.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The released heuristics browser fixtures did not install; see install.log.');
        }
        $lock = json_decode((string) File::get($directory.'/package-lock.json'), true, flags: JSON_THROW_ON_ERROR);
        $installed = [];
        foreach ($versions as $name => $version) {
            $path = $directory.'/node_modules/'.$name;
            $manifest = json_decode((string) File::get($path.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
            $entry = $lock['packages']['node_modules/'.$name] ?? [];
            if (($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== $version || ($entry['version'] ?? null) !== $version
                || ! str_starts_with((string) ($entry['resolved'] ?? ''), 'https://registry.npmjs.org/')
                || ! str_starts_with((string) ($entry['integrity'] ?? ''), 'sha512-') || ! is_file($path.'/dist/index.js')) {
                throw new RuntimeException('The browser fixture did not resolve its exact released '.$name.' package.');
            }
            $installed[$name] = ['version' => $version, 'integrity' => $entry['integrity'], 'entry_sha256' => hash_file('sha256', $path.'/dist/index.js')];
        }

        return ['dir' => $directory, 'packages' => $installed];
    }
}
