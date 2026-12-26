<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\LabCertification;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CertificationInheritedPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_inherited_coverage_preserves_explicit_model_lane_exclusions(): void
    {
        DB::table('lab_lane_activities')->delete();
        DB::table('lab_lanes')->delete();
        DB::table('lab_runs')->delete();
        DB::table('lab_test_lanes')->delete();
        DB::table('lab_tests')->delete();
        DB::table('lab_benchmark_tests')->delete();
        DB::table('lab_benchmarks')->delete();
        $tests = new LabTests;
        $old = $this->approved('Former reference', 'reference');
        $new = $this->approved('Replacement models only', 'model');
        $commit = str_repeat('a', 40);
        $run = DB::table('lab_runs')->insertGetId([
            'test_id' => $old['id'], 'lab' => 'sites', 'digest' => $old['digest'],
            'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('lab_lanes')->insert([
            'run_id' => $run, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $old['id'])->value('id'),
            'position' => 1, 'builder' => 'reference', 'runtime' => 'php', 'reference' => 'premium',
            'status' => 'clean', 'structural_outcome' => 'pass', 'semantic_outcome' => 'pass',
            'used' => json_encode(array_map(static fn (string $repo): array => [
                'repo' => $repo, 'ecosystem' => $repo === 'react-fancy' ? 'npm' : 'packagist',
                'name' => $repo, 'reference' => $commit,
            ], ['fancy-cms', 'react-fancy'])),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $tests->supersedeBy($old['id'], $new['id'], 'Model-only replacement', 'test');
        $this->assertSame([], (new LabCertification)->plan('fancy-cms')['tests'], 'The existing q_67be4e16 model-only exclusion still applies.');
        $plan = (new LabCertification)->plan('react-fancy');
        $this->assertSame([$new['id']], array_column(array_column($plan['tests'], 'test'), 'id'), 'Default policy still inherits the same measured coverage.');
    }

    private function approved(string $title, string $builder): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: $title, brief: 'b', structural: 's', semantic: 'm', kind: 'page'), 'test');
        $lane = ['runtime' => 'php', 'builder' => $builder];
        $lane[$builder === 'model' ? 'model' : 'reference'] = $builder === 'model' ? 'claude-sonnet-5-5' : 'premium';
        (new TestLanes)->replace($test['id'], [$lane]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }
}
