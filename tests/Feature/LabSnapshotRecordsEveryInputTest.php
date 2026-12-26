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
 * `lab_snapshot` records EVERY input that reached it, keyed by handle, on every engine.
 *
 * It used to record only `input('in')`. The batch-scoring reference graph wires
 * its two aggregate assertions into `snap` on `results_check` and `count_check`,
 * so the snapshot ran and recorded null: the reviewer was shown a node that
 * fired with nothing in it, which reads exactly like a run that did nothing.
 *
 * The rule: a node that received only `in` (every other graph in the lab) still
 * records that value as it is, unwrapped. A node that received anything else
 * records a map of every handle that delivered, `in` included.
 */
final class LabSnapshotRecordsEveryInputTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function runtimes(): array
    {
        return ['php' => ['php'], 'node' => ['node'], 'python' => ['python'], 'rust' => ['rust']];
    }

    #[DataProvider('runtimes')]
    public function test_the_batch_scoring_snapshot_records_both_aggregate_checks(string $runtime): void
    {
        $run = $this->runOn($runtime, $this->batchScoringGraph());

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $snaps = array_values(array_filter($run['snapshots'], fn (array $s): bool => $s['node'] === 'snap'));
        $this->assertNotEmpty($snaps, "{$runtime}: the batch-scoring snapshot never recorded.");

        $value = $snaps[array_key_last($snaps)]['value'];
        $this->assertIsArray($value, "{$runtime}: the snapshot recorded ".json_encode($value).' instead of what reached it.');
        $this->assertArrayHasKey('results_check', $value, "{$runtime}: the results_check input was not recorded.");
        $this->assertArrayHasKey('count_check', $value, "{$runtime}: the count_check input was not recorded.");
        $this->assertNotNull($value['results_check'], "{$runtime}: results_check was recorded as null.");
        $this->assertNotNull($value['count_check'], "{$runtime}: count_check was recorded as null.");
        $this->assertArrayNotHasKey('in', $value, "{$runtime}: an `in` that nothing delivered was recorded.");

        $this->assertNull($run['outputs']['snap'] ?? null, "{$runtime}: lab_snapshot started emitting a value.");
    }

    #[DataProvider('runtimes')]
    public function test_a_snapshot_fed_on_in_and_another_handle_records_both_keyed_by_handle(string $runtime): void
    {
        $graph = ['version' => 1, 'metadata' => ['name' => 'mixed'], 'graph' => [
            'nodes' => [
                ['id' => 'start', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'rows', 'kind' => 'lab_fixture', 'position' => ['x' => 1, 'y' => 0], 'config' => ['fixture' => 'customers']],
                ['id' => 'snap', 'kind' => 'lab_snapshot', 'position' => ['x' => 2, 'y' => 0], 'config' => ['label' => 'mixed']],
            ],
            'edges' => [
                ['id' => 'e0', 'source' => 'start', 'target' => 'rows'],
                ['id' => 'e1', 'source' => 'rows', 'target' => 'snap', 'targetHandle' => 'in'],
                ['id' => 'e2', 'source' => 'rows', 'target' => 'snap', 'targetHandle' => 'again'],
            ],
        ]];

        $run = $this->runOn($runtime, $graph);

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $value = $run['snapshots'][array_key_last($run['snapshots'])]['value'] ?? null;
        $this->assertIsArray($value);
        $this->assertSame(['again', 'in'], $this->sortedKeys($value), "{$runtime}: the snapshot did not key every input by handle.");
        $this->assertSame('customers', $value['in']['fixture'] ?? null);
        $this->assertSame('customers', $value['again']['fixture'] ?? null);
    }

    /**
     * A handle-less edge delivers on `in`, and the engines ALSO make it
     * addressable by the source node's id (`{{ rows.count }}`). That alias is
     * not a handle that reached the node: recording it turned every agent-drawn
     * snapshot into `{in, rows}` instead of the value, which is the shape the
     * `in`-only rule exists to keep.
     */
    #[DataProvider('runtimes')]
    public function test_a_snapshot_on_a_handle_less_edge_records_the_value_not_the_source_id_alias(string $runtime): void
    {
        $graph = ['version' => 1, 'metadata' => ['name' => 'handle-less'], 'graph' => [
            'nodes' => [
                ['id' => 'start', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'rows', 'kind' => 'lab_fixture', 'position' => ['x' => 1, 'y' => 0], 'config' => ['fixture' => 'customers']],
                ['id' => 'snap', 'kind' => 'lab_snapshot', 'position' => ['x' => 2, 'y' => 0], 'config' => ['label' => 'plain']],
            ],
            'edges' => [
                ['id' => 'e0', 'source' => 'start', 'target' => 'rows'],
                ['id' => 'e1', 'source' => 'rows', 'target' => 'snap'],
            ],
        ]];

        $run = $this->runOn($runtime, $graph);

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $value = $run['snapshots'][0]['value'] ?? null;
        $this->assertIsArray($value);
        $this->assertSame(['count', 'fixture', 'rows'], $this->sortedKeys($value), "{$runtime}: recorded ".json_encode(array_keys($value)).' instead of the fixture itself.');
        $this->assertSame('customers', $value['fixture']);
    }

    /** @return list<string> */
    private function sortedKeys(array $value): array
    {
        $keys = array_map('strval', array_keys($value));
        sort($keys);

        return $keys;
    }

    /** The batch-scoring test's reference graph, exactly as the lab ships it. */
    private function batchScoringGraph(): array
    {
        $builtins = require database_path('data/builtin_tests.php');
        foreach ($builtins as $test) {
            if (($test['slug'] ?? null) === 'batch-scoring') {
                return $test['reference_graph'];
            }
        }

        $this->fail('The batch-scoring built-in is gone.');
    }

    /** @return array<string,mixed> */
    private function runOn(string $runtime, array $schema): array
    {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);

        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }

        Hermetic::install();

        return RuntimeExecutors::flow($runtime)->run($schema, []);
    }
}
