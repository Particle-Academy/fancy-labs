<?php

declare(strict_types=1);

namespace App\Lab\FlowUx;

use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use PharData;
use RecursiveIteratorIterator;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Derive a private resolved runtime; neither a shared install nor its registry is written. */
final class FlowUxFixture
{
    public const AUTO = '@particle-academy/fancy-auto-common';

    public const FLOW = '@particle-academy/fancy-flow';

    private const FORMAT = 1;

    public function ensure(string $source, ?array $candidate, ?string $flowReference = null): array
    {
        $packed = $candidate === null ? null : self::packed($candidate);
        $before = $this->fingerprint($source);
        $root = rtrim((string) config('lab.flow_ux.root', storage_path('app/flow-ux')), '/\\');
        File::ensureDirectoryExists($root);
        $key = hash('sha256', json_encode([self::FORMAT, $before, $packed['identity'] ?? null, $flowReference], JSON_THROW_ON_ERROR));
        $directory = $root.'/'.$key;
        $lock = fopen($root.'/runtime.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the Flow UX runtime.');
        }
        try {
            if (file_exists($directory)) {
                $info = json_decode(File::get($directory.'/fixture.json'), true, flags: JSON_THROW_ON_ERROR);
                $this->job($info);

                return $info;
            }
            $temporary = $directory.'.building';
            if (file_exists($temporary) || is_link($temporary)) {
                throw new RuntimeException('An unfinished Flow UX runtime remains; inspect it before retrying.');
            }
            $runtime = $temporary.'/runtime';
            File::ensureDirectoryExists($runtime);
            foreach (['package.json', 'package-lock.json'] as $name) {
                if (! copy($source.'/'.$name, $runtime.'/'.$name)) {
                    throw new RuntimeException('Cannot preserve the resolved npm ledger.');
                }
            }
            // Preflight above rejects directory/escaping links. Node preserves
            // relative file links on Windows without PHP's symlink privilege.
            $copy = new Process([(string) config('lab.lanes.node'), '-e',
                'require("node:fs").cpSync(process.argv[1],process.argv[2],{recursive:true,dereference:false,verbatimSymlinks:true,force:false,errorOnExist:true});',
                (string) realpath($source.'/node_modules'), $runtime.'/node_modules'], base_path(), KitProcessEnv::make(':memory:'), null,
                (int) config('lab.flow_ux.prepare_timeout_seconds', 120));
            $copy->mustRun();
            $unchanged = $this->fingerprint($runtime, ignoreAuto: true);
            if ($packed !== null) {
                $this->replace($runtime, $packed);
            }
            if ($unchanged !== $this->fingerprint($runtime, ignoreAuto: true) || $before !== $this->fingerprint($source)) {
                throw new RuntimeException('Nonselected resolved bytes changed during Flow UX preparation.');
            }
            $info = ['format' => self::FORMAT, 'base' => $directory.'/runtime', 'candidate' => $packed['identity'] ?? null,
                'source_sha256' => $before, 'runtime_sha256' => $this->fingerprint($runtime), 'flow_reference' => $flowReference];
            File::put($temporary.'/fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            if (! rename($temporary, $directory)) {
                throw new RuntimeException('Cannot publish the completed Flow UX runtime.');
            }
            $this->job($info);

            return $info;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function job(array $fixture): array
    {
        $root = rtrim((string) config('lab.flow_ux.root', storage_path('app/flow-ux')), '/\\');
        $base = $fixture['base'] ?? null;
        if (($fixture['format'] ?? null) !== self::FORMAT || ! is_string($base)
            || (new SafePaths($root))->contained($base) === null || SafePaths::isLink($base)
            || ($fixture['runtime_sha256'] ?? null) !== $this->fingerprint($base)) {
            throw new RuntimeException('Flow UX runtime bytes differ from the captured fixture.');
        }
        $selected = $fixture['candidate'] ?? null;
        if ($selected !== null) {
            $packed = self::packed($selected);
            foreach ($packed['files'] as $relative => $bytes) {
                $path = $base.'/node_modules/'.self::AUTO.'/'.$relative;
                if (! is_file($path) || hash_file('sha256', $path) !== hash('sha256', $bytes)) {
                    throw new RuntimeException('Selected auto-common bytes differ from its artifact.');
                }
            }
        }
        $packages = [];
        foreach ([self::AUTO, self::FLOW] as $name) {
            $packageRoot = $base.'/node_modules/'.$name;
            $manifest = json_decode(File::get($packageRoot.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
            $files = [];
            foreach ($this->tree($packageRoot) as $relative => $entry) {
                if ($entry[0] === 'file' && ! in_array('node_modules', explode('/', $relative), true)) {
                    $files[$relative] = $entry[1];
                }
            }
            $packages[$name] = ['version' => $manifest['version'], 'reference' => $name === self::AUTO ? ($selected['commit'] ?? null) : ($fixture['flow_reference'] ?? null), 'files' => $files];
        }

        return ['base' => $base, 'packages' => $packages, 'limits' => [
            'max_functions' => (int) config('lab.flow_ux.max_functions', 256),
            'max_source_bytes' => (int) config('lab.flow_ux.max_source_bytes', 10 * 1024 * 1024),
        ]];
    }

    public function usage(array $fixture, array $report): array
    {
        $job = $this->job($fixture);
        $measurement = $report['measurement'] ?? null;
        if (($report['ok'] ?? null) !== true || ($measurement['schema'] ?? null) !== 'flow-ux-execution-v1'
            || ($measurement['phase'] ?? null) !== 'after-imports' || count($measurement['packages'] ?? []) !== 2) {
            throw new RuntimeException('Flow UX has no complete measured execution; credit refused.');
        }
        $used = [];
        foreach ([self::AUTO => 'fancy-auto-common', self::FLOW => 'fancy-flow'] as $name => $repo) {
            $rows = array_values(array_filter($measurement['packages'], static fn ($row): bool => is_array($row) && ($row['name'] ?? null) === $name));
            $row = $rows[0] ?? [];
            $expected = $job['packages'][$name];
            if (count($rows) !== 1 || ($row['version'] ?? null) !== $expected['version'] || ! array_key_exists('reference', $row)
                || $row['reference'] !== $expected['reference'] || ! is_array($row['functions'] ?? null) || $row['functions'] === []
                || count($row['functions']) > $job['limits']['max_functions']) {
                throw new RuntimeException('The selected package has no matching own execution evidence.');
            }
            foreach ($row['functions'] as $function) {
                if (! is_array($function) || ! is_string($function['file'] ?? null)
                    || in_array('node_modules', explode('/', $function['file']), true)
                    || ! is_string($expected['files'][$function['file']] ?? null) || ! is_string($function['sha256'] ?? null)
                    || preg_match('/^[0-9a-f]{64}$/D', $function['sha256']) !== 1 || $expected['files'][$function['file']] !== $function['sha256']
                    || (new SafePaths($fixture['base'].'/node_modules/'.$name))->contained($fixture['base'].'/node_modules/'.$name.'/'.$function['file']) === null
                    || ! is_int($function['count'] ?? null) || $function['count'] < 1 || ! is_int($function['start'] ?? null)
                    || ! is_int($function['end'] ?? null) || $function['start'] < 0 || $function['end'] <= $function['start']) {
                    throw new RuntimeException('Invalid selected-byte function execution; credit refused.');
                }
                $source = File::get($fixture['base'].'/node_modules/'.$name.'/'.$function['file']);
                $length = intdiv(strlen(mb_convert_encoding($source, 'UTF-16LE', 'UTF-8')), 2);
                if ($function['end'] > $length || (($function['name'] ?? '') === '' && $function['start'] === 0 && $function['end'] === $length)) {
                    throw new RuntimeException('Module loading is not own function execution; credit refused.');
                }
            }
            $used[] = ['repo' => $repo, 'name' => $name, 'ecosystem' => 'npm', 'version' => $expected['version'], 'reference' => $expected['reference']];
        }

        return $used;
    }

    private static function packed(array $candidate): array
    {
        $tarball = $candidate['tarball'] ?? null;
        if (($candidate['name'] ?? null) !== self::AUTO || ! is_string($candidate['commit'] ?? null) || preg_match('/^[0-9a-f]{40}$/D', $candidate['commit']) !== 1
            || ! is_string($tarball) || ! is_file($tarball) || ($candidate['integrity'] ?? null) !== 'sha512-'.base64_encode(hash_file('sha512', $tarball, true))) {
            throw new RuntimeException('Selected auto-common artifact integrity cannot be verified; no release fallback.');
        }
        $archive = new PharData($tarball);
        $prefix = 'phar://'.str_replace('\\', '/', $archive->getPath()).'/package/';
        $files = [];
        $total = 0;
        $maxBytes = (int) config('lab.flow_ux.max_artifact_bytes', 64 * 1024 * 1024);
        $maxFiles = (int) config('lab.flow_ux.max_artifact_files', 4096);
        if ($maxBytes < 1 || $maxFiles < 1) {
            throw new RuntimeException('Flow UX artifact limits must be positive.');
        }
        foreach (new RecursiveIteratorIterator($archive) as $file) {
            $path = str_replace('\\', '/', $file->getPathname());
            $relative = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : '';
            if (! $file->isFile() || $file->isLink() || $relative === '' || preg_match('~[:\\\\\x00-\x1f]~', $relative)
                || array_intersect(explode('/', $relative), ['', '.', '..', 'node_modules']) !== []
                || preg_match('~(?:^|/)\.env(?:\.|/|$)~i', $relative)) {
                throw new RuntimeException('Unsafe auto-common tarball entry.');
            }
            $total += $file->getSize();
            if ($total > $maxBytes || count($files) >= $maxFiles) {
                throw new RuntimeException('Auto-common artifact exceeds the configured content limit.');
            }
            $files[$relative] = $file->getContent();
        }
        $manifest = json_decode($files['package.json'] ?? '', true, flags: JSON_THROW_ON_ERROR);
        if (($manifest['name'] ?? null) !== self::AUTO || ($manifest['version'] ?? null) !== ($candidate['version'] ?? null)) {
            throw new RuntimeException('Selected auto-common artifact identity differs.');
        }

        return ['identity' => array_intersect_key($candidate, array_flip(['name', 'commit', 'tarball', 'integrity', 'version'])), 'manifest' => $manifest, 'files' => $files];
    }

    private function replace(string $runtime, array $packed): void
    {
        $root = $runtime.'/node_modules/'.self::AUTO;
        $before = json_decode(File::get($root.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['dependencies', 'optionalDependencies', 'peerDependencies', 'peerDependenciesMeta'] as $key) {
            if (($before[$key] ?? []) !== ($packed['manifest'][$key] ?? [])) {
                throw new RuntimeException('Auto-common dependency constraints changed; resolving or loosening the retained graph is refused.');
            }
        }
        $safe = new SafePaths($root);
        foreach (scandir($root) ?: [] as $name) {
            if (in_array($name, ['.', '..', 'node_modules'], true)) {
                continue;
            }
            if (! $safe->delete($root.'/'.$name)['ok']) {
                throw new RuntimeException('Cannot replace private auto-common files.');
            }
        }
        foreach ($packed['files'] as $relative => $bytes) {
            File::ensureDirectoryExists(dirname($root.'/'.$relative));
            File::put($root.'/'.$relative, $bytes);
        }
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $name) {
            $lock = json_decode(File::get($runtime.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
            $key = 'node_modules/'.self::AUTO;
            if (! isset($lock['packages'][$key])) {
                throw new RuntimeException('The source runtime does not describe auto-common in both npm ledgers.');
            }
            $lock['packages'][$key] = array_replace($lock['packages'][$key], ['version' => $packed['identity']['version'],
                'integrity' => $packed['identity']['integrity'], 'resolved' => 'file:'.str_replace('\\', '/', $packed['identity']['tarball'])]);
            File::put($runtime.'/'.$name, json_encode($lock, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        }
    }

    private function fingerprint(string $base, bool $ignoreAuto = false): string
    {
        $tree = [];
        foreach (['package.json', 'package-lock.json'] as $name) {
            if (! is_file($base.'/'.$name)) {
                throw new RuntimeException('A resolved runtime needs its existing npm ledgers.');
            }
            $tree[$name] = ['file', hash_file('sha256', $base.'/'.$name)];
        }
        $tree += $this->tree((string) realpath($base.'/node_modules'), 'node_modules');
        if ($ignoreAuto) {
            $selected = 'node_modules/'.self::AUTO;
            foreach (array_keys($tree) as $path) {
                if (str_starts_with($path, $selected.'/') && ! str_starts_with($path, $selected.'/node_modules/')) {
                    unset($tree[$path]);
                }
            }
            foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $name) {
                $lock = json_decode(File::get($base.'/'.$name), true, flags: JSON_THROW_ON_ERROR);
                unset($lock['packages'][$selected]);
                $tree[$name] = ['ledger', $lock];
            }
        }
        ksort($tree);

        return hash('sha256', json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    private function tree(string $root, string $prefix = ''): array
    {
        if (! is_dir($root)) {
            throw new RuntimeException('Missing private runtime directory.');
        }
        $result = [];
        $walk = function (string $directory, string $relative) use (&$walk, &$result, $root): void {
            foreach (scandir($directory) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $directory.'/'.$name;
                $key = ltrim($relative.'/'.$name, '/');
                if (preg_match('/^\.env(?:\.|$)/i', $name)) {
                    throw new RuntimeException('An environment file prevents a private runtime copy; contents remain unread.');
                }
                if (SafePaths::isLink($path)) {
                    $target = readlink($path);
                    if (! is_link($path) || is_dir($path) || $target === false || preg_match('~^(?:[/\\\\]|[A-Za-z]:)~', $target)
                        || (new SafePaths($root))->contained((string) realpath($path)) === null) {
                        throw new RuntimeException('A directory or escaping link prevents a private runtime.');
                    }
                    $result[$key] = ['link', $target];
                } elseif (is_dir($path)) {
                    $walk($path, $key);
                } elseif (is_file($path)) {
                    $result[$key] = ['file', hash_file('sha256', $path)];
                } else {
                    throw new RuntimeException('Unreadable resolved runtime file.');
                }
            }
        };
        $walk($root, $prefix);

        return $result;
    }
}
