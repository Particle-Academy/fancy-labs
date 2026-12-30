<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

use App\Lab\Gc\SafePaths;
use Illuminate\Support\Facades\File;
use PDO;
use RuntimeException;

final class TeachersAidUsage
{
    public static function prepare(string $host, string $directory): array
    {
        if (preg_match('/^lane-([1-9][0-9]*)$/D', basename($directory), $match) !== 1
            || realpath($directory) !== realpath(rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/'.$match[0])) {
            throw new RuntimeException('Teachers-aid needs its own lane directory.');
        }
        $selected = TeachersAidCandidate::selected();
        TeachersAidCandidate::verifyHost($host, $selected);
        self::verifySource($host, self::sources());
        $job = ['schema' => 'flabs.teachers-job.v1', 'lane_id' => (int) $match[1], 'host' => $host, 'selected' => $selected,
            'nonce' => bin2hex(random_bytes(32)), 'source_hashes' => self::sources(), 'trace_records' => (int) config('lab.laravel_host.teachers_trace_records', 512)];
        self::write($directory.'/teachers-job.json', $job);

        return $job;
    }

    public static function observe(string $directory, array $result): array
    {
        $job = TeachersAidCandidate::read($directory.'/teachers-job.json');
        $result['job_sha256'] = hash_file('sha256', $directory.'/teachers-job.json');
        $result['execution'] = TeachersAidExecution::verify($result['live'], $job['host'], $job['selected'], $job['nonce'], $job['trace_records']);
        $database = new PDO('sqlite:'.$directory.'/host.sqlite');
        $database->exec('PRAGMA query_only = ON');
        $rows = $database->query('SELECT id, title, is_published FROM lab_teacher_courses ORDER BY id LIMIT 33')->fetchAll(PDO::FETCH_ASSOC);
        $cases = $database->query('SELECT scenario, count(*) AS total FROM lab_teacher_replies GROUP BY scenario LIMIT 33')->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($rows) > 32 || count($cases) > 32) {
            throw new RuntimeException('Teachers-aid SQL observations exceed the fixture bound.');
        }
        foreach ($rows as &$row) {
            $row['id'] = (int) $row['id'];
            $row['is_published'] = (bool) $row['is_published'];
        }
        unset($row);
        foreach (array_keys(TeachersAidChecks::BAD_ENDINGS) as $id) {
            $cases['bad-'.$id] ??= 0;
        }
        $result['sqlite'] = ['courses' => $rows, 'cases' => array_map('intval', $cases),
            'normal_state' => $database->query("SELECT state FROM lab_teacher_replies WHERE scenario = 'normal'")->fetchColumn()];

        return $result;
    }

    public static function seal(string $directory, array $exits): void
    {
        self::write($directory.'/teachers-exit.json', ['driver_exits' => $exits,
            'job_sha256' => hash_file('sha256', $directory.'/teachers-job.json'),
            'result_sha256' => hash_file('sha256', $directory.'/laravel-host-result.json')]);
    }

    public static function collect(array $summary): array
    {
        $directory = $summary['run_dir'] ?? null;
        $lane = $summary['lane_id'] ?? null;
        if (! is_string($directory) || ! is_int($lane) || $lane < 1 || realpath($directory) === false
            || realpath($directory) !== realpath(rtrim((string) config('lab.kit_site.root'), '/\\').'/runs/lane-'.$lane)) {
            throw new RuntimeException('Credit needs the original Teachers-aid lane receipts.');
        }
        $paths = new SafePaths($directory);
        foreach (['teachers-job.json', 'teachers-exit.json', 'laravel-host-result.json'] as $file) {
            if ($paths->contained($directory.'/'.$file) === null) {
                throw new RuntimeException('A Teachers-aid receipt is outside its own run.');
            }
        }
        $job = TeachersAidCandidate::read($directory.'/teachers-job.json');
        $result = TeachersAidCandidate::read($directory.'/laravel-host-result.json');
        $exit = TeachersAidCandidate::read($directory.'/teachers-exit.json');
        if (($job['schema'] ?? null) !== 'flabs.teachers-job.v1' || ($job['lane_id'] ?? null) !== $lane
            || ! is_string($job['host'] ?? null) || ($summary['project_dir'] ?? null) !== $job['host']
            || ($exit['driver_exits'] ?? null) !== ['live' => 0, 'inproc' => 0]
            || ($result['driver_exits'] ?? null) !== $exit['driver_exits']
            || ($exit['result_sha256'] ?? null) !== hash_file('sha256', $directory.'/laravel-host-result.json')
            || ($exit['job_sha256'] ?? null) !== hash_file('sha256', $directory.'/teachers-job.json')
            || ($result['job_sha256'] ?? null) !== $exit['job_sha256']
            || ($job['trace_records'] ?? null) !== (int) config('lab.laravel_host.teachers_trace_records', 512)) {
            throw new RuntimeException('Teachers-aid refuses changed, partial or foreign original receipts.');
        }
        TeachersAidCandidate::verifyHost($job['host'], $job['selected']);
        self::verifySource($job['host'], $job['source_hashes'] ?? null);
        $execution = TeachersAidExecution::verify($result['live'], $job['host'], $job['selected'], $job['nonce'], $job['trace_records']);
        if (($result['execution'] ?? null) !== $execution) {
            throw new RuntimeException('Teachers-aid execution summary differs from its original method returns.');
        }
        if (TeachersAidChecks::evaluate($result)['failures'] !== []) {
            return [];
        }

        return [['repo' => TeachersAidChecks::REPO, 'name' => TeachersAidChecks::NAME, 'ecosystem' => 'packagist',
            'version' => $job['selected']['version'], 'reference' => $job['selected']['commit']]];
    }

    public static function sources(): array
    {
        $root = LaravelHostPackages::laneDir(TeachersAidChecks::REPO);
        $files = [];
        foreach (File::allFiles($root.'/host', true) as $file) {
            $files['host/'.str_replace('\\', '/', $file->getRelativePathname())] = hash_file('sha256', $file->getPathname());
        }
        foreach (['live.php', 'drive.php', 'scenarios.json'] as $file) {
            $files[$file] = hash_file('sha256', $root.'/'.$file);
        }
        ksort($files);

        return $files;
    }

    public static function verifySource(string $host, mixed $hashes): void
    {
        $expected = self::sources();
        if ($hashes !== $expected || count($expected) < 8) {
            throw new RuntimeException('Teachers-aid consumer source inventory changed or is incomplete.');
        }
        $paths = new SafePaths($host);
        foreach ($expected as $relative => $hash) {
            if (! str_starts_with($relative, 'host/')) {
                continue;
            }
            $file = $host.'/'.substr($relative, 5);
            if ($paths->contained($file) === null || ! is_file($file) || hash_file('sha256', $file) !== $hash) {
                throw new RuntimeException('Teachers-aid consumer or observer bytes differ from committed source.');
            }
        }
    }

    private static function write(string $file, array $value): void
    {
        $stream = @fopen($file, 'x');
        if ($stream === false) {
            throw new RuntimeException('Teachers-aid refuses to overwrite original lane evidence.');
        }
        try {
            $text = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
            if (fwrite($stream, $text) !== strlen($text)) {
                throw new RuntimeException('Teachers-aid could not write a complete original receipt.');
            }
        } finally {
            fclose($stream);
        }
    }
}
