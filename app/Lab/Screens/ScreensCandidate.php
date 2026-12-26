<?php

declare(strict_types=1);

namespace App\Lab\Screens;

use App\Lab\Certify\CandidateInstaller;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\SafePaths;
use FilesystemIterator;
use PharData;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;

/** Only the selected immutable artifact can identify code measured by this lane. */
final class ScreensCandidate
{
    public static function selected(): ?array
    {
        $state = (new CandidateInstaller)->state();
        if (! array_key_exists(ScreensPackages::REPO, $state)) {
            return null;
        }
        if (! is_array($state[ScreensPackages::REPO])) {
            throw new RuntimeException('The selected screens candidate is malformed; fallback refused.');
        }

        return self::verify($state[ScreensPackages::REPO]);
    }

    public static function verify(array $entry): array
    {
        $path = $entry['tarball'] ?? null;
        if (($entry['ecosystem'] ?? null) !== 'npm' || ($entry['kind'] ?? null) !== 'fixture-tarball'
            || ($entry['name'] ?? null) !== ScreensPackages::NAME || ! is_string($entry['commit'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', $entry['commit']) !== 1 || ! is_string($path) || ! is_file($path)
            || ! is_string($entry['integrity'] ?? null)
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $path, true)), $entry['integrity'])) {
            throw new RuntimeException('The selected screens artifact is missing or differs from its recorded identity; fallback refused.');
        }
        $history = new FixtureCandidateHistory(ScreensPackages::config()['root'].'/candidates');
        if (($entry['artifact'] ?? null) !== $history->snapshot($entry)) {
            throw new RuntimeException('The selected screens artifact has no matching retained byte fingerprint.');
        }
        try {
            $archive = new PharData($path);
            $manifest = json_decode($archive['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable $error) {
            throw new RuntimeException('Cannot read the selected screens packed manifest.', previous: $error);
        }
        if (($manifest['name'] ?? null) !== ScreensPackages::NAME || ! is_string($manifest['version'] ?? null)
            || $manifest['version'] !== ($entry['version'] ?? null)) {
            throw new RuntimeException('The selected screens name/version differs from its packed manifest.');
        }

        return array_intersect_key($entry, array_flip(['ecosystem', 'kind', 'name', 'commit', 'tarball', 'integrity', 'version', 'artifact']));
    }

    public static function files(array $entry): array
    {
        $entry = self::verify($entry);
        $archive = new PharData($entry['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
            $parts = explode('/', $relative);
            if ($relative === '' || $file->isLink() || ! $file->isFile() || in_array('..', $parts, true)
                || in_array('.', $parts, true) || in_array('', $parts, true) || preg_match('~[:\x00-\x1f]~', $relative)
                || $parts[0] === 'node_modules') {
                throw new RuntimeException('An unsafe screens archive entry prevents a private fixture.');
            }
            $files[$relative] = $file->getContent();
        }
        if (! isset($files['package.json'])) {
            throw new RuntimeException('The selected screens archive has no package.json.');
        }

        return $files;
    }

    public static function verifyInstalled(string $runtime, array $entry): void
    {
        $entry = self::verify($entry);
        $root = $runtime.'/node_modules/'.ScreensPackages::NAME;
        if ((new SafePaths($runtime))->contained($root) === null || ! is_dir($root)) {
            throw new RuntimeException('The screens installation leaves its private runtime.');
        }
        $expected = str_replace('\\', '/', $root.'/package.json');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($runtime.'/node_modules', FilesystemIterator::SKIP_DOTS)) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if ($file->getFilename() === 'package.json' && str_ends_with($path, '/node_modules/'.ScreensPackages::NAME.'/package.json') && $path !== $expected) {
                throw new RuntimeException('Multiple screens copies prevent identifying the executed commit from browser package names.');
            }
        }
        $safe = new SafePaths($root);
        foreach (self::files($entry) as $path => $bytes) {
            $file = $root.'/'.$path;
            if ($safe->contained($file) === null || ! is_file($file) || ! hash_equals(hash('sha256', $bytes), (string) hash_file('sha256', $file))) {
                throw new RuntimeException('Installed screens source differs from its packed bytes: '.$path);
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $path) {
            $lock = is_file($runtime.'/'.$path) ? json_decode((string) file_get_contents($runtime.'/'.$path), true) : null;
            $actual = $lock['packages']['node_modules/'.ScreensPackages::NAME] ?? null;
            if (! is_array($actual) || ($actual['version'] ?? null) !== $entry['version'] || ($actual['integrity'] ?? null) !== $entry['integrity']) {
                throw new RuntimeException('The screens fixture ledger differs from the selected artifact: '.$path);
            }
        }
    }
}
