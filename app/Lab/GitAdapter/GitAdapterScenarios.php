<?php

declare(strict_types=1);

namespace App\Lab\GitAdapter;

use RuntimeException;

/**
 * The benchmark's scenarios (lanes/git-adapter/scenarios.json): for each
 * provider, the routes the fake server answers and the outcome the fancy-git
 * contract says comes back. Committed, read by the runner, the server and both
 * drivers; never written by a run.
 */
final class GitAdapterScenarios
{
    public const CURRENT = 2;

    /** @var array<int,array<string,mixed>> */
    private static array $docs = [];

    public static function path(int $version = self::CURRENT): string
    {
        return match ($version) {
            1 => base_path('lanes/git-adapter/scenarios-v1.json'),
            self::CURRENT => base_path('lanes/git-adapter/scenarios.json'),
            default => throw new RuntimeException("Unsupported git-adapter scenario version {$version}."),
        };
    }

    /** @return array<string,mixed> */
    public static function load(int $version = self::CURRENT): array
    {
        if (! isset(self::$docs[$version])) {
            $doc = json_decode((string) @file_get_contents(self::path($version)), true);
            if (! is_array($doc) || ! is_array($doc['providers'] ?? null) || ($doc['version'] ?? null) !== $version) {
                throw new RuntimeException("Git-adapter scenario version {$version} is missing or not its declared document.");
            }
            self::$docs[$version] = $doc;
        }

        return self::$docs[$version];
    }

    /** @return array<string,mixed> */
    public static function provider(string $provider, int $version = self::CURRENT): array
    {
        return self::load($version)['providers'][$provider] ?? throw new RuntimeException("No git-adapter scenarios for {$provider}.");
    }

    /** @return list<array<string,mixed>> */
    public static function all(string $provider, int $version = self::CURRENT): array
    {
        return array_values(self::provider($provider, $version)['scenarios']);
    }

    /**
     * An expectation with every {"$ref": name} replaced by the provider's data
     * and the {origin} / {base} / {api} placeholders filled from the run.
     *
     * @param  array{origin:string, base:string, api:string}  $vars
     */
    public static function resolve(string $provider, mixed $value, array $vars, int $version = self::CURRENT): mixed
    {
        if (is_array($value)) {
            if (isset($value['$ref']) && is_string($value['$ref'])) {
                return self::resolve($provider, self::provider($provider, $version)['data'][$value['$ref']] ?? null, $vars, $version);
            }

            return array_map(static fn (mixed $v): mixed => self::resolve($provider, $v, $vars, $version), $value);
        }

        return is_string($value) ? str_replace(['{origin}', '{base}', '{api}'], [$vars['origin'], $vars['base'], $vars['api']], $value) : $value;
    }
}
