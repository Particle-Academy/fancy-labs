<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Advisor\AdvisorProvenance;
use App\Lab\Gc\SafePaths;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** Exact packed bytes, independent of a dependency probe or module import. */
final class RetainedNpmCandidate
{
    public static function selected(string $repo, string $name, string $root): ?array
    {
        $entry = (new CandidateInstaller)->state()[$repo] ?? null;
        if ($entry === null) {
            return null;
        }
        if (! is_array($entry) || ($entry['ecosystem'] ?? null) !== 'npm' || ($entry['kind'] ?? null) !== 'fixture-tarball'
            || ($entry['name'] ?? null) !== $name || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['version'] ?? null) || ! is_string($entry['tarball'] ?? null) || ! is_string($entry['integrity'] ?? null)) {
            throw new RuntimeException("The {$repo} candidate is not a retained exact artifact; release fallback refused.");
        }
        if (($entry['artifact'] ?? null) !== (new FixtureCandidateHistory($root))->snapshot($entry)
            || ! hash_equals($entry['integrity'], 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)))) {
            throw new RuntimeException("The {$repo} candidate bytes or integrity changed; release fallback refused.");
        }
        $files = self::files($entry['tarball']);
        $manifest = json_decode((new PharData($entry['tarball']))['package/package.json']->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== $entry['version']) {
            throw new RuntimeException("The {$repo} candidate manifest differs from its selection.");
        }

        return array_replace($entry, ['files' => $files]);
    }

    public static function fingerprint(array $entry): array
    {
        return array_intersect_key($entry, array_flip(['name', 'commit', 'version', 'integrity', 'artifact']));
    }

    public static function verifyInstalled(string $host, array $entry): void
    {
        $name = $entry['name'];
        $package = $host.'/node_modules/'.$name;
        if ((new SafePaths($host))->contained($package) === null) {
            throw new RuntimeException('A selected socket candidate escapes its isolated host.');
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode((string) @file_get_contents($host.'/'.$file), true) ?: [];
            $found = false;
            foreach ($lock['packages'] ?? [] as $path => $record) {
                if (! str_ends_with($path, 'node_modules/'.$name)) {
                    continue;
                }
                if ($path !== 'node_modules/'.$name || ($record['integrity'] ?? null) !== $entry['integrity'] || ($record['version'] ?? null) !== $entry['version']) {
                    throw new RuntimeException('The socket host resolved a released or nested copy instead of the selected candidate: '.$file);
                }
                $found = true;
            }
            if (! $found) {
                throw new RuntimeException('The selected socket candidate is absent from '.$file);
            }
        }
        if (AdvisorProvenance::files($package) !== self::files($entry['tarball'])) {
            throw new RuntimeException('Installed socket candidate bytes differ from the retained packed artifact.');
        }
    }

    private static function files(string $tarball): array
    {
        $archive = new PharData($tarball);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            if (! str_starts_with($path, $prefix) || ! $file->isFile() || $file->isLink()) {
                throw new RuntimeException('Unsupported packed socket candidate entry.');
            }
            $relative = substr($path, strlen($prefix));
            if (preg_match('~(^|/)\.\.?(/|$)|^[A-Za-z]:|^/~', $relative) === 1) {
                throw new RuntimeException('Unsafe packed socket candidate entry.');
            }
            $files[$relative] = hash('sha256', $file->getContent());
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
