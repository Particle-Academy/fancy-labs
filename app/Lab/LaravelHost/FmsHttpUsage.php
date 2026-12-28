<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use JsonException;
use RuntimeException;

final class FmsHttpUsage
{
    public static function collect(array $summary): array
    {
        $directory = $summary['run_dir'] ?? null;
        $lane = $summary['lane_id'] ?? null;
        if (! is_string($directory) || ! is_int($lane) || $lane < 1 || realpath($directory) === false
            || realpath($directory) !== realpath(rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$lane)
            || ($summary['driver_exit'] ?? null) !== 0) {
            throw new RuntimeException('FMS credit needs the original completed lane receipts.');
        }
        $paths = new SafePaths($directory);
        foreach (['fms-job.json', 'fms-result.json', 'fms-driver-exit.json', 'fms-execution.jsonl'] as $file) {
            if ($paths->contained($directory.'/'.$file) === null) {
                throw new RuntimeException('An FMS receipt is absent or linked outside its own run.');
            }
        }
        $job = FmsHttpCandidate::read($directory.'/fms-job.json');
        $result = FmsHttpCandidate::read($directory.'/fms-result.json');
        $exit = FmsHttpCandidate::read($directory.'/fms-driver-exit.json');
        $host = $job['host'] ?? null;
        if (($job['schema'] ?? null) !== 'flabs.fms-job.v1' || ($job['lane_id'] ?? null) !== $lane || ! is_string($host)
            || ($summary['project_dir'] ?? null) !== $host || ($exit['exit'] ?? null) !== 0
            || ($exit['result_sha256'] ?? null) !== hash_file('sha256', $directory.'/fms-result.json')
            || ($exit['trace_sha256'] ?? null) !== hash_file('sha256', $directory.'/fms-execution.jsonl')
            || ($result['job_sha256'] ?? null) !== hash_file('sha256', $directory.'/fms-job.json')) {
            throw new RuntimeException('FMS credit refuses changed or foreign original consumer receipts.');
        }
        $selected = $job['selected'] ?? [];
        if (! is_array($selected)) {
            throw new RuntimeException('FMS credit is missing its selected candidate.');
        }
        FmsHttpCandidate::verify($host, $selected);
        self::verifySource($host, $job['source_hashes'] ?? []);
        $limit = (int) config('lab.laravel_host.fms_trace_records', 512);
        if (($job['trace_records'] ?? null) !== $limit || ! is_string($job['nonce'] ?? null)) {
            throw new RuntimeException('FMS execution bounds or nonce differ from the original job.');
        }
        $execution = FmsHttpExecution::verify(self::events($directory.'/fms-execution.jsonl'), $host, $selected, $job['nonce'], $limit);
        if (($result['execution'] ?? null) !== $execution) {
            throw new RuntimeException('FMS execution summary differs from its original parent-return witnesses.');
        }
        if (FmsHttpChecks::evaluate($result)['failures'] !== []) {
            return [];
        }

        return [['repo' => FmsHttpChecks::REPO, 'name' => FmsHttpChecks::NAME, 'ecosystem' => 'packagist',
            'version' => $selected['version'] ?? $result['versions']['version'], 'reference' => $selected['commit']]];
    }

    /** Every observer, subject adapter, route, seeder and HTTP client is part of the proof. */
    public static function sources(): array
    {
        $root = base_path('lanes/laravel-host/laravel-fms');
        $files = [];
        foreach (File::allFiles($root.'/host', true) as $file) {
            $files['host/'.str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        $files['live.php'] = hash_file('sha256', $root.'/live.php');
        ksort($files);

        return $files;
    }

    public static function verifySource(string $host, mixed $hashes): void
    {
        $expected = self::sources();
        if ($hashes !== $expected || count($expected) < 2) {
            throw new RuntimeException('FMS original consumer source inventory is incomplete or changed.');
        }
        $paths = new SafePaths($host);
        foreach ($expected as $relative => $hash) {
            if (! str_starts_with($relative, 'host/')) {
                continue;
            }
            $file = $host.'/'.substr($relative, 5);
            if ($paths->contained($file) === null || ! is_file($file) || hash_file('sha256', $file) !== $hash) {
                throw new RuntimeException('FMS host observer or consumer bytes differ from the committed source.');
            }
        }
    }

    public static function events(string $file): array
    {
        $bytes = (int) config('lab.laravel_host.fms_trace_bytes', 1048576);
        $records = (int) config('lab.laravel_host.fms_trace_records', 512);
        clearstatcache(true, $file);
        if ($bytes < 1 || $records < 1 || is_link($file) || ! is_file($file) || filesize($file) > $bytes) {
            throw new RuntimeException('FMS execution receipt is missing or exceeds its configured bounds.');
        }
        $stream = fopen($file, 'r');
        if ($stream === false) {
            throw new RuntimeException('Cannot read the FMS execution receipt.');
        }
        try {
            $events = [];
            while (($line = fgets($stream, $bytes + 1)) !== false) {
                if (count($events) >= $records || ! str_ends_with($line, "\n")) {
                    throw new RuntimeException('FMS execution receipt is partial or exceeds its record bound.');
                }
                try {
                    $event = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $error) {
                    throw new RuntimeException('FMS execution receipt contains invalid JSON.', previous: $error);
                }
                if (! is_array($event)) {
                    throw new RuntimeException('FMS execution receipt contains a non-object record.');
                }
                $events[] = $event;
            }

            return $events;
        } finally {
            fclose($stream);
        }
    }
}
