<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use App\Lab\Sidecar\SidecarCandidates;
use Illuminate\Support\Facades\File;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;

/** A selected artifact binds every physical copy; imports alone never earn credit. */
final class SharedNpmCandidates
{
    public static function selected(): array
    {
        $state = (new CandidateInstaller)->state();
        $out = [];
        foreach (SharedNpmPackages::NAMES as $repo => $name) {
            if (! isset($state[$repo])) {
                continue;
            }
            $entry = $state[$repo];
            if (($entry['kind'] ?? null) !== 'fixture-tarball' || ($entry['ecosystem'] ?? null) !== 'npm' || ($entry['name'] ?? null) !== $name) {
                throw new RuntimeException('The shared npm core needs a retained packed selection; shared-module fallback refused: '.$repo);
            }
            $entry = self::verify($entry);
            if (($state[$repo]['artifact'] ?? null) !== (new FixtureCandidateHistory((new SidecarCandidates)->root($repo)))->snapshot($state[$repo])) {
                throw new RuntimeException('The selected shared npm core differs from its retained history: '.$repo);
            }
            $out[$repo] = $entry;
        }
        ksort($out);

        return $out;
    }

    public static function verify(array $entry): array
    {
        if (! in_array($entry['name'] ?? null, SharedNpmPackages::NAMES, true)
            || preg_match('/^[0-9a-f]{40}$/D', (string) ($entry['commit'] ?? '')) !== 1
            || ! is_string($entry['tarball'] ?? null) || ! is_file($entry['tarball']) || is_link($entry['tarball'])
            || ! is_string($entry['integrity'] ?? null)
            || ! hash_equals('sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)), $entry['integrity'])) {
            throw new RuntimeException('The selected shared npm archive is absent or changed; release fallback refused.');
        }
        $files = self::files($entry);
        $manifest = json_decode($files['package.json'] ?? '', true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== $entry['name'] || ($manifest['version'] ?? null) !== ($entry['version'] ?? null)) {
            throw new RuntimeException('The selected shared npm name/version does not match the packed bytes.');
        }

        return array_intersect_key($entry, array_flip(['kind', 'ecosystem', 'name', 'commit', 'tarball', 'integrity', 'version']));
    }

    public static function fingerprint(array $selected): array
    {
        $out = array_map(static fn (array $entry): array => array_intersect_key($entry, array_flip(['name', 'commit', 'integrity', 'version'])), $selected);
        ksort($out);

        return $out;
    }

    public static function manifest(array $manifest, array $selected): array
    {
        foreach ($selected as $candidate) {
            $candidate = self::verify($candidate);
            $manifest['dependencies'][$candidate['name']] = 'file:'.str_replace('\\', '/', $candidate['tarball']);
            $manifest['overrides'][$candidate['name']] = '$'.$candidate['name'];
        }

        return $manifest;
    }

    public static function verifySelection(string $base, array $recorded): void
    {
        if (self::fingerprint($recorded) !== self::fingerprint(self::selected())) {
            throw new RuntimeException('The fixture shared npm selection changed; candidate credit refused.');
        }
        foreach ($recorded as $candidate) {
            self::verifyInstalled($base, $candidate);
        }
    }

    /** Find nested physical copies as well as the root; ledgers cannot hide a released copy. */
    public static function locations(string $base, string $name): array
    {
        $out = [];
        $walk = function (string $path, string $relative) use (&$walk, &$out, $name): void {
            if (SafePaths::isLink($path)) {
                throw new RuntimeException('A dependency directory link prevents shared npm byte verification.');
            }
            if (str_ends_with('/'.$relative, '/node_modules/'.$name)) {
                $out[] = $relative;
            }
            $parts = scandir($path);
            if ($parts === false) {
                throw new RuntimeException('Cannot inspect every installed shared npm copy.');
            }
            foreach ($parts as $part) {
                if ($part !== '.' && $part !== '..' && is_dir($path.'/'.$part)) {
                    $walk($path.'/'.$part, $relative.'/'.$part);
                }
            }
        };
        if (is_dir($base.'/node_modules')) {
            $walk($base.'/node_modules', 'node_modules');
        }
        sort($out);

        return $out;
    }

    public static function paths(string $base, array $selected): array
    {
        $paths = [];
        foreach ($selected as $entry) {
            $paths = [...$paths, 'node_modules/'.$entry['name'], ...self::locations($base, $entry['name'])];
        }

        return array_values(array_unique($paths));
    }

    public static function verifyInstalled(string $base, array $candidate): void
    {
        $candidate = self::verify($candidate);
        $expected = self::files($candidate);
        $locations = self::locations($base, $candidate['name']);
        if ($locations === []) {
            throw new RuntimeException('The fixture never installed the selected shared npm core.');
        }
        foreach ($locations as $location) {
            $root = $base.'/'.$location;
            $actual = [];
            foreach (File::allFiles($root, true) as $file) {
                $relative = str_replace('\\', '/', $file->getRelativePathname());
                if (str_starts_with($relative, 'node_modules/')) {
                    continue;
                }
                if ($file->isLink() || (new SafePaths($root))->contained($file->getPathname()) === null) {
                    throw new RuntimeException('A selected shared npm file leaves its verified copy.');
                }
                $actual[$relative] = hash_file('sha256', $file->getPathname());
            }
            $hashes = array_map(static fn (string $bytes): string => hash('sha256', $bytes), $expected);
            ksort($actual);
            ksort($hashes);
            if ($actual !== $hashes) {
                throw new RuntimeException('A shared npm copy differs from the selected packed bytes: '.$location);
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode((string) file_get_contents($base.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            $recorded = [];
            foreach ($lock['packages'] ?? [] as $location => $record) {
                if (! str_ends_with('/'.$location, '/node_modules/'.$candidate['name'])) {
                    continue;
                }
                $recorded[] = $location;
                $resolved = $record['resolved'] ?? '';
                $path = is_string($resolved) && str_starts_with($resolved, 'file:') ? rawurldecode(substr($resolved, 5)) : '';
                $absolute = str_starts_with($path, '/') || preg_match('~^[A-Za-z]:[/\\\\]~', $path) === 1;
                $real = $path === '' ? false : realpath($absolute ? $path : $base.'/'.$path);
                if (($record['integrity'] ?? null) !== $candidate['integrity'] || ($record['version'] ?? null) !== $candidate['version']
                    || $real === false || $real !== realpath($candidate['tarball'])) {
                    throw new RuntimeException('A shared npm ledger names a release or another selected archive: '.$file);
                }
            }
            sort($recorded);
            if ($recorded !== $locations) {
                throw new RuntimeException('The shared npm ledgers do not describe every physical copy.');
            }
        }
    }

    /** Overlay only selected files, preserving every nested dependency and unrelated ledger entry. */
    public static function replace(string $base, array $candidate): void
    {
        $candidate = self::verify($candidate);
        $files = self::files($candidate);
        $manifest = json_decode($files['package.json'], true, flags: JSON_THROW_ON_ERROR);
        $locations = self::locations($base, $candidate['name']) ?: ['node_modules/'.$candidate['name']];
        foreach ($locations as $location) {
            $root = $base.'/'.$location;
            $previous = is_file($root.'/package.json') ? json_decode((string) file_get_contents($root.'/package.json'), true, flags: JSON_THROW_ON_ERROR) : [];
            foreach (['dependencies', 'optionalDependencies'] as $field) {
                if (($previous[$field] ?? []) !== ($manifest[$field] ?? [])) {
                    throw new RuntimeException('The selected shared core changes resolved dependency requirements; the private overlay refuses to re-resolve them.');
                }
            }
            File::ensureDirectoryExists($root);
            $safe = new SafePaths($root);
            foreach (scandir($root) ?: [] as $part) {
                if (! in_array($part, ['.', '..', 'node_modules'], true) && ! $safe->delete($root.'/'.$part)['ok']) {
                    throw new RuntimeException('Cannot replace a selected shared npm file safely.');
                }
            }
            foreach ($files as $relative => $bytes) {
                File::ensureDirectoryExists(dirname($root.'/'.$relative));
                if ((dirname($root.'/'.$relative) !== $root && (new SafePaths($root))->contained(dirname($root.'/'.$relative)) === null) || File::put($root.'/'.$relative, $bytes) === false) {
                    throw new RuntimeException('Cannot write a selected shared npm file within the private copy.');
                }
            }
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            $lock = json_decode((string) file_get_contents($base.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($locations as $location) {
                $lock['packages'][$location] = ['version' => $candidate['version'], 'integrity' => $candidate['integrity'], 'resolved' => 'file:'.str_replace('\\', '/', $candidate['tarball'])]
                    + array_intersect_key($manifest, array_flip(['dependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta', 'engines', 'bin', 'license', 'os', 'cpu']))
                    + array_intersect_key($lock['packages'][$location] ?? [], array_flip(['dev', 'optional', 'devOptional', 'peer']));
            }
            File::put($base.'/'.$file, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
        self::verifyInstalled($base, $candidate);
    }

    public static function usage(string $base, array $loaded, array $state, array $selected, ?array $peer): array
    {
        self::verifySelection($base, $selected);
        foreach (SharedNpmPackages::NAMES as $repo => $name) {
            unset($state[$repo]);
        }
        $normal = array_values(array_diff($loaded, array_column($selected, 'name')));
        $used = ReactFancyCandidate::usage($base, $normal, $state, $peer);
        foreach ($selected as $repo => $entry) {
            if (in_array($entry['name'], $loaded, true)) {
                $used[] = ['repo' => $repo, 'name' => $entry['name'], 'ecosystem' => 'npm', 'version' => $entry['version'], 'reference' => $entry['commit']];
            }
        }

        return $used;
    }

    private static function files(array $candidate): array
    {
        $archive = new PharData($candidate['tarball']);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $out = [];
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
            $parts = explode('/', $relative);
            if (! $file->isFile() || $file->isLink() || $relative === '' || in_array('', $parts, true) || in_array('.', $parts, true)
                || in_array('..', $parts, true) || $parts[0] === 'node_modules' || preg_match('~[:\x00-\x1f]~', $relative)) {
                throw new RuntimeException('Unsupported shared npm archive entry.');
            }
            $out[$relative] = $file->getContent();
        }

        return $out;
    }
}
