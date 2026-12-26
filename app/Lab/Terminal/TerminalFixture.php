<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Gc\LabGc;
use App\Lab\Gc\SafePaths;
use App\Lab\KitSite\KitHostBuildFailed;
use App\Lab\KitSite\KitProcessEnv;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;

/** Immutable consumer projects; neither shared modules nor the candidate registry are written. */
class TerminalFixture
{
    /** Verify the captured immutable fixture without reading a later registry selection. */
    public function assertRetained(array $info): void
    {
        $root = TerminalPackages::config()['root'];
        if (! is_string($info['dir'] ?? null) || ! is_string($info['key'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/D', $info['key']) !== 1 || ! is_array($info['selected'] ?? null)
            || ! is_array($info['sources'] ?? null) || ! is_string($info['focus'] ?? null)
            || (new SafePaths($root.'/fixtures'))->contained($info['dir']) === null) {
            throw new RuntimeException('The terminal receipt has no captured retained fixture.');
        }
        $this->verify($info['dir'], $info, $info['selected'], $info['key'], $info['sources'], $info['focus']);
        $history = new FixtureCandidateHistory($root);
        foreach ($info['selected'] as $entry) {
            if (($entry['artifact'] ?? null) !== $history->snapshot($entry + ['ecosystem' => 'npm', 'kind' => 'fixture-tarball'])
                || ! hash_equals($entry['integrity'], 'sha512-'.base64_encode(hash_file('sha512', $entry['tarball'], true)))) {
                throw new RuntimeException('The captured terminal artifact changed after installation.');
            }
        }
    }

    public function ensure(string $focus, array $requested = [], ?callable $say = null): array
    {
        $say ??= static fn (string $message) => null;
        $selected = (new TerminalCandidates)->selected($focus, $requested);
        $root = rtrim(TerminalPackages::config()['root'], '/\\');
        if (SafePaths::isLink($root)) {
            throw new RuntimeException('The terminal fixture root must be a physical private directory.');
        }
        File::ensureDirectoryExists($root.'/fixtures');
        $sources = [];
        foreach (File::files(base_path('lanes/terminal')) as $file) {
            $sources[$file->getFilename()] = hash_file('sha256', $file->getPathname());
        }
        ksort($sources, SORT_STRING);
        $dependencies = [];
        foreach ($selected as $entry) {
            $dependencies[$entry['name']] = 'file:'.str_replace('\\', '/', $entry['tarball']);
        }
        ksort($dependencies, SORT_STRING);
        $manifest = ['name' => 'flabs-terminal-consumer', 'private' => true, 'type' => 'module', 'dependencies' => $dependencies];
        $key = hash('sha256', json_encode(['format' => 1, 'focus' => $focus, 'selected' => $selected,
            'sources' => $sources, 'manifest' => $manifest], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $directory = $root.'/fixtures/'.$key;
        $lock = fopen($root.'/fixtures.lock', 'c');
        if ($lock === false || ! flock($lock, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the private terminal fixture.');
        }
        try {
            if (file_exists($directory) || is_link($directory)) {
                $record = $directory.'/.terminal-fixture.json';
                if (! is_file($record)) {
                    throw new RuntimeException('An unfinished terminal fixture remains; inspect it before retrying.');
                }
                $info = json_decode(File::get($record), true, flags: JSON_THROW_ON_ERROR);
                $this->verify($directory, $info, $selected, $key, $sources, $focus);
                LabGc::touch($directory);

                return $info;
            }
            $temporary = $directory.'.building';
            if (file_exists($temporary) || is_link($temporary)) {
                throw new RuntimeException('An unfinished terminal fixture remains; inspect it before retrying.');
            }
            File::ensureDirectoryExists($temporary.'/driver');
            foreach ($sources as $name => $digest) {
                File::copy(base_path('lanes/terminal/'.$name), $temporary.'/driver/'.$name);
            }
            File::put($temporary.'/package.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            File::put($temporary.'/.npmrc', "ignore-scripts=true\n");
            $this->install($temporary, $selected, $say);
            $this->installed($temporary, $selected);
            $candidates = [];
            foreach ($selected as $entry) {
                $candidates[$entry['repo']] = $entry + ['ecosystem' => 'npm'];
            }
            $info = ['format' => 1, 'key' => $key, 'dir' => $directory, 'focus' => $focus, 'selected' => $selected, 'candidates' => $candidates,
                'sources' => $sources, 'manifest_sha256' => hash_file('sha256', $temporary.'/package.json'),
                'lock_sha256' => hash_file('sha256', $temporary.'/package-lock.json'),
                'modules_sha256' => $this->modules($temporary, $selected)];
            File::put($temporary.'/.terminal-fixture.json', json_encode($info, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            if (! rename($temporary, $directory)) {
                throw new RuntimeException('Cannot publish the completed private terminal fixture.');
            }
            $this->verify($directory, $info, $selected, $key, $sources, $focus);
            LabGc::touch($directory);

            return $info;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    protected function install(string $directory, array $selected, callable $say): void
    {
        $say('terminal fixture: npm install without lifecycle scripts');
        $process = new Process([(string) config('lab.kit_site.npm'), 'install', '--ignore-scripts', '--no-audit', '--no-fund'],
            $directory, KitProcessEnv::make(':memory:'), null,
            TerminalPackages::config()['build_timeout_seconds']);
        $process->run();
        File::put($directory.'/build.log', $process->getOutput().$process->getErrorOutput());
        if (! $process->isSuccessful()) {
            throw new KitHostBuildFailed('terminal npm install', $directory.'/build.log',
                'The isolated terminal consumer could not be installed. Inspect build.log; it was not retried.');
        }
    }

    private function verify(string $directory, array $info, array $selected, string $key, array $sources, string $focus): void
    {
        if (($info['format'] ?? null) !== 1 || ($info['key'] ?? null) !== $key || ($info['selected'] ?? null) !== $selected
            || ($info['focus'] ?? null) !== $focus || ! is_file($directory.'/.npmrc') || File::get($directory.'/.npmrc') !== "ignore-scripts=true\n"
            || ($info['sources'] ?? null) !== $sources || ($info['dir'] ?? null) !== $directory
            || SafePaths::isLink($directory) || ! is_file($directory.'/package.json') || ! is_file($directory.'/package-lock.json')
            || ($info['manifest_sha256'] ?? null) !== hash_file('sha256', $directory.'/package.json')
            || ($info['lock_sha256'] ?? null) !== hash_file('sha256', $directory.'/package-lock.json')
            || ($info['modules_sha256'] ?? null) !== $this->modules($directory, $selected)) {
            throw new RuntimeException('The retained terminal fixture differs from its recorded bytes.');
        }
        foreach ($sources as $name => $digest) {
            if (! is_file($directory.'/driver/'.$name) || hash_file('sha256', $directory.'/driver/'.$name) !== $digest) {
                throw new RuntimeException('The retained terminal driver differs from its recorded source.');
            }
        }
        $this->installed($directory, $selected);
    }

    private function modules(string $directory, array $selected): string
    {
        $entry = reset($selected);

        return (new FixtureCandidateHistory(TerminalPackages::config()['root']))->snapshot([
            'ecosystem' => 'npm', 'kind' => 'isolated-npm', 'name' => $entry['name'],
            'commit' => $entry['commit'], 'path' => $directory.'/node_modules',
        ])['sha256'];
    }

    private function installed(string $directory, array $selected): void
    {
        $safe = new SafePaths($directory);
        foreach (['package-lock.json', 'node_modules/.package-lock.json'] as $file) {
            if (! is_file($directory.'/'.$file)) {
                throw new RuntimeException('The terminal consumer has no complete resolved npm ledger.');
            }
            $lock = json_decode(File::get($directory.'/'.$file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($selected as $entry) {
                $row = $lock['packages']['node_modules/'.$entry['name']] ?? [];
                if (($row['integrity'] ?? null) !== $entry['integrity'] || ($row['link'] ?? false) === true) {
                    throw new RuntimeException('The installed terminal candidate differs from its selected packed integrity.');
                }
            }
        }
        foreach ($selected as $entry) {
            $root = $directory.'/node_modules/'.$entry['name'];
            if ($safe->contained($root) === null || ! is_dir($root) || SafePaths::isLink($root)) {
                throw new RuntimeException('The selected terminal package leaves its private project.');
            }
            $files = [];
            $this->files($root, '', $files);
            ksort($files, SORT_STRING);
            if ($files !== $entry['files']) {
                throw new RuntimeException('The installed terminal candidate bytes differ from its selected packed files.');
            }
        }
    }

    private function files(string $root, string $prefix, array &$files): void
    {
        foreach (scandir($root) ?: [] as $name) {
            if (in_array($name, ['.', '..'], true) || ($prefix === '' && $name === 'node_modules')) {
                continue;
            }
            $path = $root.'/'.$name;
            $relative = $prefix.$name;
            if (SafePaths::isLink($path)) {
                throw new RuntimeException('The installed terminal root contains a file link.');
            }
            if (is_dir($path)) {
                $this->files($path, $relative.'/', $files);
            } elseif (is_file($path)) {
                $files[$relative] = hash_file('sha256', $path);
            } else {
                throw new RuntimeException('The installed terminal root contains a non-file entry.');
            }
        }
    }
}
