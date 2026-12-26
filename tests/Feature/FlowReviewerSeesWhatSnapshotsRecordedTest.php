<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\FlowTools;
use App\Lab\Hermetic;
use App\Lab\LabRunner;
use App\Lab\Lanes\LaneRuntime;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

/**
 * The semantic reviewer sees what each `lab_snapshot` RECORDED, on every engine.
 *
 * `lab_snapshot` emits nothing by design: its kind declares `outputShape: []`,
 * returns null, and records its value as an info event instead. Every runtime
 * used to hand the reviewer only `ok`, `errors`, `warnings` and `outputs` and
 * drop the events, so the reviewer read `snap: null` and had to guess whether
 * anything was recorded. It guessed differently per lane: run 1385's python
 * lane failed on evidence identical to the node and rust lanes, which passed.
 *
 * Pinned here, per engine: the run outcome carries the snapshots in one shape;
 * the count and the size of what it carries are bounded by configurable limits;
 * the reviewer's prompt contains them; and the node still emits nothing.
 */
final class FlowReviewerSeesWhatSnapshotsRecordedTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        app()->forgetInstance(LaneRuntime::class);

        parent::tearDown();
    }

    /** @return array<string, array{string}> */
    public static function runtimes(): array
    {
        return ['php' => ['php'], 'node' => ['node'], 'python' => ['python'], 'rust' => ['rust']];
    }

    #[DataProvider('runtimes')]
    public function test_the_run_outcome_carries_what_each_snapshot_recorded(string $runtime): void
    {
        $run = $this->runOn($runtime, $this->snapshotGraph(['first']));

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $this->assertArrayHasKey('snapshots', $run, "The {$runtime} run outcome drops what its snapshots recorded.");
        $this->assertSame($this->canonical([[
            'node' => 'snap_first',
            'label' => 'first',
            'value' => $this->fixtureValue(),
            'bytes' => strlen((string) json_encode($this->fixtureValue(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)),
            'truncated' => false,
        ]]), $this->canonical($run['snapshots']));
        $this->assertSame(0, $run['snapshots_omitted']);

        // The node's contract is unchanged: it still emits nothing.
        $this->assertNull($run['outputs']['snap_first'] ?? null, "{$runtime}: lab_snapshot started emitting a value.");
    }

    #[DataProvider('runtimes')]
    public function test_the_number_of_snapshots_carried_is_capped_by_config(string $runtime): void
    {
        config(['lab.snapshots.max_count' => 2]);

        $run = $this->runOn($runtime, $this->snapshotGraph(['one', 'two', 'three']));

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $this->assertCount(2, $run['snapshots'], "{$runtime}: the snapshot count is not capped.");
        $this->assertSame(1, $run['snapshots_omitted'], "{$runtime}: an omitted snapshot is not counted.");
    }

    #[DataProvider('runtimes')]
    public function test_a_snapshot_value_over_the_size_limit_is_truncated_and_says_so(string $runtime): void
    {
        config(['lab.snapshots.max_value_bytes' => 40]);

        $run = $this->runOn($runtime, $this->snapshotGraph(['big']));
        // Measured on the value with its keys sorted, so every engine's preview
        // is the same bytes whatever order its maps came out in.
        $full = (string) json_encode($this->canonical($this->fixtureValue()), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        $this->assertTrue($run['ok'], "{$runtime}: ".implode('; ', $run['errors']));
        $snapshot = $run['snapshots'][0] ?? [];
        $this->assertTrue($snapshot['truncated'] ?? null, "{$runtime}: an oversized snapshot is not marked truncated.");
        $this->assertSame(strlen($full), $snapshot['bytes']);
        $this->assertSame(substr($full, 0, 40), $snapshot['value'], "{$runtime}: the truncated value is not the start of the recorded JSON.");
    }

    #[DataProvider('runtimes')]
    public function test_the_semantic_reviewer_is_shown_what_the_snapshots_recorded(string $runtime): void
    {
        $this->requireRuntime($runtime);
        Http::preventStrayRequests();
        Hermetic::install();
        app()->instance(LaneRuntime::class, new LaneRuntime($runtime));
        PrismMcp::shouldReceive('server')->once()->with('flow')->andThrow(new RuntimeException('Offline fixture; native path.'));
        $tools = FlowTools::resolve();

        $fake = Prism::fake([TextResponseFake::make()
            ->withText('{"outcome":"pass","reasoning":"Recorded.","evidence":["snapshot"]}')
            ->withUsage(new Usage(10, 5))]);

        $report = (new LabRunner)->judge($this->labTest(), [
            'exported' => $this->snapshotGraph(['first']),
            'transcript' => '',
            'refused' => false,
            'error' => null,
        ], $tools, now());

        $this->assertSame('pass', $report->structural->outcome->value, $report->structural->reasoning);

        $prompt = '';
        $fake->assertRequest(function (array $requests) use (&$prompt): void {
            $this->assertNotEmpty($requests, 'The reviewer was never asked.');
            foreach ($requests[0]->messages() as $message) {
                $prompt .= method_exists($message, 'text') ? $message->text() : (string) ($message->content ?? '');
            }
        });

        $outcome = $this->runOutcomeIn($prompt);
        $this->assertArrayHasKey('snapshots', $outcome, "The {$runtime} reviewer was not shown what the snapshots recorded.");
        $this->assertSame('snap_first', $outcome['snapshots'][0]['node'] ?? null);
        $this->assertSame('first', $outcome['snapshots'][0]['label'] ?? null);
        $this->assertSame(
            $this->canonical($this->fixtureValue()),
            $this->canonical($outcome['snapshots'][0]['value'] ?? null),
            "The {$runtime} reviewer was not shown the snapshot's value.",
        );
    }

    /** The run outcome's JSON, as the reviewer prompt prints it. */
    private function runOutcomeIn(string $prompt): array
    {
        $marker = 'WHAT HAPPENED WHEN IT RAN:';
        $at = strpos($prompt, $marker);
        $this->assertNotFalse($at, 'The reviewer prompt no longer shows the run outcome.');

        $rest = substr($prompt, $at + strlen($marker));
        $start = strpos($rest, '{');
        $this->assertNotFalse($start);

        // The outcome is pretty-printed; its closing brace is the first one at
        // the start of a line (column 0 after the heredoc's indent is removed).
        $end = strpos($rest, "\n}", $start);
        $this->assertNotFalse($end);

        $decoded = json_decode(substr($rest, $start, $end - $start + 2), true);
        $this->assertIsArray($decoded, 'The run outcome in the reviewer prompt is not JSON.');

        return $decoded;
    }

    /** @return array<string,mixed> */
    private function runOn(string $runtime, array $schema): array
    {
        $this->requireRuntime($runtime);
        Hermetic::install();

        return RuntimeExecutors::flow($runtime)->run($schema, []);
    }

    private function requireRuntime(string $runtime): void
    {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);

        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }
    }

    /**
     * A trigger, the orders fixture, and one snapshot per label, each reading
     * the fixture on `in`.
     *
     * @param  list<string>  $labels
     * @return array<string,mixed>
     */
    private function snapshotGraph(array $labels): array
    {
        $nodes = [
            ['id' => 'start', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
            ['id' => 'rows', 'kind' => 'lab_fixture', 'position' => ['x' => 1, 'y' => 0], 'config' => ['fixture' => 'customers']],
        ];
        $edges = [['id' => 'e0', 'source' => 'start', 'target' => 'rows']];

        foreach ($labels as $i => $label) {
            $nodes[] = ['id' => "snap_{$label}", 'kind' => 'lab_snapshot', 'position' => ['x' => 2, 'y' => $i], 'config' => ['label' => $label]];
            $edges[] = ['id' => 'e'.($i + 1), 'source' => 'rows', 'target' => "snap_{$label}", 'targetHandle' => 'in'];
        }

        return ['version' => 1, 'metadata' => ['name' => 'snapshots'], 'graph' => ['nodes' => $nodes, 'edges' => $edges]];
    }

    /** What `lab_fixture` publishes for `customers`, which each snapshot records. */
    private function fixtureValue(): array
    {
        $rows = [
            ['id' => 1, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test', 'tier' => 'pro'],
            ['id' => 2, 'name' => 'Grace Hopper', 'email' => 'grace@example.test', 'tier' => 'pro'],
            ['id' => 3, 'name' => 'Alan Turing', 'email' => 'alan@example.test', 'tier' => 'free'],
            ['id' => 4, 'name' => 'Katherine Johnson', 'email' => 'katherine@example.test', 'tier' => 'free'],
            ['id' => 5, 'name' => 'Margaret Hamilton', 'email' => null, 'tier' => 'pro'],
        ];

        return ['rows' => $rows, 'count' => 5, 'fixture' => 'customers'];
    }

    private function labTest(): LabTest
    {
        return new LabTest(
            testId: 0,
            id: 'snapshot-evidence',
            slug: null,
            lab: TestSpec::LAB_FLOW,
            title: 'Snapshot evidence',
            brief: 'Load the customers and record them.',
            structural: 'A trigger, the fixture and a snapshot.',
            semantic: 'The snapshot records the customers.',
            kind: null,
            mustUseKinds: [],
            expectsPause: false,
            input: [],
            referenceGraph: null,
            referenceIds: [],
            digest: '',
            status: 'approved',
        );
    }

    /** Maps with their keys sorted, so key ORDER is not read as a difference. */
    private function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = array_map(fn (mixed $v): mixed => $this->canonical($v), $value);

        if (! array_is_list($out)) {
            ksort($out);
        }

        return $out;
    }
}
