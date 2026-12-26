<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\PhpFlowRuntime;
use Tests\TestCase;

/**
 * Every judged PHP run starts with empty flow memory, as Node, Python and Rust do.
 *
 * The package's Laravel default keeps `memory_store` and `data_store` in the
 * app's cache. A builder's trial run through the MCP `run_workflow` tool wrote
 * there first, so the judged run appended a second copy of the same record and
 * the reviewer failed test-11 for a duplicate the graph never made (run 2300).
 */
final class PhpFlowRunsStartWithEmptyMemoryTest extends TestCase
{
    /** @param array<string,mixed> $config */
    private function graph(string $kind, array $config): array
    {
        return [
            'version' => 1,
            'metadata' => ['name' => 'memory'],
            'graph' => [
                'nodes' => [
                    ['id' => 'start', 'kind' => 'manual_trigger'],
                    ['id' => 'store', 'kind' => $kind, 'config' => $config],
                ],
                'edges' => [['id' => 'e1', 'source' => 'start', 'target' => 'store']],
            ],
        ];
    }

    public function test_a_second_run_does_not_see_what_the_first_one_remembered(): void
    {
        $graph = $this->graph('@particle-academy/memory_store', ['operation' => 'append', 'key' => 'log', 'value' => 'seen']);

        foreach ([1, 2] as $run) {
            $result = (new PhpFlowRuntime)->run($graph, []);

            $this->assertTrue($result['ok'], implode(' ', $result['errors']));
            $this->assertSame(['seen'], $result['outputs']['store'], "run {$run}");
        }
    }

    public function test_a_second_run_does_not_see_rows_the_first_one_stored(): void
    {
        $first = (new PhpFlowRuntime)->run($this->graph('data_store', ['operation' => 'set', 'table' => 't', 'key' => 'k', 'value' => 'v']), []);
        $second = (new PhpFlowRuntime)->run($this->graph('data_store', ['operation' => 'list', 'table' => 't']), []);

        $this->assertSame('v', $first['outputs']['store']);
        $this->assertSame([], $second['outputs']['store']);
    }
}
