<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use RuntimeException;

/** Preserve existing immutable artifacts; a restore never deletes their bytes. */
final class FixtureCandidateHistory
{
    public function __construct(private readonly string $root, private readonly ?string $base = null) {}

    /** A display label, not a substitute for verifying bytes during restore. */
    public static function restoreLabel(array $entry): ?string
    {
        $history = $entry['restore'] ?? null;
        if (($entry['ecosystem'] ?? null) === 'packagist' && is_array($history) && ($history['kind'] ?? null) === 'composer-snapshot'
            && ($history['version'] ?? null) === 1 && is_string($history['sha256'] ?? null) && preg_match('/^[0-9a-f]{64}$/', $history['sha256']) === 1) {
            return is_string($history['previous_commit'] ?? null) ? $history['previous_commit'] : '(exact prior dependency snapshot)';
        }
        if (is_array($history) && ($history['version'] ?? null) === 1 && is_string($history['entry_sha256'] ?? null)) {
            if (is_array($history['previous'] ?? null) && is_string($history['previous']['commit'] ?? null)) {
                return $history['previous']['commit'];
            }
            if (array_key_exists('previous', $history) && $history['previous'] === null && array_key_exists('artifact', $history) && $history['artifact'] === null) {
                return '(none; artifact files retained)';
            }
        }

        if (($entry['ecosystem'] ?? null) === 'packagist'
            || (($entry['ecosystem'] ?? null) === 'pypi' && ($entry['name'] ?? null) === (DocumentPythonPackages::find('holy-sheet-py')['name'] ?? null))) {
            return '(unknown; restore refused)';
        }
        foreach (CertifiedPackages::all() as $repo => $package) {
            if (LaneNpmPackages::find($repo) !== null && ($entry['ecosystem'] ?? null) === 'npm' && ($entry['name'] ?? null) === $package['name']) {
                return '(unknown; restore refused)';
            }
        }

        return ($entry['original'] ?? null) === '' ? '(unknown; restore refused)' : ($entry['original'] ?? null);
    }

    public function remember(?array $previous): array
    {
        return ['version' => 1, 'previous' => $previous, 'entry_sha256' => self::entryHash($previous), 'artifact' => $previous === null ? null : $this->snapshot($previous)];
    }

    /** Return the exact entry, including its own restore history, or refuse. */
    public function previous(array $entry): ?array
    {
        $history = $entry['restore'] ?? null;
        if (! is_array($history) || ($history['version'] ?? null) !== 1 || ! array_key_exists('previous', $history) || ! array_key_exists('artifact', $history)) {
            throw new RuntimeException('Cannot verify restore history for this fixture candidate. Nothing was removed; preserve its entry and files and recover the baseline explicitly.');
        }
        if ((! is_array($history['previous']) && $history['previous'] !== null) || ! is_string($history['entry_sha256'] ?? null)
            || ! hash_equals($history['entry_sha256'], self::entryHash($history['previous']))) {
            throw new RuntimeException('Cannot verify the exact previous candidate entry. Nothing was changed.');
        }
        if ($history['previous'] === null && $history['artifact'] === null) {
            return null;
        }
        if (! is_array($history['previous']) || ! is_array($history['artifact'])
            || ($history['previous']['name'] ?? null) !== ($entry['name'] ?? null)
            || ($history['previous']['ecosystem'] ?? null) !== ($entry['ecosystem'] ?? null)
            || $this->snapshot($history['previous']) !== $history['artifact']) {
            throw new RuntimeException('Cannot verify the previous candidate bytes. Nothing was removed or restored.');
        }

        return $history['previous'];
    }

    /** @return array{path:string, sha256:string} */
    public function snapshot(array $entry): array
    {
        if (! is_string($entry['commit'] ?? null) || preg_match('/^[0-9a-f]{40}$/', $entry['commit']) !== 1 || ! is_string($entry['name'] ?? null)) {
            throw new RuntimeException('Candidate provenance is incomplete; exact restoration cannot be verified.');
        }
        if (($entry['kind'] ?? null) === 'tarball' && ($entry['ecosystem'] ?? null) === 'npm') {
            return $this->legacyNpm($entry);
        }
        if (($entry['kind'] ?? null) === 'git' && ($entry['ecosystem'] ?? null) === 'pypi') {
            return $this->legacyPython($entry);
        }
        $isolated = in_array([$entry['ecosystem'] ?? null, $entry['kind'] ?? null], [['npm', 'isolated-npm'], ['pypi', 'isolated-python']], true);
        $key = match (true) {
            $isolated => 'path',
            ($entry['ecosystem'] ?? null) === 'packagist' && ($entry['kind'] ?? null) === 'host-path' => 'path',
            ($entry['ecosystem'] ?? null) === 'crates' && ($entry['kind'] ?? null) === 'rust-source' => 'path',
            ($entry['ecosystem'] ?? null) === 'npm' && ($entry['kind'] ?? null) === 'fixture-tarball' => 'tarball',
            default => throw new RuntimeException('Cannot verify an exact restore of this fixture candidate type. Nothing was changed.'),
        };
        $path = $entry[$key] ?? null;
        $safe = new SafePaths($this->root);
        if (! is_string($path) || ($real = $safe->contained($path)) === null || ($key === 'path' ? ! is_dir($real) : ! is_file($real))) {
            throw new RuntimeException('Cannot verify the candidate artifact within its configured candidate directory. Nothing was changed.');
        }
        $manifest = [];
        if ($key === 'path') {
            $this->walk($real, '', $manifest, $isolated ? $real : null);
            // The npm package packed from the same commit (fancy-formula).
            if (isset($entry['npm'])) {
                $tarball = is_string($entry['npm']['tarball'] ?? null) ? $safe->contained($entry['npm']['tarball']) : null;
                if ($tarball === null || ! is_file($tarball)) {
                    throw new RuntimeException('Cannot verify the packed npm companion of this candidate. Nothing was changed.');
                }
                $manifest['npm:'] = ['file', $this->hash($tarball)];
            }
        } else {
            $manifest[''] = ['file', $this->hash($real)];
        }
        ksort($manifest, SORT_STRING);

        return ['path' => $real, 'sha256' => hash('sha256', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES))];
    }

    private function walk(string $directory, string $prefix, array &$manifest, ?string $linksWithin = null): void
    {
        $names = scandir($directory);
        if ($names === false) {
            throw new RuntimeException('Cannot read the candidate tree; restore is refused.');
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $directory.'/'.$name;
            $relative = $prefix.$name;
            if (SafePaths::isLink($path, $directory)) {
                // Git documentation file symlinks are part of the bytes. Never
                // traverse their targets, or any directory junction.
                $target = readlink($path);
                if (! is_link($path) || $target === false || (is_dir($path) && ($linksWithin === null || (new SafePaths($linksWithin))->contained((string) realpath($path)) === null))) {
                    throw new RuntimeException('A directory link in the candidate tree prevents an exact restore.');
                }
                $manifest[$relative] = ['link', $target];
            } elseif (is_dir($path)) {
                $manifest[$relative] = ['directory'];
                $this->walk($path, $relative.'/', $manifest, $linksWithin);
            } elseif (is_file($path)) {
                $manifest[$relative] = ['file', $this->hash($path)];
            } else {
                throw new RuntimeException('An unreadable candidate file prevents an exact restore.');
            }
        }
    }

    /** Legacy shared installs are never modified; restoration verifies the actual preserved installation. */
    private function legacyNpm(array $entry): array
    {
        $base = $this->base ?? base_path();
        $name = $entry['name'];
        if (preg_match('~^@particle-academy/[a-z0-9._-]+$~D', $name) !== 1) {
            throw new RuntimeException('Cannot verify the legacy npm package name.');
        }
        $path = (new SafePaths($base.'/node_modules'))->contained($base.'/node_modules/'.$name);
        $tarball = is_string($entry['tarball'] ?? null) ? (new SafePaths($this->root))->contained($entry['tarball']) : null;
        if ($path === null || ! is_dir($path) || $tarball === null || ! is_file($tarball)) {
            throw new RuntimeException('Cannot verify the preserved legacy npm installation and tarball. Nothing was changed.');
        }
        $lock = json_decode((string) @file_get_contents($base.'/node_modules/.package-lock.json'), true);
        $installed = $lock['packages']['node_modules/'.$name] ?? null;
        $manifest = json_decode((string) @file_get_contents($path.'/package.json'), true);
        if (! is_array($installed) || ! is_string($entry['integrity'] ?? null) || ($installed['integrity'] ?? null) !== $entry['integrity']
            || ($manifest['name'] ?? null) !== $name || ($manifest['version'] ?? null) !== ($entry['version'] ?? null) || ($installed['version'] ?? null) !== $entry['version']) {
            throw new RuntimeException('Cannot verify the legacy npm version or integrity. Nothing was changed.');
        }
        $files = [];
        $this->walk($path, '', $files);
        ksort($files, SORT_STRING);

        return ['path' => $path, 'sha256' => self::entryHash($files), 'tarball_sha256' => $this->hash($tarball), 'installed' => $installed];
    }

    /** The full shared fallback, including bytecode; it must remain unchanged before selecting it again. */
    public function sharedPythonSnapshot(): array
    {
        $path = (new SafePaths($this->base ?? base_path()))->contained((string) config('lab.lanes.python_venv'));
        if ($path === null || ! is_dir($path)) {
            throw new RuntimeException('Cannot verify the preserved shared Python baseline. Nothing was changed.');
        }
        $files = [];
        $this->walk($path, '', $files, $path);
        ksort($files, SORT_STRING);

        return ['path' => $path, 'sha256' => self::entryHash($files)];
    }

    private function legacyPython(array $entry): array
    {
        $venv = (string) config('lab.lanes.python_venv');
        $path = (new SafePaths($this->base ?? base_path()))->contained($venv);
        if ($path === null || ! is_dir($path)) {
            throw new RuntimeException('Cannot verify the preserved legacy Python environment. Nothing was changed.');
        }
        $sites = array_merge(glob($path.'/Lib/site-packages') ?: [], glob($path.'/lib/python*/site-packages') ?: []);
        $found = false;
        foreach ($sites as $site) {
            foreach (glob($site.'/*.dist-info') ?: [] as $dist) {
                $metadata = (string) @file_get_contents($dist.'/METADATA');
                if (preg_match('/^Name: (.+)$/m', $metadata, $name) !== 1 || strtolower(str_replace('_', '-', trim($name[1]))) !== $entry['name']) {
                    continue;
                }
                $direct = json_decode((string) @file_get_contents($dist.'/direct_url.json'), true);
                $found = ($direct['vcs_info']['commit_id'] ?? null) === $entry['commit']
                    && preg_match('/^Version: (.+)$/m', $metadata, $version) === 1 && trim($version[1]) === ($entry['version'] ?? null);
                break 2;
            }
        }
        if (! $found) {
            throw new RuntimeException('Cannot verify the legacy Python package version and PEP 610 commit. Nothing was changed.');
        }

        return $this->sharedPythonSnapshot();
    }

    private function hash(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('Cannot hash the candidate bytes; restore is refused.');
        }

        return $hash;
    }

    private static function entryHash(?array $entry): string
    {
        try {
            return hash('sha256', json_encode($entry, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION));
        } catch (\JsonException $e) {
            throw new RuntimeException('Cannot fingerprint the previous candidate entry.', previous: $e);
        }
    }
}
