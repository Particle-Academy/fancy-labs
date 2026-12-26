<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

/**
 * Which first-party Composer packages a run LOADED, from the recording
 * autoloader's class log (resources/kit-site/record-classes.php).
 *
 * A package whose only loaded class is its service provider BOOTED but was
 * never used: Laravel boots every discovered provider on every request. It is
 * listed as `booted_only`, never as loaded, or every installed package would
 * read as covered.
 *
 * ## The starter kit
 *
 * A kit host (a project with `.kit-host.json`) IS the starter kit, so its own
 * PSR-4 roots (`App\`, ...) are recorded too. A class there is the starter
 * kit's when its file is in the project and is NOT one the lab's overlay put
 * there (the overlay list the build recorded). A host with no recorded overlay
 * cannot tell the two apart, and credits nothing.
 */
final class LoadedClasses
{
    /** @return list<string> the first-party PSR-4 roots (and a kit host's own), longest first */
    public static function prefixes(string $projectDir): array
    {
        $out = self::namespaces($projectDir);
        foreach (self::starterRoots($projectDir) ?? [] as $prefix => $dir) {
            $out[$prefix] ??= KitSiteHost::STARTER_NAME;
        }

        return array_keys(self::longestFirst($out));
    }

    /** @return array{loaded: list<string>, booted_only: list<string>, classes: int} */
    public static function packages(string $projectDir, string $log): array
    {
        if (! is_file($log)) {
            return ['loaded' => [], 'booted_only' => [], 'classes' => 0];
        }

        $namespaces = self::namespaces($projectDir);
        $starterRoots = self::starterRoots($projectDir);
        $overlay = array_fill_keys(self::overlay($projectDir) ?? [], true);
        $classes = array_values(array_unique(array_filter(array_map('trim', explode("\n", (string) file_get_contents($log))))));
        $used = [];
        $booted = [];
        $counted = 0;

        foreach ($classes as $class) {
            $package = null;
            foreach ($namespaces as $prefix => $name) {
                if (str_starts_with($class, $prefix)) {
                    $package = $name;
                    break;
                }
            }

            if ($package === null && $starterRoots !== null) {
                foreach ($starterRoots as $prefix => $dir) {
                    if (! str_starts_with($class, $prefix)) {
                        continue;
                    }
                    $file = trim($dir, '/').'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
                    if (! isset($overlay[$file]) && is_file($projectDir.'/'.$file)) {
                        $package = KitSiteHost::STARTER_NAME;
                    }
                    break;
                }
            }

            if ($package === null) {
                continue;
            }
            $counted++;
            if (str_ends_with($class, 'ServiceProvider')) {
                $booted[$package] = true;
            } else {
                $used[$package] = true;
            }
        }

        $loaded = array_keys($used);
        sort($loaded);
        $bootedOnly = array_values(array_diff(array_keys($booted), $loaded));
        sort($bootedOnly);

        return ['loaded' => $loaded, 'booted_only' => $bootedOnly, 'classes' => $counted];
    }

    /** @return array<string,string> prefix => package, longest prefix first */
    private static function namespaces(string $projectDir): array
    {
        $file = $projectDir.'/composer.lock';
        $lock = is_file($file) ? (json_decode((string) file_get_contents($file), true) ?: []) : [];
        $out = [];

        foreach ([...($lock['packages'] ?? []), ...($lock['packages-dev'] ?? [])] as $p) {
            $name = strtolower((string) ($p['name'] ?? ''));
            if (! str_starts_with($name, 'particle-academy/')) {
                continue;
            }
            foreach (array_keys($p['autoload']['psr-4'] ?? []) as $prefix) {
                $out[(string) $prefix] = $name;
            }
        }

        return self::longestFirst($out);
    }

    /**
     * A kit host's own PSR-4 roots (prefix => directory), or null when the
     * project is not a kit host built from the starter kit with a recorded
     * overlay.
     *
     * @return array<string,string>|null
     */
    private static function starterRoots(string $projectDir): ?array
    {
        if (self::overlay($projectDir) === null || ! is_file($projectDir.'/composer.json')) {
            return null;
        }
        $composer = json_decode((string) file_get_contents($projectDir.'/composer.json'), true) ?: [];
        if (strtolower((string) ($composer['name'] ?? '')) !== KitSiteHost::STARTER_NAME) {
            return null;
        }

        $roots = [];
        foreach ($composer['autoload']['psr-4'] ?? [] as $prefix => $dir) {
            if (is_string($dir)) {
                $roots[(string) $prefix] = $dir;
            }
        }

        return self::longestFirst($roots);
    }

    /** @return list<string>|null the overlay files the host build recorded, or null */
    private static function overlay(string $projectDir): ?array
    {
        $file = $projectDir.'/.kit-host.json';
        $info = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        return is_array($info) && is_array($info['overlay'] ?? null) ? array_values(array_map('strval', $info['overlay'])) : null;
    }

    /**
     * @param  array<string,string>  $map
     * @return array<string,string>
     */
    private static function longestFirst(array $map): array
    {
        uksort($map, static fn (string $a, string $b): int => strlen($b) <=> strlen($a) ?: strcmp($a, $b));

        return $map;
    }
}
