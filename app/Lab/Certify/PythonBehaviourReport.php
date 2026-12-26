<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use App\Lab\Gc\SafePaths;
use JsonException;
use RuntimeException;

/** Read-only validation of execution evidence; imports alone never become use. */
final class PythonBehaviourReport
{
    public const SCHEMA = 'flabs.python-behaviour.v1';

    public static function executed(array $report): array
    {
        $measurement = $report['measurement'] ?? [];
        $rows = $report['behaviour']['distributions'] ?? null;
        if (($report['schema'] ?? null) !== self::SCHEMA || ! in_array($measurement['scope'] ?? null, ['judged-requests', 'judged-steps'], true)
            || ($measurement['complete'] ?? null) !== true || ! is_int($measurement['requests'] ?? null) || $measurement['requests'] < 1
            || ($measurement['active'] ?? null) !== 0 || ($measurement['errors'] ?? null) !== [] || ! is_array($rows) || ! array_is_list($rows)) {
            throw new RuntimeException('Python execution measurement is missing or incomplete; import fallback refused.');
        }
        if ($rows === []) {
            return [];
        }
        $environment = $report['environment'] ?? null;
        if (! is_string($environment) || ! is_dir($environment) || SafePaths::isLink($environment)) {
            throw new RuntimeException('Python execution environment is missing or linked.');
        }
        $safe = new SafePaths($environment);
        $seen = [];
        foreach ($rows as $row) {
            if (! is_array($row) || ! is_string($row['name'] ?? null) || $row['name'] === '' || isset($seen[strtolower($row['name'])])
                || ! is_int($row['calls'] ?? null) || $row['calls'] < 1 || ! is_array($row['files'] ?? null) || $row['files'] === []
                || ! array_is_list($row['files']) || count(array_unique($row['files'])) !== count($row['files']) || ! is_array($row['source_hashes'] ?? null)) {
                throw new RuntimeException('Python execution has invalid distribution or function evidence.');
            }
            $seen[strtolower($row['name'])] = true;
            $import = collect($report['distributions'] ?? [])->firstWhere('name', $row['name']);
            foreach (['name', 'version', 'url', 'commit', 'metadata_dir'] as $field) {
                if (! is_array($import) || ! array_key_exists($field, $row) || ($import[$field] ?? null) !== $row[$field]) {
                    throw new RuntimeException('Python execution identity differs from its import evidence.');
                }
            }
            $metadata = $row['metadata_dir'];
            if (! is_string($metadata) || $safe->contained($metadata) === null || ! is_dir($metadata)) {
                throw new RuntimeException('Python distribution metadata is outside its environment.');
            }
            foreach (['METADATA', 'RECORD'] as $file) {
                if ($safe->contained($metadata.'/'.$file) === null || ! is_file($metadata.'/'.$file)) {
                    throw new RuntimeException('Python distribution has missing metadata or RECORD ownership.');
                }
            }
            $text = file_get_contents($metadata.'/METADATA');
            preg_match('/^Name:[ \t]*(.+)$/mi', $text, $name);
            preg_match('/^Version:[ \t]*(.+)$/mi', $text, $version);
            if (trim($name[1] ?? '') !== $row['name'] || trim($version[1] ?? '') !== $row['version']) {
                throw new RuntimeException('Python distribution identity differs from installed METADATA.');
            }
            $origin = [];
            if (is_file($metadata.'/direct_url.json')) {
                if ($safe->contained($metadata.'/direct_url.json') === null) {
                    throw new RuntimeException('Python origin metadata is outside its environment.');
                }
                try {
                    $origin = json_decode(file_get_contents($metadata.'/direct_url.json'), true, flags: JSON_THROW_ON_ERROR);
                } catch (JsonException $e) {
                    throw new RuntimeException('Python origin metadata is malformed.', previous: $e);
                }
            }
            $commit = $origin['vcs_info']['commit_id'] ?? null;
            if (! is_array($origin) || ($origin['url'] ?? null) !== $row['url'] || $commit !== $row['commit']
                || (isset($origin['vcs_info']) && (! is_string($commit) || preg_match('/^[0-9a-f]{40}$/', $commit) !== 1))) {
                throw new RuntimeException('Python execution commit differs from installed PEP610 origin.');
            }
            $records = [];
            foreach (preg_split('/\r\n|\n|\r/', file_get_contents($metadata.'/RECORD')) as $line) {
                if ($line === '') {
                    continue;
                }
                $fields = str_getcsv($line, escape: '');
                if (count($fields) !== 3) {
                    throw new RuntimeException('Python RECORD ownership is malformed.');
                }
                $source = realpath(dirname($metadata).'/'.$fields[0]);
                if ($source !== false) {
                    if (isset($records[$source])) {
                        throw new RuntimeException('Python RECORD has ambiguous source ownership.');
                    }
                    $records[$source] = $fields[1];
                }
            }
            foreach ($row['files'] as $file) {
                if (! is_string($file) || $safe->contained($file) === null || ! is_file($file)
                    || ! in_array($file, $import['files'] ?? [], true) || ! str_ends_with($file, '.py')) {
                    throw new RuntimeException('Python execution source is missing or outside its imported environment.');
                }
                $hash = hash_file('sha256', $file);
                $record = 'sha256='.rtrim(strtr(base64_encode(hex2bin($hash)), '+/', '-_'), '=');
                if (($row['source_hashes'][$file] ?? null) !== $hash || ($import['source_hashes'][$file] ?? null) !== $hash
                    || ($records[realpath($file)] ?? null) !== $record) {
                    throw new RuntimeException('Python execution source differs from its file hash or distribution RECORD.');
                }
            }
        }

        return $rows;
    }
}
