<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\PythonCorrectionRefusal;
use App\Lab\Certify\PythonCoverageCorrections;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MissingLocalCoveragePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_local_policy_cannot_silently_discard_a_known_historical_refusal(): void
    {
        $packet = json_decode(file_get_contents(base_path('docs/coverage/python-setup-2026-11-20.json')), true, flags: JSON_THROW_ON_ERROR);
        $target = $packet['items'][0];
        $this->assertNotNull(DB::table('lab_tests')->find($target['test_id']));
        DB::table('lab_tests')->where('id', $target['test_id'])->update(['revision' => $target['revision'], 'digest' => $target['digest']]);
        DB::table('lab_runs')->insert(['id' => $target['run_id'], 'test_id' => $target['test_id'], 'lab' => 'sites',
            'digest' => $target['digest'], 'lane_order' => '[]', 'state' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('lab_lanes')->insert(['id' => $target['lane_id'], 'run_id' => $target['run_id'], 'position' => 0,
            'runtime' => 'python', 'harness' => 'reference', 'provider' => 'reference', 'model' => null,
            'status' => 'clean', 'report' => '{}', 'used' => '[]', 'created_at' => now(), 'updated_at' => now()]);
        config(['local_deployment.data.python_coverage' => []]);
        $reader = new PythonCoverageCorrections;
        $this->assertSame([], $reader->records());
        $this->assertFalse($reader->health()['ok']);
        $this->assertSame($target['id'], $reader->health()['events'][0]['id']);
        $this->expectException(PythonCorrectionRefusal::class);
        $this->expectExceptionMessage('local deployment policy');
        $reader->assertBindings($target['package']['repo']);
    }
}
