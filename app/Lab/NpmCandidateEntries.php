<?php

declare(strict_types=1);

namespace App\Lab;

use PharData;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** Inspect npm's original artifact without extracting it or running package code. */
final class NpmCandidateEntries
{
    public static function assertPacked(string $destination, array $pack, string $name): void
    {
        $filename = $pack['filename'] ?? null;
        if (! is_string($filename) || $filename === '' || basename($filename) !== $filename
            || str_contains($filename, '\\') || str_contains($filename, ':') || preg_match('/[\x00-\x1f\x7f]/', $filename) === 1) {
            throw new RuntimeException('npm pack returned an unsafe candidate filename.');
        }
        $path = $destination.'/'.$filename;
        $integrity = $pack['integrity'] ?? null;
        if (! is_file($path) || is_link($path) || ! is_string($integrity)
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $path, true)), $integrity)) {
            throw new RuntimeException('The packed npm candidate differs from its reported integrity.');
        }
        try {
            $archive = new PharData($path);
            $entry = $archive['package/package.json'];
            if (! $entry->isFile() || $entry->isLink()) {
                throw new RuntimeException('The packed manifest is not a regular file.');
            }
            $manifest = json_decode($entry->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException('Cannot read the packed npm candidate manifest.', previous: $error);
        }
        if (! is_array($manifest) || ($manifest['name'] ?? null) !== $name || ($pack['name'] ?? null) !== $name
            || ($manifest['version'] ?? null) !== ($pack['version'] ?? null)) {
            throw new RuntimeException('The packed npm candidate name/version differs from its selection.');
        }
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (! str_starts_with($path, $prefix) || ! $file->isFile() || $file->isLink()) {
                throw new RuntimeException('The packed npm candidate contains an unsupported entry.');
            }
            $relative = substr($path, strlen($prefix));
            self::localPath($relative);
            $files[$relative] = true;
        }
        foreach (['main', 'module', 'types', 'typings'] as $field) {
            if (isset($manifest[$field])) {
                self::target($manifest[$field], $field, $files, $name, legacy: $field === 'main');
            }
        }
        foreach (['exports', 'bin'] as $field) {
            if (isset($manifest[$field])) {
                self::targets($manifest[$field], $field, $files, $name);
            }
        }
        $browser = $manifest['browser'] ?? null;
        if (is_string($browser)) {
            self::target($browser, 'browser', $files, $name);
        } elseif (is_array($browser)) {
            // A browser map may replace a dependency by another package, or
            // disable it with false. Only local replacement files are entries.
            foreach ($browser as $target) {
                if (is_string($target) && str_starts_with($target, '.')) {
                    self::target($target, 'browser', $files, $name);
                }
            }
        }
    }

    private static function targets(mixed $value, string $field, array $files, string $name): void
    {
        if ($value === null) {
            return; // An explicitly blocked export has no file.
        }
        if (is_array($value)) {
            foreach ($value as $target) {
                self::targets($target, $field, $files, $name);
            }

            return;
        }
        self::target($value, $field, $files, $name);
    }

    private static function target(mixed $target, string $field, array $files, string $name, bool $legacy = false): void
    {
        if (! is_string($target)) {
            throw new RuntimeException("The npm candidate {$name} has an invalid {$field} entry.");
        }
        $path = str_starts_with($target, './') ? substr($target, 2) : $target;
        if ($legacy) {
            $path = rtrim($path, '/');
        }
        self::localPath($path);
        $alternatives = [$path];
        if ($legacy) {
            foreach (['.js', '.json', '.node', '/index.js', '/index.json', '/index.node'] as $suffix) {
                $alternatives[] = rtrim($path, '/').$suffix;
            }
        }
        foreach ($alternatives as $candidate) {
            if (isset($files[$candidate])) {
                return;
            }
            if ($field === 'exports' && str_contains($candidate, '*')) {
                $pattern = '~\A'.str_replace('\*', '.*', preg_quote($candidate, '~')).'\z~D';
                foreach ($files as $file => $_) {
                    if (preg_match($pattern, $file) === 1) {
                        return;
                    }
                }
            }
        }
        throw new RuntimeException("The npm candidate {$name} is missing its {$field} entry file {$target}. Build the candidate before selecting it; shared dependencies and candidate selection were not changed.");
    }

    private static function localPath(string $path): void
    {
        if ($path === '' || preg_match('~[\\\\:\x00-\x1f\x7f]~', $path) === 1
            || array_intersect(explode('/', $path), ['', '.', '..']) !== []) {
            throw new RuntimeException('The npm candidate entry path is not a package-local file: '.$path);
        }
    }
}
