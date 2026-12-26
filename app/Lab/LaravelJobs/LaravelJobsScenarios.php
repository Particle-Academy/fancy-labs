<?php

declare(strict_types=1);

namespace App\Lab\LaravelJobs;

use RuntimeException;

/**
 * The benchmark's script (lanes/laravel-jobs/scenarios.json): which in-process
 * scenario belongs to which step, the fixture's constants (the four secrets an
 * application carries, the seeded slugs, the twelve JobsClient methods), and
 * where each came from in laravel-jobs-reference. Committed, read by the runner,
 * the checks and both drivers; never written by a run.
 */
final class LaravelJobsScenarios
{
    /** @var array<string,mixed>|null */
    private static ?array $doc = null;

    public static function path(): string
    {
        return base_path('lanes/laravel-jobs/scenarios.json');
    }

    /** @return array<string,mixed> */
    public static function load(): array
    {
        if (self::$doc === null) {
            $doc = json_decode((string) @file_get_contents(self::path()), true);
            if (! is_array($doc) || ! is_array($doc['steps'] ?? null) || ! is_array($doc['live'] ?? null)) {
                throw new RuntimeException('lanes/laravel-jobs/scenarios.json is missing or not the benchmark\'s script.');
            }
            self::$doc = $doc;
        }

        return self::$doc;
    }

    /** Every in-process scenario id, in step order. @return list<string> */
    public static function inProcess(): array
    {
        return array_values(array_merge(...array_values(array_map('array_values', self::load()['steps']))));
    }

    /** How many observations a full run makes: the in-process scenarios, and the client leg's. */
    public static function count(): int
    {
        $live = self::load()['live'];

        // board (4) + canary (1) + one per client method + spoofing (3)
        return count(self::inProcess()) + 4 + 1 + count($live['client_methods']) + 3;
    }
}
