<?php

declare(strict_types=1);

namespace LabChartMail;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use RuntimeException;

/** The same byte and ledger checks run before capture, in the worker and at settlement. */
final class Provenance
{
    public const PACKAGES = ['fancy-cms' => 'particle-academy/fancy-cms', 'fine-print' => 'particle-academy/fine-print'];

    public static function json(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($data)) {
            throw new RuntimeException('Missing chart-mail provenance: '.basename($file).'.');
        }

        return $data;
    }

    public static function files(string $root): array
    {
        $files = [];
        $normal = static fn (string $p): string => PHP_OS_FAMILY === 'Windows'
            ? strtolower(rtrim(str_replace('\\', '/', $p), '/')) : rtrim(str_replace('\\', '/', $p), '/');
        $walk = static function (string $relative) use (&$walk, &$files, $root, $normal): void {
            foreach (scandir($root.'/'.$relative) ?: [] as $name) {
                if (in_array($name, ['.', '..', '.git'], true)) {
                    continue;
                }
                $key = $relative.$name;
                $file = $root.'/'.$key;
                $real = realpath($file);
                if ($real === false || ! str_starts_with($normal($real), $normal($root).'/')
                    || (is_dir($file) && (is_link($file) || $normal($real) !== $normal($file)))) {
                    throw new RuntimeException('Chart-mail package source is missing, linked or escaping.');
                }
                if (is_dir($file)) {
                    $walk($key.'/');
                } elseif (is_file($file)) {
                    $files[$key] = hash_file('sha256', $file);
                } else {
                    throw new RuntimeException('Chart-mail package source contains a special file.');
                }
            }
        };
        if (! is_dir($root)) {
            throw new RuntimeException('Chart-mail package source is absent.');
        }
        $walk('');
        ksort($files);

        return $files;
    }

    /** Preserve distribution file-link topology in addition to target content hashes. */
    public static function links(string $root): array
    {
        self::files($root);
        $links = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isLink()) {
                $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen(rtrim(str_replace('\\', '/', $root), '/')) + 1);
                // SplFileInfo resolves the target to an absolute name on Windows.
                // Bind its verified package-relative destination so publishing .building is stable.
                $target = str_replace('\\', '/', (string) realpath($file->getPathname()));
                $links[$relative] = substr($target, strlen(rtrim(str_replace('\\', '/', $root), '/')) + 1);
            }
        }
        ksort($links);

        return $links;
    }

    /** Seal only after Composer succeeded; selected records are compared, never relabelled. */
    public static function packages(string $host, array $selected): array
    {
        $packages = [];
        foreach (self::PACKAGES as $repo => $name) {
            $lock = self::one(self::json($host.'/composer.lock')['packages'] ?? [], $name);
            $installed = self::one(self::json($host.'/vendor/composer/installed.json')['packages'] ?? [], $name);
            $reference = $lock['source']['reference'] ?? $lock['dist']['reference'] ?? null;
            $actual = $installed['source']['reference'] ?? $installed['dist']['reference'] ?? null;
            $files = self::files($host.'/vendor/'.$name);
            if (! is_string($reference) || preg_match('/^[0-9a-f]{40}$/D', $reference) !== 1 || $reference !== $actual
                || ltrim($lock['version'], 'v') !== ltrim($installed['version'], 'v')) {
                throw new RuntimeException('Chart-mail installed and locked package identity differ: '.$name.'.');
            }
            if (isset($selected[$repo])) {
                $record = $selected[$repo];
                foreach ([$lock, $installed] as $ledger) {
                    if (($ledger['dist']['type'] ?? null) !== 'path' || ($ledger['dist']['url'] ?? null) !== $record['path']
                        || ($ledger['dist']['reference'] ?? null) !== $record['commit'] || isset($ledger['source'])
                        || ltrim($ledger['version'], 'v') !== $record['version']) {
                        throw new RuntimeException('Chart-mail selected package was replaced by a released or different install: '.$name.'.');
                    }
                }
                if ($files !== $record['files']) {
                    throw new RuntimeException('Chart-mail selected package bytes differ: '.$name.'.');
                }
            }
            $packages[$repo] = ['name' => $name, 'version' => ltrim($lock['version'], 'v'), 'commit' => $reference,
                'selected' => isset($selected[$repo]), 'files' => $files, 'links' => self::links($host.'/vendor/'.$name)];
        }

        return $packages;
    }

    public static function installed(string $host): array
    {
        $marker = self::json($host.'/.chart-mail-host.json');
        if (self::json($host.'/lab-candidates.json') !== ($marker['candidates'] ?? null)) {
            throw new RuntimeException('Chart-mail candidate marker changed after build.');
        }
        foreach (['composer.json' => 'manifest_sha256', 'composer.lock' => 'lock_sha256'] as $file => $field) {
            if (! is_file($host.'/'.$file) || hash_file('sha256', $host.'/'.$file) !== ($marker[$field] ?? null)) {
                throw new RuntimeException('Chart-mail host manifest or lock changed.');
            }
        }
        $packages = self::packages($host, $marker['candidates'] ?? []);
        if ($packages !== ($marker['packages'] ?? null)) {
            throw new RuntimeException('Chart-mail host source bytes changed after build.');
        }

        return $packages;
    }

    public static function loaded(string $host, bool $drawn): array
    {
        $packages = self::installed($host);
        $proof = [];
        foreach (['fancy-cms' => 'FancyCms\\Charts\\ChartImage', ...($drawn ? ['fine-print' => 'FinePrint\\Render\\Drawing'] : [])] as $repo => $class) {
            if (! class_exists($class, false)) {
                throw new RuntimeException('Chart-mail operation code did not load: '.$class.'.');
            }
            $file = (new ReflectionClass($class))->getFileName();
            $root = str_replace('\\', '/', (string) realpath($host.'/vendor/'.self::PACKAGES[$repo]));
            $actual = str_replace('\\', '/', (string) realpath($file ?: ''));
            $relative = substr($actual, strlen($root) + 1);
            if (! str_starts_with($actual, $root.'/') || ! isset($packages[$repo]['files'][$relative])
                || hash_file('sha256', $file) !== $packages[$repo]['files'][$relative]) {
                throw new RuntimeException('Chart-mail loaded operation came from outside the verified package bytes.');
            }
            $proof[$repo] = ['commit' => $packages[$repo]['commit'], 'file' => $relative, 'sha256' => $packages[$repo]['files'][$relative]];
        }

        return $proof;
    }

    private static function one(array $packages, string $name): array
    {
        $found = array_values(array_filter($packages, static fn (array $p): bool => ($p['name'] ?? null) === $name));
        if (count($found) !== 1) {
            throw new RuntimeException('Chart-mail package identity is missing or repeated: '.$name.'.');
        }

        return $found[0];
    }
}
