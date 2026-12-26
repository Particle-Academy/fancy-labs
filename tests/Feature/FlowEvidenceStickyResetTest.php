<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\UsedPackages;
use App\Lab\FlowTools;
use App\Lab\LabRunner;
use App\Lab\Lanes\FlowMeasurementFault;
use App\Lab\Tests\LabTest;
use FancyFlow\Schema\FlowGraph;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Facades\Prism;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Support\SequencedFlowRuntime;
use Tests\TestCase;

final class FlowEvidenceStickyResetTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_sticky_fault_earns_no_settlement_credit_after_a_later_attempt(): void
    {
        $runtime = new SequencedFlowRuntime([new FlowMeasurementFault('collector failed', SequencedFlowRuntime::root()), SequencedFlowRuntime::measured()]);
        $runner = new LabRunner(runtime: $runtime);
        $attempt = new ReflectionMethod($runner, 'attemptRun');
        $attempt->invoke($runner, new FlowGraph, []);
        $attempt->invoke($runner, new FlowGraph, []);
        $engine = (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);

        $this->assertSame([], UsedPackages::forLane('flow', 'node', 'reference', 'checks', ['engine' => $engine]));
    }

    #[DataProvider('entrypoints')]
    public function test_a_new_public_judgement_clears_the_sticky_fault(string $entrypoint): void
    {
        Http::preventStrayRequests();
        $model = Prism::fake();
        $runtime = new SequencedFlowRuntime([new FlowMeasurementFault('prior judgement failed', SequencedFlowRuntime::root()), SequencedFlowRuntime::measured()]);
        $runner = new LabRunner(runtime: $runtime);
        $attempt = new ReflectionMethod($runner, 'attemptRun');
        $this->assertFalse($attempt->invoke($runner, new FlowGraph, [])['ok']);
        $test = new LabTest(1, 'test-1', null, 'flow', 'Reset control', 'Run.', 'Run.', 'Run.', null, [], false, [], null, [], str_repeat('a', 64), 'approved');

        if ($entrypoint === 'reference') {
            $runner->runReference($test, [], now());
        } else {
            $tools = (new ReflectionClass(FlowTools::class))->newInstanceWithoutConstructor();
            (new ReflectionMethod(FlowTools::class, '__construct'))->invoke($tools, [], FlowTools::MODE_NATIVE, null);
            $runner->judge($test, ['exported' => null, 'refused' => true, 'transcript' => 'reset control', 'error' => null], $tools, now());
        }

        $this->assertNull((new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner));
        $this->assertTrue($attempt->invoke($runner, new FlowGraph, [])['ok']);
        $engine = (new ReflectionProperty($runner, 'engineEvidence'))->getValue($runner);
        $this->assertSame('flow-v8-executed', $engine['provenance']);
        $this->assertSame(1, $engine['execution_count']);
        $this->assertSame(2, $runtime->calls);
        $model->assertCallCount(0);
    }

    public static function entrypoints(): iterable
    {
        yield 'reference' => ['reference'];
        yield 'judge' => ['judge'];
    }
}
