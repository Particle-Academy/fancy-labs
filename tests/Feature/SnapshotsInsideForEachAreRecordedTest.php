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
 * A `lab_snapshot` inside a `for_each` body is recorded once per iteration, on every engine.
 *
 * Run 1388 (test 7): the snapshot sat in the iteration body, gated on the
 * assert's `pass`. The PHP lane recorded 5 snapshots for 5 rows; the node,
 * python and rust lanes recorded `snapshots: []` with nothing omitted, so the
 * reviewer failed three lanes whose graphs did exactly what was asked.
 */
final class SnapshotsInsideForEachAreRecordedTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function runtimes(): array
    {
        return ['php' => ['php'], 'node' => ['node'], 'python' => ['python'], 'rust' => ['rust']];
    }

    #[DataProvider('runtimes')]
    public function test_a_snapshot_in_the_iteration_body_is_recorded_once_per_item(string $runtime): void
    {
        $run = $this->runOn($runtime, $this->loopGraph());

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $snaps = array_values(array_filter($run['snapshots'], fn (array $s): bool => $s['label'] === 'scored-row'));
        $this->assertCount(5, $snaps, "{$runtime}: recorded ".count($snaps).' in-loop snapshots for 5 rows (omitted: '.$run['snapshots_omitted'].').');

        foreach ($snaps as $snap) {
            $this->assertTrue($snap['value']['passed'] ?? null, "{$runtime}: an in-loop snapshot did not record the passing assertion: ".json_encode($snap['value']));
        }
    }

    /** Test 7's shape: load, iterate, score each row, assert the total, snapshot on pass. */
    private function loopGraph(): array
    {
        return ['version' => 1, 'metadata' => ['name' => 'loop snapshots'], 'graph' => [
            'nodes' => [
                ['id' => 'start', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'rows', 'kind' => 'lab_fixture', 'position' => ['x' => 1, 'y' => 0], 'config' => ['fixture' => 'customers']],
                ['id' => 'each', 'kind' => 'for_each', 'position' => ['x' => 2, 'y' => 0], 'config' => ['source' => '{{ in.rows }}']],
                ['id' => 'score', 'kind' => 'lab_score', 'position' => ['x' => 3, 'y' => 0], 'config' => ['criteria' => ['accuracy', 'completeness']]],
                ['id' => 'check', 'kind' => 'lab_assert', 'position' => ['x' => 4, 'y' => 0], 'config' => ['expression' => '{{ in.total }}', 'expectation' => 'the row was scored']],
                ['id' => 'snap', 'kind' => 'lab_snapshot', 'position' => ['x' => 5, 'y' => 0], 'config' => ['label' => 'scored-row']],
            ],
            'edges' => [
                ['id' => 'e1', 'source' => 'start', 'target' => 'rows'],
                ['id' => 'e2', 'source' => 'rows', 'target' => 'each'],
                ['id' => 'e3', 'source' => 'each', 'target' => 'score', 'sourceHandle' => 'item'],
                ['id' => 'e4', 'source' => 'score', 'target' => 'check'],
                ['id' => 'e5', 'source' => 'check', 'target' => 'snap', 'sourceHandle' => 'pass'],
            ],
        ]];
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
