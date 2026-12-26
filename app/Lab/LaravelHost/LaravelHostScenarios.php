<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use RuntimeException;

/**
 * A `laravel-host` package's script (lanes/laravel-host/<lane>/scenarios.json):
 * which in-process scenario belongs to which step, the fixture's constants,
 * the path that proves the served host reads the run's own database
 * (`visible`), the environment every host process gets (`env`, with `{aux}`
 * standing for the auxiliary server's URL when the lane has one) and the live
 * leg's constants (`live`). Committed, read by the runner, the checks and both
 * drivers; never written by a run.
 */
final class LaravelHostScenarios
{
    /** @var array<string, array<string,mixed>> */
    private static array $docs = [];

    public static function path(string $repo): string
    {
        return LaravelHostPackages::laneDir($repo).'/scenarios.json';
    }

    /** @return array<string,mixed> */
    public static function load(string $repo): array
    {
        if (! isset(self::$docs[$repo])) {
            $doc = json_decode((string) @file_get_contents(self::path($repo)), true);
            if (! is_array($doc) || ! is_array($doc['steps'] ?? null) || ! is_array($doc['live'] ?? null) || ! is_array($doc['visible'] ?? null)) {
                throw new RuntimeException("lanes/laravel-host/{$repo} scenarios.json is missing or not the benchmark's script.");
            }
            self::$docs[$repo] = $doc;
        }

        return self::$docs[$repo];
    }

    /** Every in-process scenario id, in step order. @return list<string> */
    public static function inProcess(string $repo): array
    {
        $steps = self::load($repo)['steps'];

        return $steps === [] ? [] : array_values(array_merge(...array_values(array_map('array_values', $steps))));
    }

    /** Does the lane start an auxiliary server (lanes/laravel-host/<lane>/aux-server.php)? */
    public static function hasAux(string $repo): bool
    {
        return is_file(LaravelHostPackages::laneDir($repo).'/aux-server.php');
    }

    /** A committed consumer router may force dynamic files through the kernel. */
    public static function router(string $repo, string $host): string
    {
        $router = LaravelHostPackages::laneDir($repo).'/router.php';

        return is_file($router) ? $router : $host.'/vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php';
    }
}
