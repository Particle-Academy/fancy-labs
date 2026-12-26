<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Certify\CoverageApplicability;
use App\Lab\FlowUx\FlowUxControl;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\LabRunner;
use App\Lab\Lanes\FlowRuntime;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class FlowUxLaneTest extends TestCase
{
    use RefreshDatabase;

    private const REFERENCE = 'flow-ux-v1';

    private function configuration(): array
    {
        return ['runtime' => 'node', 'builder' => 'reference', 'reference' => self::REFERENCE, 'model' => null];
    }

    private function spec(): array
    {
        $spec = require database_path('data/flow_ux_control.php');

        return $spec + ['id' => 7, 'slug' => null, 'reference_graph' => null, 'status' => 'approved',
            'digest' => LabTests::specOf($spec)->digest()];
    }

    private function storeFrozenDefinition(): void
    {
        $spec = LabTests::specOf($this->spec());
        $data = array_map(static fn ($value) => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value, $spec->canonical());
        DB::table('lab_tests')->where('id', 7)->update($data + ['digest' => $spec->digest(), 'status' => 'approved', 'input' => null]);
    }

    public function test_only_the_named_node_batch_reference_is_zero_paid_and_can_load_auto_common(): void
    {
        $this->storeFrozenDefinition();
        $this->assertContains(self::REFERENCE, LaneCatalog::ZERO_PAID_REFERENCES);
        $this->assertSame([], LaneCatalog::errors($this->configuration(), $this->spec()));
        foreach ([['runtime' => 'php'], ['runtime' => 'python'], ['runtime' => 'rust'], ['builder' => 'model', 'model' => 'claude-haiku-5-5']] as $change) {
            $this->assertNotSame([], LaneCatalog::errors(array_replace($this->configuration(), $change), $this->spec()));
        }
        $this->assertSame([], LaneCatalog::errors($this->configuration(), array_replace($this->spec(), ['id' => 8])), 'A local id is not definition identity.');
        $this->assertNotSame([], LaneCatalog::errors($this->configuration(), array_replace($this->spec(), ['brief' => 'Other words'])));
        $this->assertNotSame([], LaneCatalog::errors($this->configuration(), array_replace($this->spec(), ['must_use_kinds' => ['manual_trigger']])));
        $this->assertNotSame([], LaneCatalog::errors(array_replace($this->configuration(), ['reference' => 'graph']), $this->spec()), 'The generic reference still needs its own graph.');
        $reader = new CoverageApplicability;
        $this->assertTrue($reader->assess('fancy-auto-common', $this->spec(), [$this->configuration()])['can_load']);
        $this->assertFalse($reader->assess('fancy-auto-common', $this->spec(), [array_replace($this->configuration(), ['reference' => 'graph'])])['can_load']);
    }

    public function test_the_batch_reference_keeps_every_existing_required_kind(): void
    {
        $graph = FlowUxReference::graph();
        $this->assertSame([], array_diff($this->spec()['must_use_kinds'], array_column($graph['graph']['nodes'], 'kind')));
        $assertion = collect($graph['graph']['nodes'])->firstWhere('id', 'check');
        $this->assertSame('{{ in.results }}', $assertion['config']['expression']);
        $this->assertSame(['pass', 'pass'], array_column(array_values(array_filter($graph['graph']['edges'], fn ($edge) => $edge['target'] === 'snap')), 'sourceHandle'));
    }

    public function test_the_zero_paid_approval_gate_does_not_trust_a_reference_name_on_another_test(): void
    {
        $store = new LabTests;
        $row = $store->draft(new TestSpec(lab: 'sites', title: 'Wrong test', brief: 'b', structural: 's', semantic: 'm', kind: 'cowork'), 'unit');
        DB::table('lab_test_lanes')->where('test_id', $row['id'])->delete();
        DB::table('lab_test_lanes')->insert($this->configuration() + ['test_id' => $row['id'], 'position' => 1]);
        $this->assertFalse($store->isZeroPaid($row['id']));
    }

    public function test_checks_only_admission_is_specific_to_the_new_reference(): void
    {
        Queue::fake();
        $spec = LabTests::specOf($this->spec());
        $data = array_map(static fn ($value) => is_array($value) ? json_encode($value, JSON_THROW_ON_ERROR) : $value, $spec->canonical());
        DB::table('lab_tests')->where('id', 7)->update($data + ['digest' => $spec->digest(), 'status' => 'approved', 'input' => null]);
        // This test exercises admission, not the native runtime availability probe.
        Cache::put('flabs:lanes:executors:flow:node', '', 60);
        Cache::put('flabs:lanes:executors:kinds:node', $spec->mustUseKinds, 60);
        $run = (new LabRuns)->queueConfigurations(7, [$this->configuration()], reviewPolicy: 'checks');
        $this->assertSame('checks', $run['review_policy']);
        Queue::assertPushed(RunLaneJob::class);
        $count = DB::table('lab_runs')->count();
        try {
            (new LabRuns)->queueConfigurations(7, [$this->configuration()], reviewPolicy: 'model');
            $this->fail('A reviewer must not be requested for this reference.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('checks-only', $error->getMessage());
        }
        $this->assertSame($count, DB::table('lab_runs')->count());
    }

    public function test_the_real_job_persists_the_measured_candidate_without_a_shared_install(): void
    {
        Queue::fake();
        Http::preventStrayRequests();
        config(['flabs.report_lab_errors' => false]);
        $store = new LabTests;
        $row = $store->draft(LabTests::specOf($this->spec()), 'unit');
        $row = $store->find($row['id']);
        DB::table('lab_tests')->where('id', $row['id'])->update(['status' => 'approved']);
        $run = DB::table('lab_runs')->insertGetId(['test_id' => $row['id'], 'lab' => 'flow', 'digest' => $row['digest'], 'mode' => 'queue', 'lane_order' => '[]', 'state' => 'running', 'review_policy' => 'checks']);
        $lane = DB::table('lab_lanes')->insertGetId(['run_id' => $run, 'position' => 1, 'runtime' => 'node', 'builder' => 'reference', 'reference' => self::REFERENCE, 'status' => 'queued']);
        $used = [
            ['repo' => 'fancy-auto-common', 'name' => '@particle-academy/fancy-auto-common', 'ecosystem' => 'npm', 'version' => '0.2.1', 'reference' => str_repeat('a', 40)],
            ['repo' => 'fancy-flow', 'name' => '@particle-academy/fancy-flow', 'ecosystem' => 'npm', 'version' => '0.85.1', 'reference' => str_repeat('b', 40)],
        ];
        $answer = ['clean' => true, 'report' => ['structural' => ['outcome' => 'pass', 'reasoning' => 'graph and UX passed', 'evidence' => []], 'semantic' => ['outcome' => 'unknown', 'reasoning' => 'reference', 'evidence' => []]],
            'engine' => ['name' => '@particle-academy/fancy-flow', 'version' => '0.85.1', 'reference' => str_repeat('b', 40), 'used_packages' => $used]];
        $this->mock(FlowUxControl::class, function ($mock) use ($answer): void {
            $mock->shouldReceive('run')->once()->andReturn($answer);
        });
        (new RunLaneJob($lane))->handle();
        $saved = DB::table('lab_lanes')->find($lane);
        $this->assertSame('clean', $saved->status, (string) $saved->error);
        $actual = json_decode($saved->used, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($used, $actual);
        $stack = json_decode($saved->stack, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($row['digest'], $stack['definition_digest']);
        $this->assertSame($row['id'], $stack['local_test_id']);
        $this->assertSame('done', DB::table('lab_runs')->where('id', $run)->value('state'));
    }

    public function test_the_private_runtime_still_goes_through_the_existing_graph_checker(): void
    {
        $runtime = new class implements FlowRuntime
        {
            public bool $warning = false;

            public int $calls = 0;

            public function name(): string
            {
                return 'node';
            }

            public function package(): array
            {
                return [];
            }

            public function executableKinds(): ?array
            {
                return null;
            }

            public function run(array $schema, array $initialInputs): array
            {
                $this->calls++;

                return ['ok' => true, 'errors' => [], 'warnings' => $this->warning ? ['edge did not deliver'] : [], 'paused' => false,
                    'paused_detail' => null, 'outputs' => [], 'unsupported' => [], 'snapshots' => [], 'snapshots_omitted' => 0];
            }
        };
        $row = (new LabTests)->draft(new TestSpec(lab: 'flow', title: 'Batch', brief: 'b', structural: 's', semantic: 'm',
            mustUseKinds: $this->spec()['must_use_kinds']), 'unit');
        $test = LabTest::fromRow($row);
        $runner = new LabRunner(runtime: $runtime);
        $this->assertTrue($runner->runReference($test, FlowUxReference::graph(), new \DateTimeImmutable)->structural->passed());
        $runtime->warning = true;
        $this->assertFalse($runner->runReference($test, FlowUxReference::graph(), new \DateTimeImmutable)->structural->passed());
        $runtime->warning = false;
        $missing = FlowUxReference::graph();
        $missing['graph']['nodes'] = array_values(array_filter($missing['graph']['nodes'], fn ($node) => $node['kind'] !== 'lab_score'));
        $this->assertFalse($runner->runReference($test, $missing, new \DateTimeImmutable)->structural->passed());
        $this->assertSame(3, $runtime->calls);
    }
}
