<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\LabCertification;
use App\Lab\Certify\PythonCoverageCorrections;
use App\Lab\Gc\SafePaths;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\Support\PythonCorrectionFixturePolicy;
use Tests\TestCase;

final class PythonCoverageCorrectionsTest extends TestCase
{
    use RefreshDatabase;

    private function observation(): array
    {
        $package = ['repo' => 'a-python-package', 'name' => 'fancy-example', 'ecosystem' => 'pypi', 'version' => '1.0.0', 'reference' => null];
        $used = [$package, ['repo' => 'other', 'name' => 'fancy-other', 'ecosystem' => 'pypi', 'version' => '2.0.0', 'reference' => str_repeat('b', 40)]];
        $test = ['id' => 10, 'revision' => 2, 'digest' => str_repeat('d', 64)];
        $row = (object) ['lane_id' => 100, 'run_id' => 50, 'report' => json_encode(['loaded_python' => ['distributions' => [['name' => 'fancy-example', 'version' => '1.0.0', 'commit' => null]]]]), 'used' => json_encode($used)];
        $record = ['id' => 'python-setup-100', 'test_id' => 10, 'revision' => 2, 'digest' => $test['digest'], 'lane_id' => 100, 'run_id' => 50, 'package' => $package,
            'report_sha256' => PythonCoverageCorrections::fingerprint(json_decode($row->report, true)), 'used_sha256' => PythonCoverageCorrections::fingerprint($used),
            'evidence_sha256' => str_repeat('e', 64), 'original_python_sha256' => str_repeat('f', 64), 'reason' => 'Exception registration only; source review and exact original evidence are approved.',
            'approval' => ['from' => 'reviewer:fixture', 'address' => 'reviewer@example.test', 'message_id' => 'msg_00000000-0000-4000-8000-000000000001']];

        return [$test, $row, $used, $record];
    }

    private function reader(array $records, ?object $row = null): PythonCoverageCorrections
    {
        return PythonCorrectionFixturePolicy::reader($records, $row ?? $this->observation()[1]);
    }

    public function test_only_the_exact_approved_legacy_observation_is_filtered_without_editing_rows(): void
    {
        [$test, $row, $used, $record] = $this->observation();
        $bytes = $row->used;
        $corrected = ($this->reader([$record], $row))->apply($test, $row, $used);
        $this->assertSame([$used[1]], $corrected);
        $this->assertSame($bytes, $row->used);
        $this->assertSame($used, ($this->reader([], $row))->apply($test, $row, $used));
        $other = clone $row;
        $other->lane_id++;
        $this->assertSame($used, ($this->reader([$record], $row))->apply($test, $other, $used));
    }

    public function test_changed_binding_refuses_instead_of_removing_coverage(): void
    {
        foreach (['digest', 'revision', 'run', 'report', 'used'] as $mode) {
            [$test, $row, $used, $record] = $this->observation();
            match ($mode) {
                'digest' => $test['digest'] = str_repeat('f', 64),
                'revision' => $test['revision']++,
                'run' => $row->run_id++,
                'report' => $row->report = '{}',
                'used' => $used[0]['reference'] = str_repeat('a', 40),
            };
            $error = null;
            try {
                ($this->reader([$record], $row))->apply($test, $row, $used);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $error, $mode);
        }
    }

    public function test_a_legacy_correction_cannot_erase_a_modern_execution_even_with_matching_hash(): void
    {
        [$test, $row, $used, $record] = $this->observation();
        $row->report = json_encode(['loaded_python' => ['schema' => 'flabs.python-behaviour.v1']]);
        $record['report_sha256'] = PythonCoverageCorrections::fingerprint(json_decode($row->report, true));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('modern');
        ($this->reader([$record], $row))->apply($test, $row, $used);
    }

    public function test_duplicate_or_unapproved_events_are_refused(): void
    {
        foreach (['duplicate', 'unapproved', 'not-python'] as $mode) {
            [, , , $record] = $this->observation();
            $records = [$record];
            if ($mode === 'duplicate') {
                $records[] = $record;
            } elseif ($mode === 'unapproved') {
                $records[0]['approval']['from'] = 'someone-else';
            } else {
                $records[0]['package']['ecosystem'] = 'npm';
            }
            $error = null;
            try {
                $this->reader($records);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $error, $mode);
        }
    }

    public function test_a_missing_historical_target_refuses_its_consuming_gate(): void
    {
        [, $row, , $record] = $this->observation();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing');
        ($this->reader([$record], $row))->assertBindings($record['package']['repo']);
    }

    public function test_the_removed_tuple_must_exist_in_the_original_import_report(): void
    {
        [$test, $row, $used, $record] = $this->observation();
        $row->report = json_encode(['loaded_python' => ['distributions' => [['name' => 'some-other-package', 'version' => '1.0.0', 'commit' => null]]]]);
        $record['report_sha256'] = PythonCoverageCorrections::fingerprint(json_decode($row->report, true));
        $this->expectException(RuntimeException::class);
        ($this->reader([$record], $row))->apply($test, $row, $used);
    }

    public function test_correction_preserves_later_real_use_empty_red_history_and_revision_inheritance(): void
    {
        $tests = new LabTests;
        $old = $this->approved('Historical setup');
        [$template, $row, $used, $record] = $this->observation();
        $package = $used[0]['repo'];
        $root = storage_path('framework/testing/python-correction-'.bin2hex(random_bytes(4)));
        config(['lab.kit_site.root' => $root]);
        $report = ['loaded_python' => ['distributions' => [['name' => 'fancy-example', 'version' => '1.0.0', 'commit' => null]]]];
        $lane = $this->persist($old, $used, $report);
        $file = $root.'/runs/lane-'.$lane.'/http-guard-fastapi-loaded.json';
        File::ensureDirectoryExists(dirname($file));
        File::put($file, json_encode($report['loaded_python']));
        $record = [...$record, 'test_id' => $old['id'], 'revision' => $old['revision'], 'digest' => $old['digest'], 'lane_id' => $lane,
            'run_id' => DB::table('lab_lanes')->where('id', $lane)->value('run_id'), 'original_python_sha256' => hash_file('sha256', $file)];
        try {
            $this->assertSame([$old['id']], array_column(array_column((new LabCertification)->plan($package)['tests'], 'test'), 'id'));
            $reader = $this->reader([$record], $row);
            $this->app->instance(PythonCoverageCorrections::class, $reader);
            $this->assertSame([], (new LabCertification)->plan($package)['tests']);
            $this->assertNotEmpty((new LabCertification)->evaluate($package, '1.0.0', str_repeat('a', 40))['refusals'], 'Zero coverage still blocks release.');
            $this->get('/records/certificates')->assertOk()->assertInertia(fn ($page) => $page->component('Records/Certificates')->where('python_corrections.0.id', $record['id']));
            $this->assertSame(1, Artisan::call('lab:certify', ['package' => $package, 'version' => '1.0.0', 'commit' => str_repeat('a', 40), '--plan' => true, '--json' => true]));
            $plan = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($record['id'], $plan['python_corrections'][0]['id']);
            $this->assertFalse($plan['signed']);
            $this->assertFalse($plan['published']);
            $before = DB::table('lab_lanes')->where('id', $lane)->value('used');
            $real = $used;
            $real[0]['reference'] = str_repeat('a', 40);
            $this->persist($old, $real, ['loaded_python' => ['schema' => 'flabs.python-behaviour.v1']]);
            $this->persist($old, [], [], 'failed');
            $this->assertSame([$old['id']], array_column(array_column((new LabCertification)->plan($package)['tests'], 'test'), 'id'), 'Later empty red cannot erase real use.');
            $new = $this->approved('Amended scenario');
            $tests->supersedeBy($old['id'], $new['id'], 'Replace brief', 'test');
            $this->assertSame([$new['id']], array_column(array_column((new LabCertification)->plan($package)['tests'], 'test'), 'id'), 'The new revision inherits the remaining real coverage.');
            $this->assertSame($before, DB::table('lab_lanes')->where('id', $lane)->value('used'), 'Original evidence is never rewritten.');
        } finally {
            (new SafePaths(dirname($root)))->delete($root);
        }
    }

    private function approved(string $title): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'test');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    public function test_committed_events_match_the_individually_reviewed_original_bundle(): void
    {
        $file = base_path('docs/coverage/python-setup-2026-11-20.json');
        $original = json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $records = (PythonCorrectionFixturePolicy::historical())->records();
        $this->assertSame(['python-setup-1378', 'python-setup-1405', 'python-setup-1551'], array_column($records, 'id'));
        foreach ($records as $record) {
            $approved = collect($original['items'])->firstWhere('id', $record['id']);
            foreach (['test_id', 'revision', 'digest', 'run_id', 'lane_id', 'package'] as $field) {
                $this->assertSame($approved[$field], $record[$field]);
            }
            $this->assertSame($approved['raw_report_sha256'], $record['report_sha256']);
            $this->assertSame($approved['raw_used_sha256'], $record['used_sha256']);
            $this->assertSame($approved['originalPythonFileSha256'], $record['original_python_sha256']);
            $this->assertSame(hash_file('sha256', $file), $record['evidence_sha256']);
            $this->assertSame('msg_cf3d00d1-3887-4171-82f7-ef5b823d029c', $record['approval']['message_id']);
        }
    }

    public function test_existing_event_prefix_cannot_be_deleted_rewritten_or_reordered(): void
    {
        [, , , $record] = $this->observation();
        $later = [...$record, 'id' => 'python-setup-101'];
        PythonCoverageCorrections::assertAppendOnly([$record], [$record, $later]);
        foreach ([[], [$later], [$later, $record]] as $changed) {
            $error = null;
            try {
                PythonCoverageCorrections::assertAppendOnly([$record], $changed);
            } catch (RuntimeException $e) {
                $error = $e;
            }
            $this->assertInstanceOf(RuntimeException::class, $error);
        }
    }

    private function persist(array $test, array $used, array $report, string $status = 'clean'): int
    {
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks', 'created_at' => now(), 'updated_at' => now()]);

        return DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'), 'position' => 1,
            'builder' => 'reference', 'runtime' => 'php', 'reference' => 'premium', 'status' => $status, 'structural_outcome' => $status === 'clean' ? 'pass' : 'fail',
            'semantic_outcome' => 'pass', 'used' => json_encode($used), 'report' => json_encode($report), 'created_at' => now(), 'updated_at' => now()]);
    }
}
