<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Hermetic;
use App\Lab\LabRunner;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Workflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The CONTROL for Flow lanes: hand-authored graphs, no agent, every engine.
 *
 * A Flow lane on Node, Python or Rust runs the agent's graph on that engine,
 * with the lab's five kinds ported beside it. Before a lane's verdict can be
 * read as a fact about the ENGINE, the port and the hermetic box around it have
 * to be shown to reproduce the PHP run on graphs nobody's agent built. Without
 * this, every lane that disagreed with PHP would be ambiguous between an engine
 * divergence and a mistake in the lab's own port — and the second is the one
 * that would quietly be reported as the first.
 *
 * Every built-in test's reference graph (all seven, all five lab kinds, the pause, the
 * subflow, the echo capabilities) runs on PHP and on the runtime, and the two
 * answers must be identical: ok, pause, errors, warnings and every node output.
 *
 * A runtime this machine cannot run is SKIPPED BY NAME, with the reason
 * preflight gives. It is never counted as agreement.
 */
final class FlowLanesRunTheReferenceGraphsLikePhpTest extends TestCase
{
    use RefreshDatabase;

    /**
     * `lab_score` scores what a map SAYS, not the order its keys came out in.
     *
     * Engines disagree on key order (fancy-flow-rs emits `for_each`'s
     * `{count, items}`, PHP `{items, count}`), so a score keyed on the order
     * would differ per lane for a reason that is the lab's.
     */
    public function test_lab_score_ignores_the_order_of_a_maps_keys(): void
    {
        $schema = [
            'version' => 1,
            'metadata' => ['name' => 'score'],
            'graph' => [
                'nodes' => [
                    ['id' => 'start', 'kind' => 'manual_trigger'],
                    ['id' => 'score', 'kind' => 'lab_score', 'config' => ['criteria' => ['accuracy', 'completeness']]],
                ],
                'edges' => [['id' => 'e1', 'source' => 'start', 'target' => 'score']],
            ],
        ];

        $php = RuntimeExecutors::flow('php');
        $one = $php->run($schema, ['start' => ['items' => [['id' => 1, 'tier' => 'pro']], 'count' => 1]]);
        $two = $php->run($schema, ['start' => ['count' => 1, 'items' => [['tier' => 'pro', 'id' => 1]]]]);

        $this->assertTrue($one['ok']);
        $this->assertSame($one['outputs']['score'], $two['outputs']['score']);
    }

    public function test_batch_scoring_asserts_the_per_item_results_and_count(): void
    {
        Hermetic::install();

        $test = self::references()['batch-scoring'];
        $schema = $test['reference_graph'];
        $graph = Workflow::import($schema, registry: app(NodeKindRegistry::class))->graph;
        $run = RuntimeExecutors::flow('php')->run($schema, LabRunner::seedEntryNodes($graph, $test['input']));

        $this->assertTrue($run['ok']);
        $this->assertSame('pass', $run['outputs']['check']['branch'] ?? null, 'the per-item results assertion did not pass');
        $this->assertSame('pass', $run['outputs']['count']['branch'] ?? null, 'the iteration count assertion did not pass');
        $this->assertArrayHasKey('snap', $run['outputs'], 'the successful aggregate was not snapshotted');

        $aggregate = $run['outputs']['each']['value'] ?? null;
        $this->assertIsArray($aggregate);
        $this->assertSame(5, $aggregate['count'] ?? null);
        $this->assertCount(5, $aggregate['results'] ?? []);
        $this->assertSame([], $aggregate['failures'] ?? null, 'the reference batch must not hide failed items');
        foreach ($aggregate['results'] as $result) {
            $this->assertArrayHasKey('score', $result);
        }
    }

    /**
     * The control has to be right before anything is compared against it.
     *
     * Every reference graph runs on PHP without an error or a warning, and
     * pauses exactly when its test expects a pause. Nothing checked this
     * until lanes: the smart-routing reference had an inverted `switch_case`
     * that delivered nothing down one edge, hidden while a live model answered
     * its router.
     */
    public function test_every_reference_graph_runs_clean_on_php(): void
    {
        Hermetic::install();

        foreach (self::references() as $id => $test) {
            $schema = $test['reference_graph'];
            $graph = Workflow::import($schema, registry: app(NodeKindRegistry::class))->graph;
            $run = RuntimeExecutors::flow('php')->run($schema, LabRunner::seedEntryNodes($graph, $test['input']));

            $this->assertSame([], $run['warnings'], "{$id}: the reference graph warns.");
            $this->assertSame([], $run['errors'], "{$id}: the reference graph errors.");
            $this->assertSame($test['expects_pause'], $run['paused'], "{$id}: pause expectation.");
        }
    }

    /**
     * Reference graphs each engine has NO EXECUTOR for, and which kinds.
     *
     * Measured, not assumed (2026-09-14). The Python and Rust engines bind no `agent`;
     * the Node engine ships executors for the structural and logic kinds and
     * leaves triggers, I/O, stores, model calls and human steps to its host.
     *
     * @var array<string, array<string, list<string>>>
     */
    private const UNSUPPORTED = [
        'node' => [
            'intake-triage' => ['llm_call', 'webhook_trigger'],
            'nightly-sync' => ['api_request', 'notify', 'schedule_trigger', 'wait', 'webhook_out'],
            'smart-routing' => ['memory_store'],
            'research-agent' => ['agent', 'data_store', 'embed_search', 'tool_use'],
            'human-in-loop' => ['human_approval', 'user_input'],
        ],
        'python' => ['research-agent' => ['agent']],
        'rust' => ['research-agent' => ['agent']],
    ];

    /**
     * Reference graphs an engine RUNS, and runs differently from PHP, because of
     * a defect found in that engine — each with where it lives.
     *
     * @var array<string, array<string, string>>
     */
    private const DIVERGES = [
        // `composed` diverged on Node until @particle-academy/fancy-flow 0.70.3:
        // a subflow with no `inputs` mapping seeded a node id `__parent` that
        // nothing read, so the child ran with no inputs. This test caught the
        // fix the moment the package was updated.
        'node' => [],
        'python' => [],
        'rust' => [
            // fancy-flow-rs src/nodes/ai.rs `LlmRouter`: reads `routes` as a list
            // of STRINGS, so the `{port, description}` routes PHP, Python and
            // Node take are dropped and it publishes on `default`. It consults
            // no LlmClient (reason is always ""), and passes `in` where the
            // others pass every input.
            'smart-routing' => 'llm_router drops {port, description} routes and routes to default',
            // fancy-flow-rs src/nodes/structural.rs `run_child`: the subflow
            // returns the child's outputs bare where PHP, Python and Node
            // publish `{__port: "out", value}`, and a node's inputs carry only
            // its ports (`in`), not the upstream node ids PHP adds (`start`).
            'composed' => 'subflow publishes bare outputs and passes only port inputs',
        ],
    ];

    /** @return array<string, array{string}> */
    public static function runtimes(): array
    {
        return ['node' => ['node'], 'python' => ['python'], 'rust' => ['rust']];
    }

    #[DataProvider('runtimes')]
    public function test_every_reference_graph_runs_on_the_runtime_exactly_as_on_php(string $runtime): void
    {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);

        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }

        Hermetic::install();
        $php = RuntimeExecutors::flow('php');
        $other = RuntimeExecutors::flow($runtime);
        $compared = 0;
        $diverged = 0;
        $unsupported = [];

        foreach (self::references() as $id => $test) {
            $schema = $test['reference_graph'];
            $graph = Workflow::import($schema, registry: app(NodeKindRegistry::class))->graph;
            $seeds = LabRunner::seedEntryNodes($graph, $test['input']);

            $expected = $php->run($schema, $seeds);
            $actual = $other->run($schema, $seeds);
            if ($runtime === 'node') {
                // Provenance is additional evidence, not a node output. Check
                // it independently; keep every behavioral comparison below.
                $this->assertSame('v8-functions-v2', $actual['engine_evidence']['measurement']['schema'] ?? null);
                if ($actual['unsupported'] !== []) {
                    $this->assertSame([], $actual['engine_evidence']['used_packages']);
                } else {
                    $this->assertContains('fancy-flow', array_column($actual['engine_evidence']['used_packages'] ?? [], 'repo'));
                }
                unset($actual['engine_evidence']);
            }

            // An engine with no executor for a kind ran nothing, and says so.
            // That is recorded and pinned below, never counted as agreement.
            if ($actual['unsupported'] !== []) {
                $unsupported[$id] = $actual['unsupported'];

                continue;
            }

            // A divergence already found in the ENGINE, pinned so it stays
            // visible: the test fails the day it is fixed, which is when the
            // graph moves back into the compared set.
            if (isset(self::DIVERGES[$runtime][$id])) {
                $this->assertNotSame(
                    self::canonical($expected),
                    self::canonical($actual),
                    "{$id} now runs on {$runtime} exactly as on PHP. The divergence pinned here was fixed: remove it from DIVERGES.",
                );
                $diverged++;

                continue;
            }

            $this->assertSame(
                self::canonical($expected),
                self::canonical($actual),
                "{$id}: the {$runtime} engine's run differs from PHP's.",
            );
            $compared++;
        }

        $this->assertSame(
            self::UNSUPPORTED[$runtime],
            $unsupported,
            "The reference graphs the {$runtime} engine cannot run changed. A gap that closed is good news: move the graph into the compared set by updating this list.",
        );

        // A vacuity guard: every reference is either compared or pinned as one
        // this engine cannot run, and at least one is compared.
        $this->assertSame(count(self::references()), $compared + $diverged + count($unsupported));
        $this->assertGreaterThan(0, $compared);
    }

    /**
     * The approved flow tests that carry a reference graph, by slug -- the
     * built-ins, and any test a person gave one.
     *
     * @return array<string, array<string,mixed>>
     */
    private static function references(): array
    {
        $tests = [];

        foreach ((new LabTests)->approved(TestSpec::LAB_FLOW) as $test) {
            if ($test['reference_graph'] !== null) {
                $tests[$test['slug'] ?? $test['key']] = $test;
            }
        }

        // Seven built-ins. Fewer means the store lost a control, and every
        // assertion below would pass over the ones that are missing.
        if (count($tests) < 7) {
            throw new \RuntimeException('Only '.count($tests).' flow tests carry a reference graph; the seven built-ins should.');
        }

        return $tests;
    }

    /**
     * JSON with keys sorted, so a map's key ORDER is not read as a difference
     * while its contents and every list's order still are.
     *
     * @param  array<string,mixed>  $run
     */
    private static function canonical(array $run): string
    {
        return (string) json_encode(self::sortKeys($run), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
