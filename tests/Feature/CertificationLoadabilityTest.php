<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\Certify\LabCertification;
use App\Lab\Graph\GraphRunner;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class CertificationLoadabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_test_lanes', 'lab_tests', 'lab_benchmark_tests', 'lab_benchmarks'] as $table) {
            DB::table($table)->delete();
        }
    }

    public function test_late_advisor_mlm_use_survives_an_early_provider_only_failure(): void
    {
        $advisor = $this->approved('advisor', 'showcase-advisor-v1');
        $host = $this->approved('laravel-host', 'fancy-mlm-v1');
        $this->observed($advisor, ['fancy-mlm-php' => 'particle-academy/fancy-mlm', 'fancy-x-files' => 'particle-academy/fancy-x-files']);
        $this->observed($host, ['fancy-mlm-php' => 'particle-academy/fancy-mlm']);

        $plan = (new LabCertification)->plan('fancy-mlm-php');
        $this->assertSame([$advisor['id'], $host['id']], array_column(array_column($plan['tests'], 'test'), 'id'), 'A failed pre-call probe does not erase later real referral-engine use in the same corpus.');
        $this->assertTrue($plan['tests'][0]['applicability']['can_load']);
        $this->assertSame([$advisor['id']], array_column(array_column((new LabCertification)->plan('fancy-x-files')['tests'], 'test'), 'id'), 'Real non-provider x-files code loads; its requirement must remain.');
    }

    public function test_a_required_graph_test_that_cannot_load_php_is_explained_and_cannot_certify(): void
    {
        $graph = $this->approved('graph', GraphRunner::REFERENCE);
        $this->observed($graph, ['prism' => 'particle-academy/prism']);
        $plan = (new LabCertification)->plan('prism');
        $this->assertCount(1, $plan['tests'], 'An unexplained impossible observation must not silently shrink the gate.');
        $this->assertArrayHasKey('applicability', $plan['tests'][0]);
        $applicability = $plan['tests'][0]['applicability'];
        $this->assertFalse($applicability['can_load']);
        $this->assertStringContainsString('scripted browser', $applicability['reason']);
        $result = (new LabCertification)->evaluate('prism', '0.156.2', str_repeat('a', 40));
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString('no configured lane can load prism', implode(' ', $result['refusals']));
        $this->assertSame(1, Artisan::call('lab:certify', ['package' => 'prism', 'version' => '0.156.2', 'commit' => str_repeat('a', 40), '--plan' => true, '--json' => true]));
        $json = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertFalse($json['requirements'][0]['applicability']['can_load']);
        $this->assertFalse($json['signed']);
        $this->assertFalse($json['published']);
    }

    public function test_every_measured_requirement_in_the_full_inventory_has_a_loading_lane_or_an_explicit_refusal(): void
    {
        $inventory = json_decode((string) file_get_contents(base_path('tests/Fixtures/certification-loadability.json')), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(112, $inventory['packages']);
        $reader = new CoverageApplicability;
        $unavailable = [];
        $relationships = 0;
        $controls = 0;
        foreach ($inventory['packages'] as $repo => $relations) {
            foreach ($relations['controls'] as $id) {
                $this->assertNotEmpty($inventory['tests'][$id]['lanes'], 'Every whole-benchmark control keeps its configured lanes.');
                $controls++;
            }
            foreach ($relations['measured'] as $id) {
                $test = $inventory['tests'][$id];
                $result = $reader->assess($repo, $test, $test['lanes']);
                $label = $repo.' / test-'.$id.': '.$result['reason'];
                if ($result['can_load']) {
                    $this->assertNotEmpty($result['lanes'], $label);
                } else {
                    $this->assertSame([], $result['lanes'], $label);
                    $this->assertStringNotContainsString('Missing', $result['reason'], 'A missing contract is a metadata defect, not an audited impossible path: '.$label);
                    $unavailable[] = [$repo, $id];
                }
                $relationships++;
            }
        }
        $this->assertSame(537, $relationships, 'Every measured requirement in the snapshot must be checked.');
        $this->assertSame(528, $controls, 'Every whole-benchmark control must remain required.');
        $this->assertSame(1065, $relationships + $controls);
        $this->assertSame($inventory['expected_inapplicable'], $unavailable, 'No new impossible requirement may appear without review, and none may become silently certifiable.');
    }

    public function test_a_benchmark_control_does_not_have_to_load_the_package_and_still_counts(): void
    {
        $graph = $this->approved('graph', GraphRunner::REFERENCE);
        $control = $this->approved('laravel-host', 'fancy-mlm-v1');
        $this->observed($graph, ['fancy-graph' => '@particle-academy/fancy-graph']);
        $this->observed($control, []);
        (new Benchmarks)->save('loadability-mixed', 'Mixed measured lane and control', [$graph['id'], $control['id']]);
        $plan = (new LabCertification)->plan('fancy-graph');
        $this->assertCount(2, $plan['tests']);
        $this->assertFalse($plan['tests'][1]['uses']);
        $this->assertNull($plan['tests'][1]['applicability']['can_load']);
        $this->assertStringContainsString('Benchmark control', $plan['tests'][1]['applicability']['reason']);
        $result = (new LabCertification)->evaluate('fancy-graph', '0.6.0', str_repeat('a', 40));
        $this->assertSame([], $result['refusals']);
        $this->assertCount(2, $result['certificate']['tests']);
    }

    public function test_a_scripted_runner_cannot_load_its_package_with_a_different_reference_or_builder(): void
    {
        $reader = new CoverageApplicability;
        $test = ['lab' => 'sites', 'kind' => 'graph', 'slug' => 'graph-v1'];
        foreach ([['builder' => 'reference', 'reference' => 'premium'], ['builder' => 'model', 'reference' => 'graph-v1']] as $wrong) {
            $assessment = $reader->assess('fancy-graph', $test, [['runtime' => 'php', 'model' => null, ...$wrong]]);
            $this->assertFalse($assessment['can_load'], 'A family name cannot replace the exact configured entry point.');
        }
    }

    public function test_a_php_page_cannot_replace_a_whole_kit_browser_when_measuring_react(): void
    {
        $reader = new CoverageApplicability;
        $lane = ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5', 'reference' => null];
        $this->assertFalse($reader->assess('react-fancy', ['lab' => 'sites', 'kind' => 'page', 'slug' => null], [$lane])['can_load']);
        $this->assertTrue($reader->assess('react-fancy', ['lab' => 'sites', 'kind' => 'site', 'slug' => null], [$lane])['can_load']);
    }

    private function approved(string $kind, string $reference): array
    {
        $tests = new LabTests;
        $test = $tests->draft(new TestSpec(lab: 'sites', title: 'Loadability '.$kind, brief: 'b', structural: 's', semantic: 'm', kind: $kind), 'test');
        (new TestLanes)->replace($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => $reference]]);
        $tests->requestApproval($test['id']);

        return $tests->approve($test['id']);
    }

    private function observed(array $test, array $packages): void
    {
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'sites', 'digest' => $test['digest'],
            'mode' => 'queue', 'lane_order' => '[]', 'state' => 'done', 'review_policy' => 'checks', 'created_at' => now(), 'updated_at' => now()]);
        $used = [];
        foreach ($packages as $repo => $name) {
            $used[] = ['repo' => $repo, 'name' => $name, 'ecosystem' => str_starts_with($name, '@') ? 'npm' : 'packagist', 'reference' => str_repeat('a', 40)];
        }
        DB::table('lab_lanes')->insert(['run_id' => $run, 'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('id'),
            'position' => 1, 'builder' => 'reference', 'runtime' => 'php', 'reference' => DB::table('lab_test_lanes')->where('test_id', $test['id'])->value('reference'),
            'status' => 'clean', 'structural_outcome' => 'pass', 'semantic_outcome' => 'pass', 'used' => json_encode($used, JSON_THROW_ON_ERROR),
            'created_at' => now(), 'updated_at' => now()]);
    }
}
