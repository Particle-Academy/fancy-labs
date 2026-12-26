<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\LabRunner;
use App\Lab\Lanes\FlowMeasurementFault;
use App\Lab\Lanes\FlowRuntime;
use FancyFlow\Schema\FlowGraph;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

final class FlowEvidenceLifecycleTest extends TestCase
{
    public function test_graph_results_exclude_evidence_and_the_stack_retains_each_observation_once(): void
    {
        $measurement = ['schema' => 'v8-functions-v2', 'phase' => 'graph', 'files' => 1, 'packages' => ['@particle-academy/fancy-flow'],
            'sources' => [['path' => 'private-profiler-path-361', 'functions' => [['name' => 'run', 'count' => 1]]]]];
        $root = ['repo' => 'fancy-flow', 'ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow', 'version' => '1.0.0', 'reference' => str_repeat('a', 40)];
        $runtime = $this->runtime(['ok' => true, 'outputs' => ['answer' => 42], 'engine_evidence' => $root + [
            'provenance' => 'flow-v8-executed', 'used_packages' => [$root], 'measurement' => $measurement,
        ]]);
        $runner = new LabRunner(runtime: $runtime);
        $method = new ReflectionMethod($runner, 'attemptRun');
        $result = $method->invoke($runner, new FlowGraph, []);
        $this->assertSame(42, $result['outputs']['answer']);
        $this->assertArrayNotHasKey('engine_evidence', $result);
        $evidence = (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);
        $this->assertSame([$measurement], $evidence['observations']);
        $this->assertArrayNotHasKey('sources', $evidence['measurement']);
        $this->assertSame(1, substr_count(json_encode($evidence, JSON_THROW_ON_ERROR), 'private-profiler-path-361'));
        $method->invoke($runner, new FlowGraph, []);
        $evidence = (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);
        $this->assertSame(2, $evidence['execution_count']);
        $this->assertCount(1, $evidence['observations'], 'Identical observations are not stored twice.');
        $this->assertSame([$root], $evidence['used_packages']);
    }

    public function test_collector_failure_is_a_lab_fault_with_an_attempt_but_no_execution_credit(): void
    {
        $attempt = ['repo' => 'fancy-flow', 'ecosystem' => 'npm', 'name' => '@particle-academy/fancy-flow',
            'version' => '1.0.0', 'reference' => str_repeat('a', 40)];
        $runner = new LabRunner(runtime: $this->runtime(new FlowMeasurementFault('collector exited 3', $attempt)));
        $result = (new ReflectionMethod($runner, 'attemptRun'))->invoke($runner, new FlowGraph, []);
        $this->assertFalse($result['ok']);
        $this->assertSame([], $result['errors'], 'An instrument fault is not an error in the authored graph.');
        $this->assertStringContainsString('Lab Flow measurement fault: collector exited 3', $result['infrastructure_error']);
        $evidence = (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);
        $this->assertSame('flow-attempt-unmeasured', $evidence['provenance']);
        $this->assertSame($attempt['reference'], $evidence['reference']);
        $this->assertSame([], $evidence['used_packages']);
    }

    private function runtime(array|FlowMeasurementFault $result): FlowRuntime
    {
        return new class($result) implements FlowRuntime
        {
            public function __construct(private array|FlowMeasurementFault $result) {}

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
                if ($this->result instanceof FlowMeasurementFault) {
                    throw $this->result;
                }

                return $this->result;
            }
        };
    }
}
