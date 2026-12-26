<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\LabCertification;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class FlowUnmeasuredCertificationTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public static function siblingUses(): array
    {
        return ['empty failed measurement' => [false], 'other package observed' => [true]];
    }

    #[DataProvider('siblingUses')]
    public function test_a_clean_node_sibling_cannot_hide_a_failed_attempt_of_the_same_engine(bool $otherPackage): void
    {
        foreach (['lab_known_red_events', 'lab_known_red', 'lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_benchmark_tests', 'lab_benchmarks', 'lab_test_lanes', 'lab_tests'] as $table) {
            DB::table($table)->delete();
        }
        $test = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Attempted engine fixture', brief: 'Run.', structural: 'Run.', semantic: 'Run.'), 'test');
        DB::table('lab_tests')->where('id', $test['id'])->update(['status' => 'approved']);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'flow', 'digest' => $test['digest'],
            'state' => 'done', 'mode' => 'lane', 'review_policy' => 'checks', 'lane_order' => '[]']);
        $root = ['repo' => 'fancy-flow', 'name' => '@particle-academy/fancy-flow', 'ecosystem' => 'npm', 'version' => '1.0.0', 'reference' => self::COMMIT];
        $ids = [];
        foreach (['clean', 'failed'] as $index => $status) {
            $definition = DB::table('lab_test_lanes')->insertGetId(['test_id' => $test['id'], 'position' => $index + 1,
                'runtime' => 'node', 'builder' => 'reference']);
            $used = $status === 'clean' ? [$root] : ($otherPackage ? [array_replace($root, [
                'repo' => 'fancy-query', 'name' => '@particle-academy/fancy-query',
            ])] : ['error' => 'Native graph/measurement process exited 3.']);
            $engine = $root + ['used_packages' => [], 'measurement' => ['schema' => 'v8-functions-v1', 'state' => 'version-only']];
            if ($status === 'failed') {
                $engine['provenance'] = 'flow-attempt-unmeasured';
                $engine['attempted_operation'] = 'run';
            }
            $ids[] = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'test_lane_id' => $definition, 'position' => $index + 1,
                'runtime' => 'node', 'builder' => 'reference', 'status' => $status,
                'structural_outcome' => $status === 'clean' ? 'pass' : 'unknown', 'semantic_outcome' => $status === 'clean' ? 'pass' : 'unknown',
                'stack' => json_encode(['engine' => $engine]), 'used' => json_encode($used)]);
        }
        DB::table('lab_runs')->where('id', $run)->update(['lane_order' => json_encode($ids)]);

        // evaluate() constructs a plan/payload only; it never signs or publishes.
        $result = (new LabCertification)->evaluate('fancy-flow', '1.0.0', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertNotEmpty($result['refusals']);
        $this->assertStringContainsString('unmeasured', implode(' ', $result['refusals']));
        $this->assertStringContainsString('run '.$run, implode(' ', $result['refusals']));
        $this->assertSame(0.0, (float) DB::table('spend_ledger')->sum('cost_usd'));
    }
}
