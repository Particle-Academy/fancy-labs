<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

/**
 * What the kit site host comes with (resources/kit-site/kit.json): the WHOLE
 * kit, installed, and every published first-party package it leaves out, each
 * with its reason.
 *
 * A hand list drifts, so `unclassified()` names every published package that
 * is neither installed nor excluded, from `php artisan kit:status --json` in
 * px-ui-sandbox (the PackageRegistry the public site reads). `lab:kit-host
 * --check-kit=<file>` runs it.
 */
final class KitManifest
{
    /** @return array{npm: list<string>, composer: list<string>, excluded: array<string,string>, excluded_prefixes: array<string,string>} */
    public static function read(?string $path = null): array
    {
        $json = json_decode((string) file_get_contents($path ?? (string) config('lab.kit_site.manifest')), true, 512, JSON_THROW_ON_ERROR);

        return [
            'npm' => array_values($json['npm']),
            'composer' => array_values($json['composer']),
            'excluded' => (array) $json['excluded'],
            'excluded_prefixes' => (array) $json['excluded_prefixes'],
        ];
    }

    /**
     * @param  list<array{name:string, state:string}>  $kitStatus
     * @return list<string>
     */
    public static function unclassified(array $kitStatus, ?array $manifest = null): array
    {
        $manifest ??= self::read();
        $known = array_fill_keys([...$manifest['npm'], ...$manifest['composer'], ...array_keys($manifest['excluded'])], true);
        $out = [];

        foreach ($kitStatus as $row) {
            $name = (string) ($row['name'] ?? '');
            if (($row['state'] ?? '') !== 'published' || isset($known[$name])) {
                continue;
            }
            foreach (array_keys($manifest['excluded_prefixes']) as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    continue 2;
                }
            }
            $out[] = $name;
        }

        sort($out);

        return $out;
    }
}
