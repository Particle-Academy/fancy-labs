<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\SourceGit;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitSiteHost;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Verify only explicitly requested installed candidates; never mutate their artifacts. */
final class AdvisorCandidates
{
    public static function selected(array $names = []): array
    {
        $names = array_values(array_unique($names));
        foreach ($names as $name) {
            if (! is_string($name) || preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1) {
                throw new RuntimeException('Advisor candidate selection requires repository names.');
            }
        }
        if ($names === []) {
            return [];
        }
        $records = [];
        $comparisons = [];
        foreach ([(string) config('lab.certify.candidates'), rtrim((string) config('lab.kit_site.root'), '/\\').'/candidates.json'] as $file) {
            if (! is_file($file)) {
                continue;
            }
            foreach (json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) as $repo => $entry) {
                if (! in_array($repo, $names, true)) {
                    continue;
                }
                if (! is_array($entry) || ! (($entry['ecosystem'] ?? null) === 'packagist' || in_array($entry['kind'] ?? null, ['composer', 'host-path'], true))) {
                    continue;
                }
                $name = $entry['name'] ?? '';
                $commit = $entry['commit'] ?? '';
                if (! is_string($repo) || preg_match('/^[a-z][a-z0-9-]*$/D', $repo) !== 1 || ! is_string($name)
                    || preg_match('~^particle-academy/[a-z0-9][a-z0-9._-]*$~D', $name) !== 1 || ! is_string($commit) || preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1) {
                    throw new RuntimeException('Advisor candidate identity or full commit is missing.');
                }
                $path = $entry['path'] ?? null;
                $gitSource = null;
                if (! is_string($path)) {
                    $path = base_path('vendor/'.$name);
                    $installed = json_decode((string) file_get_contents(base_path('vendor/composer/installed.json')), true, flags: JSON_THROW_ON_ERROR);
                    $actual = array_values(array_filter($installed['packages'] ?? [], static fn (array $p): bool => $p['name'] === $name));
                    if (count($actual) !== 1 || ($actual[0]['source']['reference'] ?? null) !== $commit) {
                        throw new RuntimeException("Advisor candidate {$name} is not installed at {$commit}.");
                    }
                    $gitSource = rtrim((string) config('advisor_lab.package_repos', base_path('..')), '/\\').'/'.$repo;
                } elseif (($entry['kind'] ?? null) === 'host-path') {
                    $artifact = (new FixtureCandidateHistory(dirname($path)))->snapshot($entry);
                    if (($entry['artifact'] ?? null) !== $artifact) {
                        throw new RuntimeException("Advisor candidate {$name} artifact provenance does not match {$commit}.");
                    }
                    $gitSource = rtrim((string) config('advisor_lab.package_repos', base_path('..')), '/\\').'/'.$repo;
                } elseif (($entry['kind'] ?? null) === 'composer') {
                    // The website lane keeps a plain copy with no Git metadata, so it is
                    // checked against the package repository's own objects.
                    $gitSource = rtrim((string) config('advisor_lab.package_repos', base_path('..')), '/\\').'/'.$repo;
                } else {
                    throw new RuntimeException("Advisor candidate {$name} source provenance is missing.");
                }
                if (! is_dir($path) || SafePaths::isLink($path, dirname($path))) {
                    throw new RuntimeException("Advisor candidate {$name} source is missing or linked.");
                }
                $manifest = json_decode((string) file_get_contents($path.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
                if (($manifest['name'] ?? null) !== $name) {
                    throw new RuntimeException("Advisor candidate {$name} package identity differs.");
                }
                $version = KitSiteHost::changelogVersion(is_file($path.'/CHANGELOG.md') ? (string) file_get_contents($path.'/CHANGELOG.md') : null)
                    ?? ($manifest['version'] ?? null);
                if (! is_string($version) || preg_match('/^\d+\.\d+\.\d+(?:-[a-zA-Z0-9.-]+)?$/D', $version) !== 1
                    || (isset($entry['version']) && $entry['version'] !== $version)) {
                    throw new RuntimeException("Advisor candidate {$name} has no verifiable release version for the showcase constraints.");
                }
                $files = self::files($path);
                $links = [];
                if ($gitSource !== null) {
                    $links = self::assertSource($path, $gitSource, $commit, $files);
                }
                $record = ['name' => $name, 'kind' => 'composer', 'commit' => $commit, 'path' => str_replace('\\', '/', (string) realpath($path)),
                    'version' => $version, 'files' => $files, 'prefixes' => array_keys($manifest['autoload']['psr-4'] ?? []),
                    'tree_sha256' => hash('sha256', json_encode($files, JSON_THROW_ON_ERROR))];
                $comparison = array_replace($files, $links);
                $records = self::mergeVerified($records, $repo, $record, $comparisons, $comparison);
                $comparisons[$repo] = $comparison;
            }
        }
        foreach ($names as $name) {
            if (! isset($records[$name])) {
                throw new RuntimeException("Requested advisor candidate {$name} is not installed as a Composer candidate.");
            }
        }
        ksort($records);

        return $records;
    }

    /** Paths may differ; each source has already passed its own provenance checks. */
    private static function mergeVerified(array $records, string $repo, array $record, array $comparisons = [], ?array $comparison = null): array
    {
        foreach ($records as $knownRepo => $other) {
            if ($knownRepo !== $repo && $other['name'] !== $record['name']) {
                continue;
            }
            foreach (['name' => 'package', 'commit' => 'commit', 'version' => 'version', 'files' => 'file bytes'] as $field => $label) {
                $left = $field === 'files' ? ($comparisons[$knownRepo] ?? $other['files']) : $other[$field];
                $right = $field === 'files' ? ($comparison ?? $record['files']) : $record[$field];
                if ($left !== $right) {
                    throw new RuntimeException("Conflicting advisor selections for {$repo}: {$label} differs.");
                }
            }
            $record = $other;
        }
        $records[$repo] = $record;

        return $records;
    }

    /** Informational only: unselected artifacts are never inspected or part of the host key. */
    public static function notSelected(array $names): array
    {
        $items = [];
        foreach ([(string) config('lab.certify.candidates'), rtrim((string) config('lab.kit_site.root'), '/\\').'/candidates.json'] as $file) {
            if (! is_file($file)) {
                continue;
            }
            $raw = @file_get_contents($file);
            $entries = $raw === false ? null : json_decode($raw, true);
            if (! is_array($entries)) {
                $items[] = ['registry' => basename($file), 'selected' => false, 'status' => 'unreadable inventory; not selected'];

                continue;
            }
            foreach ($entries as $repo => $entry) {
                if (in_array($repo, $names, true)) {
                    continue;
                }
                $items[] = ['repo' => $repo, 'name' => is_array($entry) ? ($entry['name'] ?? null) : null,
                    'commit' => is_array($entry) ? ($entry['commit'] ?? null) : null, 'selected' => false, 'status' => 'not selected; not verified'];
            }
        }

        return $items;
    }

    /** Composer reads a private verified copy, never the mutable source selected earlier. */
    public static function snapshot(array $records, string $root): array
    {
        foreach ($records as $repo => &$record) {
            $target = $root.'/'.$repo.'/'.hash('sha256', $record['commit'].'|'.$record['tree_sha256']);
            if (! is_dir($target)) {
                if (! mkdir($target, 0777, true) && ! is_dir($target)) {
                    throw new RuntimeException('Cannot create the advisor candidate snapshot.');
                }
                foreach ($record['files'] as $relative => $expected) {
                    $bytes = file_get_contents($record['path'].'/'.$relative);
                    if ($bytes === false || hash('sha256', $bytes) !== $expected) {
                        throw new RuntimeException("Advisor candidate source bytes changed before snapshotting {$repo}.");
                    }
                    $destination = $target.'/'.$relative;
                    if (! is_dir(dirname($destination)) && ! mkdir(dirname($destination), 0777, true)) {
                        throw new RuntimeException('Cannot create an advisor snapshot directory.');
                    }
                    if (file_put_contents($destination, $bytes, LOCK_EX) !== strlen($bytes)) {
                        throw new RuntimeException('Cannot preserve advisor candidate snapshot bytes.');
                    }
                }
            }
            if (AdvisorProvenance::files($target) !== $record['files']) {
                throw new RuntimeException("Advisor candidate snapshot bytes differ for {$repo}.");
            }
            $record['path'] = str_replace('\\', '/', (string) realpath($target));
        }
        unset($record);

        return $records;
    }

    /**
     * Verify bytes against Git, returning comparison hashes only for proven Git links.
     * The returned map never changes the actual file hashes retained for snapshots.
     *
     * @return array<string,string>
     */
    public static function assertSource(string $path, string $source, string $commit, array $files): array
    {
        if (preg_match('/^[0-9a-f]{40}$/D', $commit) !== 1) {
            throw new RuntimeException('Advisor candidate needs a full source commit.');
        }
        $git = new SourceGit($source);
        $process = new Process($git->command(['ls-tree', '-r', '-z', $commit]), $git->root(),
            $git->environment() + AdvisorHost::environment($path, false), null, (int) config('advisor_lab.build_timeout', 300));
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException("Advisor candidate source commit {$commit} is unavailable in {$source}.");
        }
        $tree = [];
        $links = [];
        foreach (explode("\0", $process->getOutput()) as $row) {
            if ($row === '') {
                continue;
            }
            [$metadata, $relative] = explode("\t", $row, 2);
            [$mode, $type, $object] = explode(' ', $metadata);
            $tree[$relative] = [$mode, $type, $object];
        }
        foreach ($files as $relative => $expectedHash) {
            if (is_int($relative)) {
                $relative = $expectedHash;
                $expectedHash = null;
            }
            $file = $path.'/'.$relative;
            $object = $tree[$relative] ?? null;
            if ($object === null || $object[1] !== 'blob') {
                throw new RuntimeException("Advisor candidate source provenance is missing for {$relative} at {$commit}.");
            }
            $data = is_link($file) ? readlink($file) : file_get_contents($file);
            $bytes = is_link($file) ? file_get_contents($file) : $data;
            if (is_link($file) && $object[0] !== '120000') {
                throw new RuntimeException("Advisor candidate source link differs for {$relative} at {$commit}.");
            }
            if ($expectedHash !== null && (! is_string($bytes) || hash('sha256', $bytes) !== $expectedHash)) {
                throw new RuntimeException("Advisor candidate source bytes changed during verification for {$relative} at {$commit}.");
            }
            if ($object[0] === '120000' && is_link($file) && is_string($data)) {
                $root = str_replace('\\', '/', (string) realpath($path));
                $target = str_replace('\\', '/', (string) realpath($file));
                $targetRelative = substr($target, strlen($root) + 1);
                if ($expectedHash !== null && (! isset($files[$targetRelative]) || ($tree[$targetRelative][0] ?? null) === '120000')) {
                    throw new RuntimeException("Advisor candidate source link target is not verified at {$commit}.");
                }
                $link = new Process($git->command(['show', $commit.':'.$relative]), $git->root(),
                    $git->environment() + AdvisorHost::environment($path, false), null, (int) config('advisor_lab.build_timeout', 300));
                $link->mustRun();
                if (! self::sameLinkTarget($file, $data, $link->getOutput())) {
                    throw new RuntimeException("Advisor candidate source link differs for {$relative} at {$commit}.");
                }
                $links[$relative] = hash('sha256', $link->getOutput());

                continue;
            }
            $blob = static fn (string $bytes): string => hash('sha1', 'blob '.strlen($bytes)."\0".$bytes);
            if (! is_string($data) || ($blob($data) !== $object[2]
                && (str_contains($data, "\0") || $object[0] === '120000' || $blob(str_replace("\r\n", "\n", $data)) !== $object[2]))) {
                throw new RuntimeException("Advisor candidate source bytes differ for {$relative} at {$commit}.");
            }
            if ($object[0] === '120000') {
                $links[$relative] = hash('sha256', $data);
            }
        }

        return $links;
    }

    /** Windows PHP may expand a relative link to an absolute readlink() result. */
    private static function sameLinkTarget(string $file, string $actual, string $expected): bool
    {
        $resolve = static function (string $target) use ($file): string|false {
            $absolute = str_starts_with($target, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/D', $target) === 1;
            $path = realpath($absolute ? $target : dirname($file).'/'.$target);
            if ($path === false) {
                return false;
            }
            $path = str_replace('\\', '/', $path);

            return DIRECTORY_SEPARATOR === '\\' ? strtolower($path) : $path;
        };
        $wanted = $resolve($expected);

        return $wanted !== false && $resolve($actual) === $wanted;
    }

    private static function files(string $root): array
    {
        $files = [];
        $walk = function (string $relative) use (&$walk, &$files, $root): void {
            foreach (scandir($root.'/'.$relative) ?: [] as $name) {
                if (in_array($name, ['.', '..', '.git'], true)) {
                    continue;
                }
                $key = $relative.$name;
                $path = $root.'/'.$key;
                if (is_dir($path)) {
                    if (SafePaths::isLink($path, dirname($path))) {
                        throw new RuntimeException('An advisor candidate directory link prevents code provenance.');
                    }
                    $walk($key.'/');
                } elseif (is_file($path) && (new SafePaths($root))->contained((string) realpath($path)) !== null) {
                    $files[$key] = hash_file('sha256', $path);
                } else {
                    throw new RuntimeException('An advisor candidate file is missing or escapes its source tree.');
                }
            }
        };
        $walk('');
        ksort($files);

        return $files;
    }
}
