<?php

declare(strict_types=1);

namespace LabAgentFlo;

use ReflectionClass;
use RuntimeException;

/** Runs in the isolated consumer, without the lab container or its environment. */
final class Provenance
{
    public const NAME = 'particle-academy/agent-flo';

    public const FLOORS = ['particle-academy/prism' => '0.156.2', 'particle-academy/prism-harness' => '0.26.11'];

    public static function key(array $record, string $lock, string $driver): string
    {
        return hash('sha256', json_encode($record, JSON_THROW_ON_ERROR).'|'.hash('sha256', $lock).'|'.$driver);
    }

    public static function installed(string $host, array $record): array
    {
        if (($record['name'] ?? null) !== self::NAME || ! is_string($record['commit'] ?? null)
            || preg_match('/^[0-9a-f]{40}$/D', $record['commit']) !== 1 || empty($record['files'])
            || ! is_string($record['path'] ?? null) || ! is_string($record['version'] ?? null)) {
            throw new RuntimeException('Missing agent-flo selected commit provenance.');
        }
        $dependencies = [];
        foreach (['composer.lock', 'vendor/composer/installed.json'] as $file) {
            $data = self::json($host.'/'.$file);
            $packages = $data['packages'] ?? [];
            $selected = self::package($packages, self::NAME, $file);
            if (($selected['dist']['type'] ?? null) !== 'path'
                || ($selected['dist']['reference'] ?? null) !== $record['commit']
                || ($selected['dist']['url'] ?? null) !== $record['path']
                || ($selected['version'] ?? null) !== $record['version'] || isset($selected['source'])) {
                throw new RuntimeException('Agent-flo '.$file.' does not match the selected commit.');
            }
            foreach (self::FLOORS as $name => $floor) {
                $package = self::package($packages, $name, $file);
                $version = $package['version'] ?? '';
                if (! is_string($version) || preg_match('/^v?\d+\.\d+\.\d+$/D', $version) !== 1
                    || version_compare(ltrim($version, 'v'), $floor, '<')) {
                    throw new RuntimeException($name.' must resolve at least '.$floor.' before dispatch.');
                }
                if (isset($dependencies[$name]) && $dependencies[$name] !== $version) {
                    throw new RuntimeException('Agent-flo dependency lock and installed.json disagree: '.$name.'.');
                }
                $dependencies[$name] = $version;
            }
        }
        $expected = $record['files'];
        ksort($expected, SORT_STRING);
        $directory = $host.'/vendor/'.self::NAME;
        if (self::files($directory) !== $expected) {
            throw new RuntimeException('Agent-flo installed source bytes differ from the selected commit.');
        }

        return ['name' => self::NAME, 'commit' => $record['commit'], 'dependencies' => $dependencies,
            'lock_sha256' => hash_file('sha256', $host.'/composer.lock')];
    }

    /** Reflect only classes already exercised by the driver; never autoload for credit. */
    public static function loaded(string $host, array $record): array
    {
        $proof = self::installed($host, $record);
        $directory = (string) realpath($host.'/vendor/'.self::NAME);
        $loaded = [];
        foreach (['AgentFlo\\AgentFlo', 'AgentFlo\\Tools\\FloTools', 'AgentFlo\\Proposals\\Proposals', 'AgentFlo\\Delegations\\DelegationStore'] as $class) {
            if (! class_exists($class, false)) {
                throw new RuntimeException('Agent-flo required operation code was not loaded: '.$class.'.');
            }
            $file = (new ReflectionClass($class))->getFileName();
            $real = $file === false ? false : realpath($file);
            if ($real === false || ! str_starts_with(self::normal($real), self::normal($directory).'/')) {
                throw new RuntimeException('Agent-flo exercised code came from outside the selected host.');
            }
            $relative = substr(str_replace('\\', '/', $real), strlen(str_replace('\\', '/', $directory)) + 1);
            if (! isset($record['files'][$relative]) || hash_file('sha256', $real) !== $record['files'][$relative]) {
                throw new RuntimeException('Agent-flo exercised source bytes do not match the selected commit.');
            }
            $loaded[$relative] = $record['files'][$relative];
        }

        return $proof + ['loaded_files' => $loaded];
    }

    public static function files(string $directory): array
    {
        $root = realpath($directory);
        if ($root === false || ! is_dir($root) || is_link($directory) || self::normal($root) !== self::normal($directory)) {
            throw new RuntimeException('Agent-flo installed source must be an independent host directory.');
        }
        $files = [];
        $walk = function (string $relative) use (&$walk, &$files, $root): void {
            foreach (scandir($root.'/'.$relative) ?: [] as $name) {
                if (in_array($name, ['.', '..', '.git'], true)) {
                    continue;
                }
                $key = $relative.$name;
                $path = $root.'/'.$key;
                $real = realpath($path);
                if ($real === false || is_link($path) || self::normal($path) !== self::normal($real)) {
                    throw new RuntimeException('Agent-flo installed source contains a link or missing file.');
                }
                if (is_dir($path)) {
                    $walk($key.'/');
                } elseif (is_file($path)) {
                    $files[$key] = hash_file('sha256', $path);
                } else {
                    throw new RuntimeException('Agent-flo installed source contains a non-file.');
                }
            }
        };
        $walk('');
        ksort($files, SORT_STRING);

        return $files;
    }

    private static function package(array $packages, string $name, string $file): array
    {
        $hits = array_values(array_filter($packages, static fn ($p): bool => is_array($p) && ($p['name'] ?? null) === $name));
        if (count($hits) !== 1) {
            throw new RuntimeException('Agent-flo '.$file.' has missing or ambiguous package '.$name.'.');
        }

        return $hits[0];
    }

    private static function json(string $file): array
    {
        $data = is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : null;
        if (! is_array($data)) {
            throw new RuntimeException('Missing agent-flo provenance file: '.basename($file).'.');
        }

        return $data;
    }

    private static function normal(string $path): string
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');

        return PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
    }
}
