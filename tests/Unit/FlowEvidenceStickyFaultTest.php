<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Lab\LabRunner;
use App\Lab\Lanes\FlowMeasurementFault;
use FancyFlow\Schema\FlowGraph;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\SequencedFlowRuntime;

final class FlowEvidenceStickyFaultTest extends TestCase
{
    #[DataProvider('unmeasuredAttempts')]
    public function test_a_first_unmeasured_attempt_cannot_be_replaced_by_later_success(array|FlowMeasurementFault $first, string $diagnostic): void
    {
        $runtime = new SequencedFlowRuntime([$first, SequencedFlowRuntime::measured()]);
        $runner = new LabRunner(runtime: $runtime);
        $this->invokeRuntime($runner);
        $original = $this->recordedEvidence($runner);

        foreach ([1, 2] as $repeat) {
            $result = $this->invokeRuntime($runner);
            $this->assertFalse($result['ok']);
            $this->assertSame([], $result['errors'], 'An instrument refusal must not blame the authored graph.');
            $this->assertStringContainsString($diagnostic, $result['infrastructure_error']);
            $this->assertArrayNotHasKey('engine_evidence', $result);
            $this->assertSame($original, $this->recordedEvidence($runner));
            $this->assertSame([], $this->recordedEvidence($runner)['used_packages']);
        }
        $this->assertSame(1, $runtime->calls, 'A failed measurement ends execution within this judgement.');
        $this->assertSame('flow-attempt-unmeasured', $original['provenance']);
        $this->assertArrayNotHasKey('execution_count', $original);
    }

    public static function unmeasuredAttempts(): iterable
    {
        $root = SequencedFlowRuntime::root();
        yield 'thrown collector fault' => [new FlowMeasurementFault('first collector failed', $root), 'first collector failed'];
        yield 'returned collector fault' => [array_replace(SequencedFlowRuntime::answer(), ['ok' => false,
            'infrastructure_error' => 'first returned fault', 'engine_evidence' => $root + [
                'provenance' => 'flow-attempt-unmeasured', 'used_packages' => [],
                'measurement' => ['schema' => 'v8-functions-v2', 'state' => 'fault', 'reason' => 'first returned fault'],
            ]]), 'first returned fault'];
        yield 'unsupported execution' => [array_replace(SequencedFlowRuntime::answer(), ['ok' => false,
            'unsupported' => ['remote_kind'], 'engine_evidence' => $root + [
                'provenance' => 'flow-attempt-unmeasured', 'used_packages' => [],
                'measurement' => ['schema' => 'v8-functions-v2', 'state' => 'unsupported'],
            ]]), 'unsupported'];
    }

    public function test_a_later_failure_cannot_replace_the_first_fault_identity_or_reason(): void
    {
        $runtime = new SequencedFlowRuntime([
            new FlowMeasurementFault('original diagnostic', SequencedFlowRuntime::root()),
            new FlowMeasurementFault('later diagnostic', SequencedFlowRuntime::root('b')),
        ]);
        $runner = new LabRunner(runtime: $runtime);
        $first = $this->invokeRuntime($runner);
        $before = $this->recordedEvidence($runner);
        $second = $this->invokeRuntime($runner);

        $this->assertSame($first['infrastructure_error'], $second['infrastructure_error']);
        $this->assertSame($before, $this->recordedEvidence($runner));
        $this->assertSame(str_repeat('a', 40), $before['reference']);
        $this->assertSame(1, $runtime->calls);
    }

    public function test_a_fault_after_clean_execution_discards_credit_and_blocks_a_later_success(): void
    {
        $runtime = new SequencedFlowRuntime([SequencedFlowRuntime::measured(),
            new FlowMeasurementFault('collector failed after a clean execution', SequencedFlowRuntime::root()),
            SequencedFlowRuntime::measured('later')]);
        $runner = new LabRunner(runtime: $runtime);
        $this->assertTrue($this->invokeRuntime($runner)['ok']);
        $this->assertSame(1, $this->recordedEvidence($runner)['execution_count']);
        $fault = $this->invokeRuntime($runner);
        $before = $this->recordedEvidence($runner);
        $after = $this->invokeRuntime($runner);

        $this->assertFalse($after['ok']);
        $this->assertSame($fault['infrastructure_error'], $after['infrastructure_error']);
        $this->assertSame($before, $this->recordedEvidence($runner));
        $this->assertSame([], $before['used_packages']);
        $this->assertArrayNotHasKey('execution_count', $before);
        $this->assertSame(2, $runtime->calls);
    }

    public function test_clean_measured_executions_keep_distinct_observations_and_execution_count(): void
    {
        $runtime = new SequencedFlowRuntime([SequencedFlowRuntime::measured('first'), SequencedFlowRuntime::measured('second')]);
        $runner = new LabRunner(runtime: $runtime);
        $this->assertTrue($this->invokeRuntime($runner)['ok']);
        $this->assertTrue($this->invokeRuntime($runner)['ok']);
        $evidence = $this->recordedEvidence($runner);

        $this->assertSame(2, $runtime->calls);
        $this->assertSame(2, $evidence['execution_count']);
        $this->assertCount(2, $evidence['observations']);
        $this->assertSame([SequencedFlowRuntime::root()], $evidence['used_packages']);
        $this->assertSame('flow-v8-executed', $evidence['provenance']);
    }

    private function invokeRuntime(LabRunner $runner): array
    {
        return (new ReflectionMethod($runner, 'attemptRun'))->invoke($runner, new FlowGraph, []);
    }

    private function recordedEvidence(LabRunner $runner): array
    {
        return (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);
    }
}
