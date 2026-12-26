<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\FixtureCandidateHistory;
use App\Lab\Certify\LabCertification;
use App\Lab\Certify\UsedPackages;
use App\Lab\LabRunner;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\ProcessFlowRuntime;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/** Real V8 and isolated source imports; no paid model or remote package service. */
final class FlowExecutionEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private const COMMIT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $root;

    private string $originalBase;

    private array $entry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalBase = base_path();
        $this->root = storage_path('framework/testing/flow-execution-'.bin2hex(random_bytes(6)));
        File::ensureDirectoryExists($this->root.'/lab/lanes');
        File::copyDirectory($this->originalBase.'/lanes/node', $this->root.'/lab/lanes/node');
        $runtime = $this->root.'/candidates/retained/runtime';
        File::ensureDirectoryExists($runtime);
        File::put($runtime.'/package.json', '{"type":"module","private":true}');
        $packages = [];
        foreach (['fancy-flow', 'fancy-auto-common', 'fancy-cms-ui', 'react-fancy'] as $repo) {
            $name = '@particle-academy/'.$repo;
            $dir = $runtime.'/node_modules/'.$name;
            File::ensureDirectoryExists($dir);
            $manifest = ['name' => $name, 'version' => '1.0.0', 'type' => 'module', 'gitHead' => self::COMMIT,
                'repository' => 'https://github.com/Particle-Academy/'.$repo,
                'exports' => $repo === 'fancy-flow' ? ['./engine' => './index.mjs', './registry' => './index.mjs', './schema' => './index.mjs'] : './index.mjs'];
            if ($repo === 'fancy-flow') {
                $manifest['dependencies'] = array_fill_keys(['@particle-academy/fancy-auto-common', '@particle-academy/fancy-cms-ui', '@particle-academy/react-fancy'], '^1.0.0');
            }
            File::put($dir.'/package.json', json_encode($manifest));
            File::put($dir.'/index.mjs', 'export const label="imported";export function work(){return "executed";}');
            $packages['node_modules/'.$name] = ['version' => '1.0.0', 'integrity' => 'sha512-fixture', 'dependencies' => $manifest['dependencies'] ?? []];
        }
        File::put($runtime.'/node_modules/@particle-academy/fancy-flow/index.mjs', <<<'JS'
import {work} from '@particle-academy/fancy-auto-common';
import {label} from '@particle-academy/react-fancy';
export const PAUSE_PREFIX='paused:';
export function getNodeKind(){return {executor:()=>null};}
export function kindIds(){return [];}
export function listNodeKinds(){return [];}
export function pauseForHuman(){}
export function registerNodeKind(){}
export function registerLlmClient(){}
export function registerWorkflowResolver(){}
export function text(value){return String(value);}
export function truthy(value){return Boolean(value);}
export function tryResolvePath(){return {resolved:true,value:true};}
export function importWorkflow(schema){const g=schema.graph??schema;return {graph:{...g,nodes:g.nodes.map(n=>({...n,type:n.kind??n.type}))}};}
export async function runFlow(){return {ok:true,outputs:{proof:work(),importOnly:label}};}
JS);
        File::put($runtime.'/package-lock.json', json_encode(['packages' => $packages]));
        $this->entry = ['kind' => 'isolated-npm', 'ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow',
            'version' => '1.0.0', 'commit' => self::COMMIT, 'integrity' => 'sha512-fixture', 'path' => dirname($runtime)];
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
        File::put($this->root.'/state.json', json_encode(['fancy-flow' => $this->entry]));
        config(['lab.certify.candidates' => $this->root.'/state.json', 'lab.lanes.npm_candidates' => $this->root.'/candidates']);
        $this->app->setBasePath($this->root.'/lab');
    }

    protected function tearDown(): void
    {
        app()->forgetInstance(LaneRuntime::class);
        $this->app->setBasePath($this->originalBase);
        File::deleteDirectory($this->root);
        parent::tearDown();
    }

    public function test_version_probe_cannot_credit_the_installed_dependency_closure(): void
    {
        $before = File::get($this->root.'/state.json');
        $package = ProcessFlowRuntime::node()->package();
        $this->assertSame(self::COMMIT, $package['reference']);
        $this->assertSame(['fancy-flow'], array_column($package['used_packages'] ?? [], 'repo'), 'A version probe names only its root.');
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $package]), 'Without a completed operation, that root earns nothing.');
        $this->assertSame($before, File::get($this->root.'/state.json'));
        $this->assertSame($this->entry['artifact'], (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry));
    }

    public function test_missing_measurement_cannot_regain_candidate_credit_through_legacy_stack_fallback(): void
    {
        $engine = ProcessFlowRuntime::node()->package();
        $used = UsedPackages::ofLane(['error' => 'No measured graph packages'], ['engine' => $engine], 'reference');
        $this->assertSame([], $used, 'An explicit empty measurement is not legacy missing metadata.');
    }

    public function test_unmarked_historical_flow_metadata_is_preserved_for_its_separate_review(): void
    {
        $legacy = ['name' => '@particle-academy/fancy-flow', 'version' => '0.85.0', 'reference' => self::COMMIT, 'used_packages' => []];
        $used = UsedPackages::ofLane(['error' => 'Legacy derivation failed'], ['engine' => $legacy], 'reference');
        $this->assertSame(['fancy-flow'], array_column($used, 'repo'), 'Only records explicitly marked by the new measurement contract can change fallback behavior.');
        $this->assertSame(self::COMMIT, $used[0]['reference']);
    }

    public function test_real_graph_execution_credits_functions_not_imports_or_installed_dependencies(): void
    {
        $before = File::get($this->root.'/state.json');
        $profiles = glob(storage_path('app/lanes/v8-*'));
        $answer = ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
        $this->assertTrue($answer['ok']);
        $this->assertSame(['proof' => 'executed', 'importOnly' => 'imported'], $answer['outputs']);
        $engine = $answer['engine_evidence'] ?? [];
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($engine['used_packages'] ?? [], 'repo'));
        $this->assertSame(self::COMMIT, $engine['reference'] ?? null);
        $this->assertSame('v8-functions-v2', $engine['measurement']['schema'] ?? null);
        $this->assertGreaterThan(0, $engine['measurement']['files'] ?? 0);
        $used = UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $engine], $this->root.'/lab');
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($used, 'repo'));
        $this->assertSame($before, File::get($this->root.'/state.json'));
        $this->assertSame($this->entry['artifact'], (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry));
        $this->assertSame($profiles, glob(storage_path('app/lanes/v8-*')), 'Temporary V8 output is removed after compact ranges are retained.');
    }

    public function test_the_settled_lane_persists_the_executed_packages_instead_of_the_earlier_version_probe(): void
    {
        $store = new LabTests;
        $test = $store->draft(new TestSpec(lab: 'flow', title: 'Measured flow', brief: 'Run the trigger.', structural: 'It runs.', semantic: 'It runs.'), 'test');
        $store->requestApproval($test['id']);
        $store->approve($test['id']);
        $schema = self::schema();
        DB::table('lab_tests')->where('id', $test['id'])->update(['status' => LabTests::STATUS_APPROVED, 'reference_graph' => json_encode($schema)]);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'flow', 'digest' => $test['digest'], 'state' => 'running', 'lane_order' => '[]', 'mode' => 'lane', 'review_policy' => 'checks']);
        $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'status' => 'queued']);
        (new RunLaneJob($lane))->handle();
        $row = DB::table('lab_lanes')->find($lane);
        $this->assertSame('clean', $row->status, (string) $row->error.' '.(string) $row->report);
        $used = json_decode($row->used, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($used, 'repo'));
        $stack = json_decode($row->stack, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('v8-functions-v2', $stack['engine']['measurement']['schema'] ?? null);
        $this->assertSame(self::COMMIT, collect($used)->firstWhere('repo', 'fancy-flow')['reference'] ?? null);
        $this->assertSame(0.0, (float) DB::table('spend_ledger')->sum('cost_usd'));
    }

    public function test_a_reused_judge_cannot_carry_measurement_into_a_later_nonexecuted_report(): void
    {
        $row = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Measured report', brief: 'Run.', structural: 'Run.', semantic: 'Run.'), 'test');
        $test = LabTest::fromRow($row);
        $runner = new LabRunner;
        app()->instance(LaneRuntime::class, new LaneRuntime('node'));
        $first = $runner->runReference($test, self::schema(), now());
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($first->engineEvidence['used_packages'] ?? [], 'repo'));
        $second = $runner->runReference($test, ['nodes' => [], 'edges' => []], now());
        $this->assertNull($second->engineEvidence);
        $third = $runner->runReference($test, self::schema(), now());
        $this->assertCount(1, $third->engineEvidence['observations'] ?? [], 'A later real report must not inherit earlier native observations.');
        $this->assertSame(1, $third->engineEvidence['execution_count'], 'Deduplicating identical observations must not hide an inherited earlier execution.');
    }

    private static function schema(): array
    {
        return ['version' => 1, 'metadata' => ['name' => 'Evidence'], 'graph' => ['nodes' => [['id' => 'start', 'kind' => 'manual_trigger']], 'edges' => []]];
    }

    public function test_a_reexport_only_selected_root_cannot_borrow_its_dependencys_execution(): void
    {
        $root = $this->entry['path'].'/runtime/node_modules/@particle-academy/';
        $code = File::get($root.'fancy-flow/index.mjs');
        $code = str_replace("import {work} from '@particle-academy/fancy-auto-common';", 'function work(){return "executed";}', $code);
        File::put($root.'fancy-auto-common/index.mjs', $code);
        File::put($root.'fancy-flow/index.mjs', "export * from '@particle-academy/fancy-auto-common';");
        $this->sealFixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('did not execute the selected retained package and version');
        ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
    }

    public function test_a_selection_change_during_execution_refuses_the_result(): void
    {
        $path = $this->entry['path'].'/runtime/node_modules/@particle-academy/fancy-flow/index.mjs';
        $code = File::get($path);
        $code = "import {writeFileSync} from 'node:fs';\n".str_replace('export async function runFlow(){', 'export async function runFlow(){writeFileSync('.json_encode($this->root.'/state.json').',"{}");', $code);
        File::put($path, $code);
        $this->sealFixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('changed during measurement');
        ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
    }

    public function test_a_plain_runtime_also_uses_execution_evidence_without_selecting_installed_candidates(): void
    {
        File::copyDirectory($this->entry['path'].'/runtime/node_modules', $this->root.'/lab/node_modules');
        File::copy($this->entry['path'].'/runtime/package-lock.json', $this->root.'/lab/package-lock.json');
        File::put($this->root.'/state.json', '{}');
        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => ProcessFlowRuntime::node()->package()]));
        $answer = ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($answer['engine_evidence']['used_packages'] ?? [], 'repo'));
    }

    public function test_an_absent_native_profile_refuses_without_guessing_from_the_dependency_closure(): void
    {
        File::put($this->root.'/lab/lanes/node/flow-coverage.mjs', 'export async function measureFlowExecution(operation){return {value:await operation(),measurement_error:"instrument refused profile"};}');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Lab Flow measurement fault: instrument refused profile');
        ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
    }

    public function test_measured_code_with_the_wrong_selected_version_is_refused(): void
    {
        $file = $this->entry['path'].'/runtime/node_modules/@particle-academy/fancy-flow/package.json';
        $manifest = json_decode(File::get($file), true);
        $manifest['version'] = '2.0.0';
        File::put($file, json_encode($manifest));
        $this->sealFixture();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ran at 2.0.0, but the lockfile names 1.0.0');
        ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
    }

    private function sealFixture(): void
    {
        $this->entry['artifact'] = (new FixtureCandidateHistory($this->root.'/candidates'))->snapshot($this->entry);
        File::put($this->root.'/state.json', json_encode(['fancy-flow' => $this->entry]));
    }

    public function test_an_import_time_iife_is_not_graph_execution(): void
    {
        $root = $this->entry['path'].'/runtime/node_modules/@particle-academy/';
        File::put($root.'fancy-cms-ui/index.mjs', 'export const icon=(()=>"import-time-only")();');
        File::prepend($root.'fancy-flow/index.mjs', "import {icon} from '@particle-academy/fancy-cms-ui';\n");
        $this->sealFixture();
        $answer = ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
        $this->assertTrue($answer['ok']);
        $this->assertSame(['fancy-auto-common', 'fancy-flow'], array_column($answer['engine_evidence']['used_packages'], 'repo'));
    }

    public function test_a_nested_executed_copy_uses_its_own_manifest_and_lock_entry(): void
    {
        $runtime = $this->entry['path'].'/runtime';
        $path = 'node_modules/@particle-academy/fancy-flow/node_modules/@particle-academy/fancy-auto-common';
        File::ensureDirectoryExists($runtime.'/'.$path);
        File::put($runtime.'/'.$path.'/package.json', json_encode(['name' => '@particle-academy/fancy-auto-common', 'version' => '9.9.9',
            'type' => 'module', 'exports' => './index.mjs', 'gitHead' => str_repeat('b', 40)]));
        File::put($runtime.'/'.$path.'/index.mjs', 'export function work(){return "nested-copy";}');
        $lock = json_decode(File::get($runtime.'/package-lock.json'), true);
        $lock['packages'][$path] = ['version' => '9.9.9', 'integrity' => 'sha512-nested'];
        File::put($runtime.'/package-lock.json', json_encode($lock));
        $this->sealFixture();
        $answer = ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
        $this->assertTrue($answer['ok']);
        $this->assertSame('nested-copy', $answer['outputs']['proof']);
        $package = collect($answer['engine_evidence']['used_packages'])->firstWhere('repo', 'fancy-auto-common');
        $this->assertSame('9.9.9', $package['version']);
        $this->assertSame(str_repeat('b', 40), $package['reference']);
    }

    public function test_a_collector_failure_is_not_reported_as_an_authored_graph_defect(): void
    {
        File::put($this->root.'/lab/lanes/node/flow-coverage.mjs', 'export async function measureFlowExecution(operation){return {value:await operation(),measurement_error:"instrument refused profile"};}');
        app()->instance(LaneRuntime::class, new LaneRuntime('node'));
        $row = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Instrument failure', brief: 'Run.', structural: 'Run.', semantic: 'Run.'), 'test');
        $report = (new LabRunner)->runReference(LabTest::fromRow($row), self::schema(), now());
        $this->assertSame('unknown', $report->structural->outcome->value);
        $this->assertStringContainsString('Lab Flow measurement fault', $report->structural->reasoning);
        $this->assertSame('flow-attempt-unmeasured', $report->engineEvidence['provenance']);
        $this->assertSame(self::COMMIT, $report->engineEvidence['reference']);
        $this->assertSame([], $report->engineEvidence['used_packages']);
    }

    public function test_real_job_settlement_keeps_a_crashed_engine_attempt_beside_its_clean_sibling(): void
    {
        Queue::fake([RunLaneJob::class]);
        foreach (['lab_known_red_events', 'lab_known_red', 'lab_lane_activities', 'lab_lanes', 'lab_runs', 'lab_benchmark_tests', 'lab_benchmarks', 'lab_test_lanes', 'lab_tests'] as $table) {
            DB::table($table)->delete();
        }
        $flag = $this->root.'/crash-now';
        $path = $this->entry['path'].'/runtime/node_modules/@particle-academy/fancy-flow/index.mjs';
        $code = "import {existsSync} from 'node:fs';\n".File::get($path);
        $code = str_replace('export async function runFlow(){', 'export async function runFlow(){if(existsSync('.json_encode($flag).'))process.exit(3);', $code);
        File::put($path, $code);
        $this->sealFixture();
        $test = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Real crashed sibling', brief: 'Run.', structural: 'Run.', semantic: 'Run.'), 'test');
        DB::table('lab_tests')->where('id', $test['id'])->update(['status' => 'approved', 'reference_graph' => json_encode(self::schema())]);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $test['id'], 'lab' => 'flow', 'digest' => $test['digest'],
            'state' => 'running', 'mode' => 'queue', 'review_policy' => 'checks', 'lane_order' => '[]']);
        $ids = [];
        foreach ([1, 2] as $position) {
            $definition = DB::table('lab_test_lanes')->insertGetId(['test_id' => $test['id'], 'position' => $position,
                'runtime' => 'node', 'builder' => 'reference']);
            $ids[] = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'test_lane_id' => $definition, 'position' => $position,
                'runtime' => 'node', 'builder' => 'reference', 'status' => 'queued']);
        }
        DB::table('lab_runs')->where('id', $run)->update(['lane_order' => json_encode($ids)]);
        (new RunLaneJob($ids[0]))->handle();
        $this->assertSame('clean', DB::table('lab_lanes')->where('id', $ids[0])->value('status'));
        File::put($flag, 'crash');
        (new RunLaneJob($ids[1]))->handle();
        $failed = DB::table('lab_lanes')->find($ids[1]);
        $this->assertNotSame('clean', $failed->status);
        $stack = json_decode($failed->stack, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('flow-attempt-unmeasured', $stack['engine']['provenance']);
        $this->assertSame(self::COMMIT, $stack['engine']['reference']);
        $this->assertSame([], $stack['engine']['used_packages']);
        // The instrument's committed coverage map stays at the checkout root;
        // only native package execution used the tiny private fixture base.
        $this->app->setBasePath($this->originalBase);
        $result = (new LabCertification)->evaluate('fancy-flow', '1.0.0', self::COMMIT);
        $this->assertNull($result['certificate']);
        $this->assertStringContainsString('unmeasured', implode(' ', $result['refusals']));
        $this->assertSame(0.0, (float) DB::table('spend_ledger')->sum('cost_usd'));
    }

    public function test_a_collector_digest_that_does_not_match_the_executed_source_refuses_credit(): void
    {
        File::copy($this->root.'/lab/lanes/node/flow-coverage.mjs', $this->root.'/lab/lanes/node/flow-coverage-real.mjs');
        File::put($this->root.'/lab/lanes/node/flow-coverage.mjs', <<<'JS'
import {measureFlowExecution as real} from './flow-coverage-real.mjs';
export async function measureFlowExecution(operation, base) {
  const result = await real(operation, base);
  result.measurement.sources[0].sha256 = '0'.repeat(64);
  return result;
}
JS);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('measured Node Flow source escaped its retained environment or changed');
        ProcessFlowRuntime::node()->run(['nodes' => [], 'edges' => []], []);
    }

    public function test_existing_identity_lookup_callers_do_not_reinterpret_an_extra_boolean_as_locations(): void
    {
        foreach ([true, false] as $existingArgument) {
            try {
                $used = UsedPackages::fromLabNpm($this->entry['path'].'/runtime', [$this->entry['name']], ['fancy-flow' => $this->entry], $existingArgument);
            } catch (\TypeError $error) {
                $this->fail('An existing lookup argument was reinterpreted: '.$error->getMessage());
            }
            $this->assertSame(['fancy-flow'], array_column($used, 'repo'));
            $this->assertSame(self::COMMIT, $used[0]['reference']);
        }
    }
}
