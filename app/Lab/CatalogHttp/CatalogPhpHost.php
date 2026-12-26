<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

final class CatalogPhpHost
{
    public static function selected(): array
    {
        return AdvisorCandidates::selected([CatalogPackages::PHP_REPO])[CatalogPackages::PHP_REPO];
    }

    public function prepare(string $directory): array
    {
        $candidate = self::selected();
        if (file_exists($directory) || is_link($directory)) {
            throw new RuntimeException('Existing catalog Laravel host evidence is preserved.');
        }
        $package = json_decode(File::get($candidate['path'].'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        // Use the same immutable package-repository shape as the standalone
        // hash-chain host; this app resolves and owns its entire vendor tree.
        unset($package['source']);
        $package['version'] = $candidate['version'];
        $package['dist'] = ['type' => 'path', 'url' => $candidate['path'], 'reference' => $candidate['commit']];
        $package['transport-options'] = ['symlink' => false];
        File::ensureDirectoryExists($directory);
        File::put($directory.'/composer.json', json_encode(['name' => 'flabs/catalog-laravel-consumer', 'type' => 'project',
            'require' => ['php' => '^8.4', CatalogPackages::PHP_NAME => $candidate['version']],
            'repositories' => [['type' => 'package', 'package' => $package]],
            'minimum-stability' => 'stable', 'prefer-stable' => true, 'config' => ['allow-plugins' => false]], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        $process = new Process([(string) config('lab.kit_site.composer'), 'update', '--no-dev', '--no-scripts', '--no-plugins', '--no-progress', '--no-interaction', '--prefer-dist'],
            $directory, KitProcessEnv::make($directory.'/consumer.sqlite'), null, (int) config('lab.kit_site.build_timeout'));
        $process->run();
        File::put($directory.'/install.log', 'exit '.var_export($process->getExitCode(), true)."\n".$process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new RuntimeException('The isolated catalog Laravel install failed; see install.log.');
        }
        $fixture = ['dir' => $directory, 'candidate' => $candidate];
        self::verify($fixture);
        if (self::selected() !== $candidate) {
            throw new RuntimeException('The catalog Laravel selection changed during the build.');
        }

        return $fixture;
    }

    public static function verify(array $fixture): void
    {
        $candidate = $fixture['candidate'];
        $name = CatalogPackages::PHP_NAME;
        $root = $fixture['dir'].'/vendor/'.$name;
        if (is_link($root) || self::files($root) !== $candidate['files']) {
            throw new RuntimeException('Installed catalog Laravel bytes differ from the exact selected artifact.');
        }
        foreach (['composer.lock' => 'packages', 'vendor/composer/installed.json' => 'packages'] as $file => $key) {
            $data = json_decode(File::get($fixture['dir'].'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $rows = array_values(array_filter($data[$key] ?? [], static fn ($row) => $row['name'] === $name));
            if (count($rows) !== 1 || ($rows[0]['dist']['reference'] ?? $rows[0]['source']['reference'] ?? null) !== $candidate['commit']) {
                throw new RuntimeException('The catalog Laravel dependency ledger has the wrong commit.');
            }
        }
    }

    private static function files(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isLink() || ! $file->isFile()) {
                throw new RuntimeException('A catalog Laravel module is linked or not a regular file.');
            }
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = hash_file('sha256', $file->getPathname());
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
