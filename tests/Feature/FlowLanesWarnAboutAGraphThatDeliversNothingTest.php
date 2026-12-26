<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Hermetic;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every lane's engine warns about a graph that runs and delivers nothing.
 *
 * `LabRunner` fails a graph the engine warned about and, on a pass, claims the
 * graph "runs without warnings" on whichever lane it ran. That claim is only
 * true if the lane's engine LOOKS. Until fancy-flow#17 only fancy-flow-php did:
 * the smart-routing reference graph once carried an inverted `switch_case`, PHP
 * warned about the dead edge at once, and the Node, Python and Rust engines ran
 * it and said nothing -- so the lab had to caveat every non-PHP pass.
 *
 * The engines are now held to one table (fancy-conformance
 * `flow/run-diagnostics`). This test holds the lab's PINNED engines to it
 * through the same lane runner a real run uses, so a lane moved back to an
 * engine that does not warn fails here instead of quietly passing graphs it
 * never checked.
 */
final class FlowLanesWarnAboutAGraphThatDeliversNothingTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function runtimes(): array
    {
        return ['php' => ['php'], 'node' => ['node'], 'python' => ['python'], 'rust' => ['rust']];
    }

    #[DataProvider('runtimes')]
    public function test_an_edge_naming_a_port_its_source_never_publishes_warns(string $runtime): void
    {
        $run = $this->runOn($runtime, $this->invertedSwitch(), ['t' => ['kind' => 'a']]);

        // conformance row 0010: `cases` maps VALUE => PORT, so this node can
        // publish `a`, `b` and `default` -- never the `case_a` its edge reads.
        $this->assertContains(
            'Edge e2 reads port "case_a" from node s, which never publishes it — nothing would reach to_case_a at run time. Available: default. Leave sourceHandle off to read the node\'s output.',
            $run['warnings'],
            "The {$runtime} engine did not warn about an undelivered edge.",
        );
    }

    #[DataProvider('runtimes')]
    public function test_a_route_taken_on_a_path_that_did_not_resolve_warns(string $runtime): void
    {
        $run = $this->runOn($runtime, $this->branchOn('{{ $json.urgent }}'), ['t' => ['other' => true]]);

        $this->assertCount(1, $run['warnings'], "The {$runtime} engine did not warn about an unresolved route.");
        $this->assertStringContainsString('took the "false" port because `condition` resolved to NOTHING', $run['warnings'][0]);
    }

    #[DataProvider('runtimes')]
    public function test_ordinary_branching_does_not_warn(string $runtime): void
    {
        // The discipline that makes the other two worth reading: a legitimately
        // false condition, whose `true` edge binds nothing, is not a problem.
        $run = $this->runOn($runtime, $this->branchOn('{{ $json.urgent }}'), ['t' => ['urgent' => false]]);

        $this->assertSame([], $run['warnings']);
    }

    /**
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $inputs
     * @return array{warnings: list<string>}
     */
    private function runOn(string $runtime, array $schema, array $inputs): array
    {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);

        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }

        Hermetic::install();

        return RuntimeExecutors::flow($runtime)->run($schema, $inputs);
    }

    /** @return array<string,mixed> */
    private function invertedSwitch(): array
    {
        $nodes = [
            ['id' => 't', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
            ['id' => 's', 'kind' => 'switch_case', 'position' => ['x' => 1, 'y' => 0], 'config' => [
                'value' => '{{ $json.kind }}',
                'cases' => ['case_a' => 'a', 'case_b' => 'b'],
            ]],
        ];
        $edges = [['id' => 'e1', 'source' => 't', 'target' => 's']];

        foreach (['case_a', 'case_b', 'default'] as $i => $handle) {
            $nodes[] = ['id' => "to_{$handle}", 'kind' => 'log', 'position' => ['x' => 2, 'y' => $i], 'config' => ['message' => $handle]];
            $edges[] = ['id' => 'e'.($i + 2), 'source' => 's', 'target' => "to_{$handle}", 'sourceHandle' => $handle];
        }

        return ['version' => 1, 'graph' => ['nodes' => $nodes, 'edges' => $edges]];
    }

    /** @return array<string,mixed> */
    private function branchOn(string $condition): array
    {
        return ['version' => 1, 'graph' => [
            'nodes' => [
                ['id' => 't', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'b', 'kind' => 'branch', 'position' => ['x' => 1, 'y' => 0], 'config' => ['condition' => $condition]],
                ['id' => 'yes', 'kind' => 'log', 'position' => ['x' => 2, 'y' => 0], 'config' => ['message' => 'true side']],
                ['id' => 'no', 'kind' => 'log', 'position' => ['x' => 2, 'y' => 1], 'config' => ['message' => 'false side']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 't', 'target' => 'b'],
                ['id' => 'e2', 'source' => 'b', 'target' => 'yes', 'sourceHandle' => 'true'],
                ['id' => 'e3', 'source' => 'b', 'target' => 'no', 'sourceHandle' => 'false'],
            ],
        ]];
    }
}
