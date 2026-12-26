<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process as NativeProcess;
use Throwable;

/** Whole dependency snapshots, including an explicit Python environment profile. */
final class ComposerCandidateHistory
{
    private const COMPONENTS = ['composer.json', 'composer.lock', 'vendor', 'bootstrap/cache', 'public/vendor'];

    private readonly string $base;

    private readonly string $root;

    private readonly array $components;

    private readonly string $ecosystem;

    private readonly string $snapshotKind;

    private readonly ?array $interpreter;

    public function __construct(string $base, ?string $pythonEnvironment = null, ?string $trustedInterpreter = null)
    {
        $real = realpath($base);
        if ($real === false || ! is_dir($real)) {
            throw new RuntimeException('Cannot identify the Composer application directory. Nothing was changed.');
        }
        $this->base = SafePaths::norm($real);
        $this->root = $this->base.'/storage/app/'.($pythonEnvironment === null ? 'composer' : 'python').'-candidate-history';
        $this->ecosystem = $pythonEnvironment === null ? 'packagist' : 'pypi';
        $this->snapshotKind = $pythonEnvironment === null ? 'composer-snapshot' : 'python-snapshot';
        $this->components = $pythonEnvironment === null ? self::COMPONENTS : [$this->pythonComponent($pythonEnvironment)];
        $interpreter = $trustedInterpreter === null ? false : realpath($trustedInterpreter);
        if ($pythonEnvironment !== null && ($interpreter === false || ! is_file($interpreter))) {
            throw new RuntimeException('Cannot verify the trusted Python interpreter for exact environment recovery.');
        }
        $this->interpreter = $pythonEnvironment === null ? null : ['path' => SafePaths::norm($interpreter), 'sha256' => $this->fileHash($interpreter)];
    }

    private function pythonComponent(string $path): string
    {
        $real = realpath($path);
        if ($real === false || ! is_dir($real) || SafePaths::isLink($path) || ! SafePaths::inside($real, $this->base)
            || SafePaths::inside($this->root, $real) || SafePaths::inside($real, $this->root)
            || strtolower(SafePaths::norm($real)) !== strtolower(SafePaths::norm($path))) {
            throw new RuntimeException('The Python environment must be an independent directory inside this application.');
        }

        return substr(SafePaths::norm($real), strlen($this->base) + 1);
    }

    public function begin(string $repo, string $name, string $commit, ?array $previous, array $expectedState): string
    {
        if (preg_match('/^[0-9a-f]{40}$/', $commit) !== 1 || ($previous !== null
            && (($previous['ecosystem'] ?? null) !== $this->ecosystem || ($previous['name'] ?? null) !== $name
                || ! is_string($previous['commit'] ?? null) || preg_match('/^[0-9a-f]{40}$/i', $previous['commit']) !== 1))) {
            throw new RuntimeException('Cannot verify exact Composer candidate provenance or predecessor state.');
        }
        $this->ensureDirectory($this->root);
        $this->assertNoPending();
        $state = $this->stateBytes();
        if ($this->stateMap($state) !== $expectedState) {
            throw new RuntimeException('Candidate selection changed before preserving Composer state.');
        }
        $before = $this->manifest($this->base);
        $this->space($before);
        $directory = $this->root.'/transaction-'.bin2hex(random_bytes(12));
        $this->ensureDirectory($directory.'/baseline');
        $this->copyComponents($this->base, $directory.'/baseline');
        if ($this->manifest($directory.'/baseline', false) !== $before || $this->manifest($this->base) !== $before || $this->stateBytes() !== $state) {
            throw new RuntimeException('Composer dependencies changed while preserving the snapshot; installation refused.');
        }
        $record = ['version' => 1, 'base' => $this->base, 'repo' => $repo, 'name' => $name, 'commit' => $commit,
            'previous' => $previous, 'previous_sha256' => $this->hash($previous), 'baseline' => $before, 'state' => $state];
        if ($this->interpreter !== null) {
            $record['python'] = ['components' => $this->components, 'interpreter' => $this->interpreter];
        }
        $this->writeOnce($directory.'/baseline.json', $record);
        $this->pending(['phase' => 'install', 'path' => $directory, 'baseline_sha256' => $this->fileHash($directory.'/baseline.json')]);

        return $directory;
    }

    public function seal(string $directory): array
    {
        $record = $this->baseline($directory);
        $record['installed'] = $this->manifest($this->base);
        $this->writeOnce($directory.'/record.json', $record);

        return ['version' => 1, 'kind' => $this->snapshotKind, 'path' => $directory, 'sha256' => $this->fileHash($directory.'/record.json'),
            'previous_commit' => $record['previous']['commit'] ?? null];
    }

    public function commitInstall(string $directory, array $state): void
    {
        $record = $this->read($directory.'/record.json');
        if ($this->stateBytes() !== $record['state'] || $this->manifest($this->base) !== $record['installed']) {
            throw new RuntimeException('Composer state changed before candidate selection; refused.');
        }
        $desired = ['exists' => true, 'bytes' => base64_encode(self::encode($state))];
        $this->writeOnce($directory.'/selected-state.json', $desired);
        $this->putState($desired);
        $this->finish($directory);
    }

    /** Failed installation/readback: restore the exact captured pre-state under the same state lock. */
    public function abort(string $directory): void
    {
        $record = $this->baseline($directory);
        $current = $this->stateBytes();
        $selected = is_file($directory.'/selected-state.json') ? $this->read($directory.'/selected-state.json') : null;
        if ($current !== $record['state'] && $current !== $selected) {
            throw new RuntimeException('Composer rollback refused: candidate state changed outside this transaction. Recovery bytes were retained.');
        }
        $this->apply($directory, $record, $this->manifest($this->base), $record['state'], installAbort: true);
    }

    public function restore(string $repo, array $entry, array $state): ?array
    {
        $reference = $entry['restore'] ?? null;
        if (! is_array($reference) || ($reference['kind'] ?? null) !== $this->snapshotKind || ($reference['version'] ?? null) !== 1
            || ! is_string($reference['path'] ?? null) || ! is_string($reference['sha256'] ?? null)) {
            throw new RuntimeException('Cannot verify exact Composer restore history. State and files were not changed.');
        }
        $directory = $this->directory($reference['path']);
        if (! hash_equals($reference['sha256'], $this->fileHash($directory.'/record.json'))) {
            throw new RuntimeException('Cannot verify the Composer snapshot record; nothing was changed.');
        }
        $record = $this->read($directory.'/record.json');
        $baseline = $this->baseline($directory);
        if (array_diff_key($record, ['installed' => true]) !== $baseline || ($record['repo'] ?? null) !== $repo
            || ($record['name'] ?? null) !== ($entry['name'] ?? null) || ($record['commit'] ?? null) !== ($entry['commit'] ?? null)
            || ($reference['previous_commit'] ?? null) !== ($record['previous']['commit'] ?? null)) {
            throw new RuntimeException('The Composer snapshot does not name this candidate; nothing was changed.');
        }
        $this->assertNoPending();
        if ($this->manifest($this->base) !== ($record['installed'] ?? null)) {
            throw new RuntimeException('The current Composer dependency state changed; restore refused without mutation. Restore newer shared Composer candidates first.');
        }
        if ($this->stateMap($this->stateBytes()) !== $state) {
            throw new RuntimeException('Candidate selection changed before Composer restore; refused.');
        }
        $previous = $record['previous'];
        $wanted = $state;
        if ($previous === null) {
            unset($wanted[$repo]);
        } else {
            $wanted[$repo] = $previous;
        }
        $old = $this->stateMap($record['state']);
        $desired = $wanted === $old ? $record['state'] : ['exists' => true, 'bytes' => base64_encode(self::encode($wanted))];
        $this->pending(['phase' => 'restore', 'path' => $directory]);
        $this->apply($directory, $record, $record['installed'], $desired);

        return $previous;
    }

    private function apply(string $directory, array $record, array $current, array $desired, bool $installAbort = false): void
    {
        if ($this->manifest($directory.'/baseline', false) !== $record['baseline']) {
            throw new RuntimeException('Cannot verify the preserved Composer snapshot; nothing was changed.');
        }
        $this->space($record['baseline']);
        $work = $directory.'/restore-'.bin2hex(random_bytes(8));
        $this->ensureDirectory($work.'/staged');
        $this->copyComponents($directory.'/baseline', $work.'/staged');
        if ($this->manifest($work.'/staged', false) !== $record['baseline'] || $this->manifest($this->base) !== $current) {
            throw new RuntimeException('Composer bytes changed while staging an exact restore; nothing was changed.');
        }
        $stateBefore = $this->stateBytes();
        $moved = [];
        $placed = [];
        $journal = ['version' => 1, 'base' => $this->base, 'current' => $current, 'desired' => $record['baseline'], 'state_before' => $stateBefore, 'state_after' => $desired];
        $this->writeOnce($work.'/journal.json', $journal);
        try {
            foreach ($this->components as $component) {
                $from = $this->base.'/'.$component;
                $out = $work.'/outgoing/'.$component;
                $stage = $work.'/staged/'.$component;
                if (file_exists($from) || is_link($from)) {
                    $this->move($from, $out);
                    $moved[] = $component;
                }
                if (file_exists($stage) || is_link($stage)) {
                    $this->move($stage, $from);
                    $placed[] = $component;
                }
            }
            if ($this->manifest($this->base) !== $record['baseline'] || $this->stateBytes() !== $stateBefore) {
                throw new RuntimeException('Composer state changed during the exact restore.');
            }
            $this->putState($desired);
            $this->writeOnce($work.'/verified.json', ['restored' => true, 'state_sha256' => $this->hash($desired)]);
            $this->finish($directory);
        } catch (Throwable $error) {
            $stateNow = $this->stateBytes();
            if ($stateNow !== $stateBefore && $stateNow !== $desired) {
                throw new RuntimeException('Composer restore stopped on foreign state drift. Keep the recovery journal; nothing may overwrite that state.', previous: $error);
            }
            $expected = $current;
            foreach ($moved as $component) {
                $expected = array_filter($expected, static fn (string $key): bool => $key !== $component && ! str_starts_with($key, $component.'/'), ARRAY_FILTER_USE_KEY);
                $expected[$component] = ['absent'];
            }
            foreach ($placed as $component) {
                unset($expected[$component]);
                $expected += array_filter($record['baseline'], static fn (string $key): bool => $key === $component || str_starts_with($key, $component.'/'), ARRAY_FILTER_USE_KEY);
            }
            ksort($expected, SORT_STRING);
            if ($this->manifest($this->base) !== $expected) {
                throw new RuntimeException('Composer restore stopped on foreign dependency drift. Keep the outgoing tree and journal; no foreign bytes were overwritten.', previous: $error);
            }
            foreach (array_reverse($this->components) as $component) {
                if (in_array($component, $placed, true)) {
                    $this->move($this->base.'/'.$component, $work.'/failed-baseline/'.$component);
                }
                if (in_array($component, $moved, true)) {
                    $this->move($work.'/outgoing/'.$component, $this->base.'/'.$component);
                }
            }
            $this->putState($stateBefore);
            if ($this->manifest($this->base) !== $current) {
                throw new RuntimeException('Composer recovery is incomplete. Preserve every journal and tree; no restore success was reported.', previous: $error);
            }
            if ($installAbort) {
                // Recovering the outgoing tree after a failed installation
                // abort can put the bad candidate back. The baseline was not
                // restored, so only a later verified abort may close its journal.
                throw new RuntimeException('Composer installation recovery is incomplete. The pending journal and outgoing tree were retained. '.$error->getMessage(), previous: $error);
            }
            $this->finish($directory);
            throw new RuntimeException('Composer restore failed; the outgoing dependency and state bytes were recovered. '.$error->getMessage(), previous: $error);
        }
    }

    private function baseline(string $directory): array
    {
        $this->directory($directory);
        if (is_file($this->root.'/pending.json')) {
            $pending = $this->read($this->root.'/pending.json');
            if (($pending['path'] ?? null) === $directory && ($pending['phase'] ?? null) === 'install'
                && ! hash_equals((string) ($pending['baseline_sha256'] ?? ''), $this->fileHash($directory.'/baseline.json'))) {
                throw new RuntimeException('Cannot verify the transaction\'s pinned Composer snapshot metadata.');
            }
        }
        $record = $this->read($directory.'/baseline.json');
        if (($record['version'] ?? null) !== 1 || ($record['base'] ?? null) !== $this->base || ! array_key_exists('previous', $record)
            || ($this->interpreter !== null && ($record['python'] ?? null) !== ['components' => $this->components, 'interpreter' => $this->interpreter])
            || ($record['previous'] !== null && (! is_array($record['previous']) || ($record['previous']['ecosystem'] ?? null) !== $this->ecosystem
                || ($record['previous']['name'] ?? null) !== ($record['name'] ?? null) || ! is_string($record['previous']['commit'] ?? null)
                || preg_match('/^[0-9a-f]{40}$/i', $record['previous']['commit']) !== 1))
            || ! is_string($record['previous_sha256'] ?? null) || ! hash_equals($record['previous_sha256'], $this->hash($record['previous']))
            || ! is_array($record['baseline'] ?? null) || ! is_array($record['state'] ?? null)
            || $this->manifest($directory.'/baseline', false) !== $record['baseline']) {
            throw new RuntimeException('Cannot verify the preserved Composer snapshot; nothing was changed.');
        }

        return $record;
    }

    /** Include empty directories, internal file links, mode and every byte; never follow a directory link. */
    private function manifest(string $root, bool $validateLinks = true): array
    {
        $map = [];
        foreach ($this->components as $component) {
            $path = $root.'/'.$component;
            if (! file_exists($path) && ! is_link($path)) {
                $map[$component] = ['absent'];

                continue;
            }
            $real = realpath($path);
            if (SafePaths::isLink($path) || $real === false || strtolower(SafePaths::norm($real)) !== strtolower(SafePaths::norm($path))) {
                throw new RuntimeException('A linked Composer component prevents an exact snapshot; nothing was changed.');
            }
            $this->walk($path, $component, $path, $map, $validateLinks);
        }
        if (PHP_OS_FAMILY === 'Windows') {
            $keys = array_keys(array_filter($map, static fn (array $item): bool => $item[0] === 'link'));
            if ($keys !== []) {
                // PHP readlink() resolves relative Windows links to absolute
                // paths. Read the actual targets in one bounded subprocess so
                // the snapshot stays relocatable and its link bytes stay exact.
                $targets = json_decode($this->nodeLinks(
                    'const fs=require("node:fs");process.stdout.write(JSON.stringify(JSON.parse(fs.readFileSync(0,"utf8")).map(p=>fs.readlinkSync(p))))',
                    input: json_encode(array_map(static fn (string $key): string => $root.'/'.$key, $keys), JSON_THROW_ON_ERROR),
                ), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($targets) || ! array_is_list($targets) || count($targets) !== count($keys)) {
                    throw new RuntimeException('Cannot read the exact Composer file links.');
                }
                foreach ($keys as $index => $key) {
                    if (! is_string($targets[$index]) || $targets[$index] === '') {
                        throw new RuntimeException('Cannot read the exact Composer file link target.');
                    }
                    $map[$key][1] = $targets[$index];
                }
            }
        }
        foreach ($map as $key => $item) {
            if ($item[0] === 'link') {
                $this->validateLink($root, $key, $item, $validateLinks);
            }
        }
        ksort($map, SORT_STRING);

        return $map;
    }

    private function walk(string $path, string $key, string $component, array &$map, bool $validateLinks): void
    {
        clearstatcache(true, $path);
        if (SafePaths::isLink($path)) {
            $target = PHP_OS_FAMILY === 'Windows' ? null : readlink($path);
            if (! is_link($path) || $target === false) {
                throw new RuntimeException('An unsafe link prevents an exact Composer snapshot.');
            }
            $map[$key] = $this->interpreter === null ? ['link', $target] : ['link', $target, is_dir($path) ? 'dir' : 'file'];

            return;
        }
        if (is_dir($path)) {
            $map[$key] = ['directory', fileperms($path) & 0777];
            $names = scandir($path);
            if ($names === false) {
                throw new RuntimeException('Cannot read the Composer dependency tree.');
            }
            foreach ($names as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->walk($path.'/'.$name, $key.'/'.$name, $component, $map, $validateLinks);
                }
            }

            return;
        }
        if (! is_file($path)) {
            throw new RuntimeException('A non-file prevents an exact Composer snapshot.');
        }
        $map[$key] = ['file', $this->fileHash($path), fileperms($path) & 0777, filesize($path)];
        if ($this->interpreter !== null) {
            $modified = filemtime($path);
            if ($modified === false) {
                throw new RuntimeException('Cannot verify the Python source timestamp.');
            }
            $map[$key][] = $modified;
        }
    }

    private function validateLink(string $root, string $key, array $item, bool $validateLinks): void
    {
        $component = current(array_filter($this->components, static fn (string $part): bool => str_starts_with($key, $part.'/')));
        $path = $root.'/'.$key;
        $resolved = realpath($path);
        $directory = is_dir($path);
        if ($this->interpreter !== null && $directory && $key === $component.'/lib64' && $item[1] === 'lib'
            && $resolved !== false && SafePaths::norm($resolved) === SafePaths::norm($root.'/'.$component.'/lib')) {
            return; // Record the directory link itself; never traverse its target.
        }
        if ($this->interpreter !== null && ! $directory && $resolved !== false
            && preg_match('~^'.preg_quote($component, '~').'/bin/(?:python(?:[0-9]+(?:\.[0-9]+)?)?|\x{1D70B}thon)$~u', $key) === 1
            && strtolower(SafePaths::norm($resolved)) === strtolower($this->interpreter['path'])
            && hash_equals($this->interpreter['sha256'], $this->fileHash($resolved))) {
            return; // Exact CPython aliases, including 3.14's U+1D70B name; same pinned interpreter.
        }
        if ($directory || ($validateLinks && ($resolved === false || ! is_file($resolved) || ! SafePaths::inside($resolved, $root.'/'.$component)))) {
            throw new RuntimeException('An unsafe link prevents an exact dependency snapshot: path='.$key
                .'; target='.substr((string) $item[1], 0, 512).'; resolved='.($resolved === false ? 'missing' : SafePaths::norm($resolved))
                .'; trusted='.($this->interpreter['path'] ?? 'none').'.');
        }
    }

    private function copyComponents(string $source, string $destination): void
    {
        $manifest = $this->manifest($source, $source === $this->base);
        foreach ($manifest as $key => $item) {
            $from = $source.'/'.$key;
            $to = $destination.'/'.$key;
            if ($item[0] === 'absent') {
                continue;
            }
            if ($item[0] === 'directory') {
                $this->ensureDirectory($to);

                continue;
            }
            $this->ensureDirectory(dirname($to));
            if ($item[0] === 'link') {
                $type = $item[2] ?? 'file';
                // PHP can create a Windows file link for a relative directory
                // target. Ask libuv explicitly for the recorded directory kind.
                if (PHP_OS_FAMILY === 'Windows' && $type === 'dir') {
                    $this->nodeLinks('require("node:fs").symlinkSync(process.argv[1],process.argv[2],process.argv[3])', [$item[1], $to, $type]);
                } elseif (! @symlink($item[1], $to)) {
                    if (PHP_OS_FAMILY !== 'Windows') {
                        throw new RuntimeException('Cannot preserve the exact Composer file link.');
                    }
                    // libuv requests unprivileged file-link creation on Windows
                    // Developer Mode; PHP's symlink() may omit that flag. Keep
                    // target/path as arguments, never shell source or a junction.
                    $this->nodeLinks('require("node:fs").symlinkSync(process.argv[1],process.argv[2],process.argv[3])', [$item[1], $to, $type]);
                }
                clearstatcache(true, $to);
                if (! is_link($to)) {
                    throw new RuntimeException('Cannot preserve the exact Composer file link.');
                }
            } else {
                clearstatcache(true, $from);
                $modified = filemtime($from);
                if ($modified === false || ! copy($from, $to) || ! @chmod($to, $item[2] | 0200)
                    || $this->fileHash($to) !== $item[1] || ! @touch($to, $modified) || ! @chmod($to, $item[2])) {
                    throw new RuntimeException('Cannot preserve the exact Composer file bytes and mode, including its timestamp.');
                }
            }
        }
        foreach (array_reverse($manifest, true) as $key => $item) {
            if ($item[0] === 'directory' && ! @chmod($destination.'/'.$key, $item[1])) {
                throw new RuntimeException('Cannot preserve the Composer directory mode.');
            }
        }
    }

    private function nodeLinks(string $script, array $arguments = [], ?string $input = null): string
    {
        try {
            $process = new NativeProcess([(string) config('lab.lanes.node'), '-e', $script, ...$arguments],
                $this->base, ['NODE_OPTIONS' => false, 'NODE_PATH' => false], $input, 10);
            $process->mustRun();

            return $process->getOutput();
        } catch (Throwable $error) {
            throw new RuntimeException('Cannot preserve the exact Composer file link.', previous: $error);
        }
    }

    private function move(string $from, string $to): void
    {
        // Both absolute endpoints must stay in this application. No recursive
        // deletion is used; the outgoing tree remains in its recovery directory.
        $this->assertPath($from);
        $this->assertPath($to);
        $this->ensureDirectory(dirname($to));
        if (file_exists($to) || is_link($to) || ! rename($from, $to)) {
            throw new RuntimeException('Could not move a verified Composer component; recovery trees were retained.');
        }
    }

    private function assertPath(string $path): void
    {
        if (! SafePaths::inside($path, $this->base) || str_contains(SafePaths::norm($path), '/../')) {
            throw new RuntimeException('Composer recovery path escaped its application.');
        }
        $parent = dirname($path);
        while (! file_exists($parent)) {
            if (is_link($parent)) {
                throw new RuntimeException('A dangling link prevents safe Composer recovery.');
            }
            $parent = dirname($parent);
        }
        $real = realpath($parent);
        if ($real === false || strtolower(SafePaths::norm($real)) !== strtolower(SafePaths::norm($parent))
            || (strtolower(SafePaths::norm($real)) !== strtolower($this->base) && ! SafePaths::inside($real, $this->base))) {
            throw new RuntimeException('Composer recovery path resolves outside its application.');
        }
    }

    private function ensureDirectory(string $path): void
    {
        if (strtolower(SafePaths::norm($path)) === strtolower($this->base)) {
            return;
        }
        $this->assertPath($path);
        if (! is_dir($path)) {
            File::ensureDirectoryExists($path);
        }
        if (SafePaths::isLink($path) || strtolower(SafePaths::norm((string) realpath($path))) !== strtolower(SafePaths::norm($path))) {
            throw new RuntimeException('A directory link prevents safe Composer recovery.');
        }
    }

    private function directory(string $path): string
    {
        if (dirname(SafePaths::norm($path)) !== $this->root || preg_match('/^transaction-[0-9a-f]{24}$/', basename($path)) !== 1
            || SafePaths::isLink($path) || ! is_dir($path)) {
            throw new RuntimeException('Cannot verify the Composer snapshot directory.');
        }

        return $path;
    }

    private function stateBytes(): array
    {
        $file = (string) config('lab.certify.candidates');
        if (is_link($file) || (file_exists($file) && (! is_file($file) || SafePaths::isLink($file)))) {
            throw new RuntimeException('Candidate selection is not a regular file; Composer operation refused.');
        }
        if (! file_exists($file)) {
            return ['exists' => false, 'bytes' => null];
        }
        $bytes = file_get_contents($file);
        if ($bytes === false) {
            throw new RuntimeException('Cannot read the exact candidate selection bytes.');
        }

        return ['exists' => true, 'bytes' => base64_encode($bytes)];
    }

    private function decodeState(array $state): ?string
    {
        if (($state['exists'] ?? null) === false && ($state['bytes'] ?? null) === null) {
            return null;
        }
        $bytes = ($state['exists'] ?? null) === true && is_string($state['bytes'] ?? null) ? base64_decode($state['bytes'], true) : false;
        if ($bytes === false) {
            throw new RuntimeException('Cannot verify the preserved candidate selection bytes.');
        }

        return $bytes;
    }

    private function putState(array $state): void
    {
        $file = (string) config('lab.certify.candidates');
        if ($this->stateBytes() === $state) {
            return;
        }
        $bytes = $this->decodeState($state);
        if ($bytes === null) {
            if (file_exists($file) && ! unlink($file)) {
                throw new RuntimeException('Could not restore the original absence of candidate state.');
            }
        } else {
            File::replace($file, $bytes);
        }
        if ($this->stateBytes() !== $state) {
            throw new RuntimeException('Candidate state readback did not match the exact restore.');
        }
    }

    private function stateMap(array $state): array
    {
        try {
            $map = json_decode($this->decodeState($state) ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('Cannot decode the preserved candidate selection.', previous: $error);
        }
        if (! is_array($map) || ($map !== [] && array_is_list($map)) || count(array_filter($map, 'is_array')) !== count($map)) {
            throw new RuntimeException('The preserved candidate selection is not a valid map.');
        }

        return $map;
    }

    private function assertNoPending(): void
    {
        if (file_exists($this->root.'/pending.json') || is_link($this->root.'/pending.json')) {
            throw new RuntimeException('An unfinished Composer transaction is preserved; inspect its journal before changing candidates.');
        }
    }

    private function pending(array $record): void
    {
        File::replace($this->root.'/pending.json', self::encode($record));
    }

    private function finish(string $directory): void
    {
        $pending = $this->read($this->root.'/pending.json');
        if (($pending['path'] ?? null) !== $directory || ! unlink($this->root.'/pending.json')) {
            throw new RuntimeException('Could not close the Composer transaction journal. Recovery evidence was retained.');
        }
    }

    private function read(string $file): array
    {
        if (! is_file($file) || is_link($file) || SafePaths::isLink($file)) {
            throw new RuntimeException('Cannot verify the Composer snapshot metadata file.');
        }
        try {
            $decoded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new RuntimeException('Cannot decode the Composer snapshot metadata.', previous: $error);
        }
        if (! is_array($decoded)) {
            throw new RuntimeException('Cannot verify the Composer snapshot metadata.');
        }

        return $decoded;
    }

    private function writeOnce(string $file, array $record): void
    {
        $bytes = self::encode($record);
        $handle = @fopen($file, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Composer recovery evidence already exists or cannot be created.');
        }
        try {
            if (fwrite($handle, $bytes) !== strlen($bytes)) {
                throw new RuntimeException('Could not preserve the complete Composer recovery record.');
            }
        } finally {
            fclose($handle);
        }
        if (file_get_contents($file) !== $bytes) {
            throw new RuntimeException('Composer recovery record readback failed.');
        }
    }

    private function space(array $manifest): void
    {
        $bytes = array_sum(array_map(static fn (array $item): int => $item[0] === 'file' ? (int) $item[3] : 0, $manifest));
        $free = disk_free_space($this->base);
        if ($free === false || $free < $bytes * 2 + 32 * 1024 * 1024) {
            throw new RuntimeException('Insufficient space for a verified Composer snapshot and staged recovery. Nothing was changed.');
        }
    }

    private function fileHash(string $file): string
    {
        if (! is_file($file) || is_link($file) || SafePaths::isLink($file)) {
            throw new RuntimeException('Cannot hash an absent or linked Composer snapshot file.');
        }
        $hash = hash_file('sha256', $file);
        if ($hash === false) {
            throw new RuntimeException('Cannot hash the Composer snapshot bytes.');
        }

        return $hash;
    }

    private function hash(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    private static function encode(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)."\n";
    }
}
