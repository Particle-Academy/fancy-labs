<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\HeadlessFlowPackages;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

final class HeadlessFlowCoverageTest extends TestCase
{
    use RefreshDatabase;

    public function test_dependency_claims_do_not_turn_headless_flow_into_a_ui_requirement(): void
    {
        foreach (['lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_tests', 'lab_benchmark_tests', 'lab_benchmarks'] as $table) {
            DB::table($table)->delete();
        }
        $test = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Headless control', brief: 'b', structural: 's', semantic: 'm'), 'test');
        DB::table('lab_tests')->where('id', $test['id'])->update(['status' => LabTests::STATUS_APPROVED]);
        $lane = DB::table('lab_test_lanes')->insertGetId(['test_id' => $test['id'], 'position' => 1, 'runtime' => 'node', 'builder' => 'reference']);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'flow', 'digest' => $test['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks']);
        $used = array_map(static fn (string $repo): array => ['repo' => $repo, 'name' => '@particle-academy/'.$repo, 'ecosystem' => 'npm', 'version' => '0.85.0', 'reference' => null], ['fancy-flow', 'fancy-echarts', 'fancy-cms-ui', 'react-fancy']);
        DB::table('lab_lanes')->insert(['run_id' => $run, 'test_lane_id' => $lane, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'status' => 'clean',
            'stack' => json_encode(['engine' => ['name' => '@particle-academy/fancy-flow', 'version' => '0.85.0', 'reference' => null]]), 'used' => json_encode($used)]);
        foreach (['fancy-echarts', 'fancy-cms-ui', 'react-fancy'] as $repo) {
            $this->assertSame([], (new LabCertification)->plan($repo)['tests'], 'A dependency claim is not a code-loading path through the headless entrypoints.');
        }
        $plan = (new LabCertification)->plan('fancy-flow');
        $this->assertSame([$test['id']], array_column(array_column($plan['tests'], 'test'), 'id'), 'The actual Flow engine must stay required.');
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        $this->assertStringContainsString('never run on', implode(' ', (new LabCertification)->evaluate('fancy-flow', '0.85.0', str_repeat('a', 40))['refusals']), 'A null reference still earns no candidate credit.');
        DB::table('lab_lanes')->where('run_id', $run)->update(['stack' => json_encode(['engine' => ['name' => '@particle-academy/fancy-flow', 'used_packages' => $used]])]);
        $measured = (new LabCertification)->plan('fancy-cms-ui');
        $this->assertCount(1, $measured['tests'], 'An actual measured observation must never be reclassified as a dependency claim.');
        $this->assertFalse($measured['tests'][0]['applicability']['can_load'], 'Unexpected actual loading demands a reviewed contract; it must not silently certify or disappear.');
        $this->assertStringContainsString('no configured lane can load', implode(' ', (new LabCertification)->evaluate('fancy-cms-ui', '0.15.0', str_repeat('a', 40))['refusals']));
    }

    public function test_a_headless_lane_has_only_its_executed_npm_contract(): void
    {
        $reader = new CoverageApplicability;
        $test = ['lab' => 'flow', 'kind' => null, 'slug' => 'intake-triage'];
        $lane = ['runtime' => 'node', 'builder' => 'reference', 'model' => null];
        foreach (['fancy-echarts', 'fancy-cms-ui', 'react-fancy'] as $repo) {
            $this->assertFalse($reader->assess($repo, $test, [$lane])['can_load']);
        }
        $this->assertTrue($reader->assess('fancy-flow', $test, [$lane])['can_load']);
    }

    public function test_the_correction_cannot_erase_another_lab_runtime_or_unidentified_engine(): void
    {
        $entry = ['repo' => 'fancy-cms-ui', 'name' => '@particle-academy/fancy-cms-ui', 'ecosystem' => 'npm'];
        $stack = ['engine' => ['name' => '@particle-academy/fancy-flow']];
        $this->assertFalse(HeadlessFlowPackages::dependencyClaim($entry, 'documents', 'node', $stack));
        $this->assertFalse(HeadlessFlowPackages::dependencyClaim($entry, 'flow', 'php', $stack));
        $this->assertFalse(HeadlessFlowPackages::dependencyClaim($entry, 'flow', 'node', []));
        $this->assertFalse(HeadlessFlowPackages::dependencyClaim($entry, 'flow', 'node', ['engine' => ['name' => '@particle-academy/other-engine']]));
        unset($entry['name']);
        $this->assertFalse(HeadlessFlowPackages::dependencyClaim($entry, 'flow', 'node', $stack), 'Missing identity is not a proven dependency claim.');
    }

    public function test_new_headless_observations_do_not_claim_installed_optional_peers(): void
    {
        $dir = storage_path('framework/testing/headless-'.bin2hex(random_bytes(5)));
        try {
            File::ensureDirectoryExists($dir.'/node_modules/@particle-academy/fancy-flow');
            $flow = ['version' => '0.85.0', 'peerDependencies' => ['@particle-academy/fancy-cms-ui' => '*']];
            File::put($dir.'/package-lock.json', json_encode(['packages' => ['node_modules/@particle-academy/fancy-flow' => $flow, 'node_modules/@particle-academy/fancy-cms-ui' => ['version' => '0.15.0']]]));
            File::put($dir.'/node_modules/@particle-academy/fancy-flow/package.json', json_encode(['name' => '@particle-academy/fancy-flow', 'version' => '0.85.0', 'gitHead' => str_repeat('a', 40)]));
            $used = UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => ['name' => '@particle-academy/fancy-flow', 'version' => '0.85.0', 'reference' => str_repeat('a', 40)]], $dir);
            $this->assertSame(['fancy-flow'], array_column($used, 'repo'));
            $this->assertSame(str_repeat('a', 40), $used[0]['reference']);
        } finally {
            File::deleteDirectory($dir);
        }
    }
}
