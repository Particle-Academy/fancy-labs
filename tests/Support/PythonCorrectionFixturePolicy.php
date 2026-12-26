<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Certify\CanonicalJson;
use App\Lab\Certify\PythonCoverageCorrections;

/** Explicit synthetic policy for owned test rows; never loaded by production. */
final class PythonCorrectionFixturePolicy
{
    public static function make(?array $records = null, ?array $bindings = null): PythonCoverageCorrections
    {
        return new PythonCoverageCorrections($records, $bindings, ['reviewer:fixture' => 'reviewer@example.test']);
    }

    public static function historical(): PythonCoverageCorrections
    {
        $data = json_decode(file_get_contents(dirname(__DIR__).'/Fixtures/python-coverage/policy.json'), true, flags: JSON_THROW_ON_ERROR);

        return new PythonCoverageCorrections($data['records'], $data['bindings'], $data['reviewers']);
    }

    public static function bindings(array $records, object $row): array
    {
        return array_map(static fn (array $record): array => [
            'id' => 'canonical-'.$record['id'].'-v1',
            'event_id' => $record['id'],
            'schema' => CanonicalJson::SCHEMA,
            'event_sha256' => CanonicalJson::hashValue($record),
            'report_sha256' => CanonicalJson::hashJson($row->report),
            'used_sha256' => CanonicalJson::hashJson($row->used),
            'approval' => $record['approval'],
        ], $records);
    }

    public static function reader(array $records, object $row): PythonCoverageCorrections
    {
        return self::make($records, self::bindings($records, $row));
    }
}
