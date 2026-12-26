<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\Certify\CanonicalJson;
use App\Lab\Certify\PythonCoverageCorrections;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\PythonCorrectionFixturePolicy;

final class CanonicalPythonBindingsTest extends TestCase
{
    private function fixture(): array
    {
        $package = ['name' => 'fancy-example', 'repo' => 'a-python-package', 'version' => '1.0.0', 'ecosystem' => 'pypi', 'reference' => null];
        $used = '[{"repo":"a-python-package","name":"fancy-example","ecosystem":"pypi","version":"1.0.0","reference":null},{"repo":"other","name":"other","ecosystem":"pypi","version":"2.0.0","reference":null}]';
        $report = '{"loaded_python":{"distributions":[{"commit":null,"version":"1.0.0","name":"fancy-example"}]},"extra":{}}';
        $transport = '{"extra":{},"loaded_python":{"distributions":[{"name":"fancy-example","commit":null,"version":"1.0.0"}]}}';
        $test = ['id' => 10, 'revision' => 2, 'digest' => str_repeat('d', 64)];
        $row = (object) ['lane_id' => 100, 'run_id' => 50, 'report' => $report, 'used' => $used];
        $approval = ['from' => 'reviewer:fixture', 'address' => 'reviewer@example.test', 'message_id' => 'msg_00000000-0000-4000-8000-000000000001'];
        $record = ['id' => 'python-setup-100', 'test_id' => 10, 'revision' => 2, 'digest' => $test['digest'], 'lane_id' => 100, 'run_id' => 50, 'package' => $package,
            'report_sha256' => PythonCoverageCorrections::fingerprint(json_decode($transport, true)), 'used_sha256' => str_repeat('c', 64),
            'evidence_sha256' => str_repeat('e', 64), 'original_python_sha256' => str_repeat('f', 64), 'reason' => 'The exact reviewed observation is preserved; canonical binding is separately approved.', 'approval' => $approval];
        $binding = ['id' => 'canonical-python-setup-100-v1', 'event_id' => $record['id'], 'schema' => CanonicalJson::SCHEMA,
            'event_sha256' => CanonicalJson::hashValue($record), 'report_sha256' => CanonicalJson::hashJson($report), 'used_sha256' => CanonicalJson::hashJson($used), 'approval' => $approval];

        return [$test, $row, json_decode($used, true), $record, $binding, $transport];
    }

    public function test_original_json_order_is_accepted_only_through_its_explicit_canonical_binding(): void
    {
        [$test, $row, $used, $record, $binding, $transport] = $this->fixture();
        $reader = PythonCorrectionFixturePolicy::make([$record], [$binding]);
        $originalReport = $row->report;
        $originalUsed = $row->used;
        self::assertSame([$used[1]], $reader->apply($test, $row, $used));
        self::assertSame($originalReport, $row->report);
        self::assertSame($originalUsed, $row->used);
        $row->report = $transport;
        self::assertSame([$used[1]], $reader->apply($test, $row, $used));
    }

    public function test_missing_binding_has_no_legacy_fingerprint_fallback(): void
    {
        [$test, $row, $used, $record] = $this->fixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('canonical binding');
        (PythonCorrectionFixturePolicy::make([$record], []))->apply($test, $row, $used);
    }

    public function test_explicit_fixture_policy_requires_both_lists(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('explicit');
        PythonCorrectionFixturePolicy::make([]);
    }

    public function test_malformed_duplicate_or_unapproved_binding_registry_is_refused(): void
    {
        foreach (['map', 'duplicate', 'schema', 'approval', 'event', 'event-type', 'unknown-field'] as $mode) {
            [, , , $record, $binding] = $this->fixture();
            $bindings = [$binding];
            match ($mode) {
                'map' => $bindings = ['not-a-list' => $binding],
                'duplicate' => $bindings[] = $binding,
                'schema' => $bindings[0]['schema'] = 'unknown',
                'approval' => $bindings[0]['approval']['from'] = 'someone-else',
                'event' => $bindings[0]['event_id'] = 'python-not-in-policy',
                'event-type' => $bindings[0]['event_id'] = ['python-setup-100'],
                'unknown-field' => $bindings[0]['unreviewed'] = true,
            };
            $error = null;
            try {
                PythonCorrectionFixturePolicy::make([$record], $bindings);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            self::assertInstanceOf(RuntimeException::class, $error, $mode);
        }
    }

    public function test_changed_event_value_type_or_used_argument_cannot_reuse_a_binding(): void
    {
        foreach (['event', 'report-type', 'used-row', 'used-argument'] as $mode) {
            [$test, $row, $used, $record, $binding] = $this->fixture();
            match ($mode) {
                'event' => $record['reason'] .= ' Changed.',
                'report-type' => $row->report = str_replace('"extra":{}', '"extra":[]', $row->report),
                'used-row' => $row->used = str_replace('"1.0.0"', '"1.0.1"', $row->used),
                'used-argument' => $used[0]['version'] = '1.0.1',
            };
            $error = null;
            try {
                (PythonCorrectionFixturePolicy::make([$record], [$binding]))->apply($test, $row, $used);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            self::assertInstanceOf(RuntimeException::class, $error, $mode);
        }
    }
}
