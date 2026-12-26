<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Flow\Nodes\LabAssertExecutor;
use App\Lab\Hermetic;
use App\Lab\Lanes\RuntimeExecutors;
use App\Lab\Tests\TestSpec;
use FancyFlow\Engine\FlowRunner;
use FancyFlow\ExecutorRegistry;
use FancyFlow\Mcp\Support\FlowAuthoring;
use FancyFlow\NodeKindRegistry;
use FancyFlow\Runtime\ExecutionContext;
use FancyFlow\Schema\FlowEdge;
use FancyFlow\Schema\FlowGraph;
use FancyFlow\Schema\FlowNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class LabAssertValueTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('payloads')]
    public function test_both_routes_preserve_the_input_and_every_legacy_field(
        mixed $input,
        string $expression,
        string $branch,
        string $actual,
    ): void {
        $ctx = new ExecutionContext(
            new FlowNode('assert', 'lab_assert', config: [
                'expression' => $expression,
                'expectation' => 'the recorded condition holds',
            ]),
            ['in' => $input],
            static function (): void {},
        );

        $output = (new LabAssertExecutor)->execute($ctx);

        $this->assertSame($branch, $output['branch']);
        $this->assertArrayHasKey('value', $output['value']);
        $this->assertSame($input, $output['value']['value']);
        unset($output['value']['value']);
        $this->assertSame([
            'passed' => $branch === 'pass',
            'actual' => $actual,
            'expectation' => 'the recorded condition holds',
        ], $output['value']);
    }

    public static function payloads(): array
    {
        $records = [['id' => 7, 'name' => 'Zoë 🧪', 'scores' => ['accuracy' => 0.95]]];

        return [
            'scored records survive a count assertion' => [
                ['count' => 1, 'results' => $records], '{{ in.count }}', 'pass', '1',
            ],
            'scored records survive a failed flag assertion' => [
                ['accepted' => false, 'results' => $records], '{{ in.accepted }}', 'fail', 'false',
            ],
            'true' => [true, '{{ in }}', 'pass', 'true'],
            'false' => [false, '{{ in }}', 'fail', 'false'],
            'integer' => [7, '{{ in }}', 'pass', '7'],
            'zero' => [0, '{{ in }}', 'fail', '0'],
            'float' => [1.25, '{{ in }}', 'pass', '1.25'],
            'null' => [null, '{{ in }}', 'fail', ''],
            'empty array' => [[], '{{ in }}', 'fail', '[]'],
            'empty string' => ['', '{{ in }}', 'fail', ''],
            'false text' => ['false', '{{ in }}', 'fail', 'false'],
            'unicode' => ['Zoë 🧪', '{{ in }}', 'pass', 'Zoë 🧪'],
        ];
    }

    #[DataProvider('fixtureRoutes')]
    public function test_the_original_records_reach_only_the_selected_snapshot(string $fixture, string $branch, int $count): void
    {
        $graph = new FlowGraph([
            new FlowNode('fixture', 'lab_fixture', config: ['fixture' => $fixture]),
            new FlowNode('assert', 'lab_assert', config: ['expression' => '{{ in.count }}']),
            new FlowNode('passed', 'lab_snapshot', config: ['label' => 'passed']),
            new FlowNode('failed', 'lab_snapshot', config: ['label' => 'failed']),
        ], [
            new FlowEdge('input', 'fixture', 'assert'),
            new FlowEdge('pass', 'assert', 'passed', sourceHandle: 'pass'),
            new FlowEdge('fail', 'assert', 'failed', sourceHandle: 'fail'),
        ]);

        $result = (new FlowRunner)->run($graph, app(ExecutorRegistry::class));

        $this->assertTrue($result->ok);
        $snapshots = [];
        foreach ($result->events as $event) {
            if ($event->type === 'log' && isset($event->detail['snapshot'])) {
                $snapshots[$event->detail['snapshot']] = $event->detail['value'];
            }
        }
        $this->assertSame([$branch === 'pass' ? 'passed' : 'failed'], array_keys($snapshots));
        $snapshot = array_values($snapshots)[0];
        $this->assertArrayHasKey('value', $snapshot);
        $this->assertSame($result->output('fixture'), $snapshot['value']);
        $this->assertCount($count, $snapshot['value']['rows']);
        $this->assertSame((string) $count, $snapshot['actual']);
    }

    public static function fixtureRoutes(): array
    {
        return ['pass' => ['customers', 'pass', 5], 'fail' => ['empty', 'fail', 0]];
    }

    public function test_a_broken_expression_keeps_the_input_and_its_broken_verdict(): void
    {
        $input = ['results' => [['id' => 7]]];
        $ctx = new ExecutionContext(
            new FlowNode('assert', 'lab_assert', config: ['expression' => '{{ in.missing }}']),
            ['in' => $input],
            static function (): void {},
        );

        $output = (new LabAssertExecutor)->execute($ctx);

        $this->assertSame('fail', $output['branch']);
        $this->assertArrayHasKey('value', $output['value']);
        $this->assertSame($input, $output['value']['value']);
        unset($output['value']['value']);
        $this->assertSame([
            'passed' => false,
            'actual' => null,
            'expectation' => '',
            'broken' => true,
            'reason' => 'Expression {{ in.missing }} did not resolve against this node\'s inputs. That is a broken assertion, not a failed one — the path names nothing, so there was never a value to test.',
        ], $output['value']);
    }

    public function test_no_in_port_passes_null_instead_of_another_ports_payload(): void
    {
        $ctx = new ExecutionContext(
            new FlowNode('assert', 'lab_assert', config: ['expression' => '{{ other.checked }}']),
            ['other' => ['checked' => true]],
            static function (): void {},
        );

        $output = (new LabAssertExecutor)->execute($ctx);

        $this->assertSame('pass', $output['branch']);
        $this->assertArrayHasKey('value', $output['value']);
        $this->assertNull($output['value']['value']);
        $this->assertTrue($output['value']['passed']);
        $this->assertSame('true', $output['value']['actual']);
    }

    public function test_authoring_declares_the_payload_and_a_downstream_path_on_the_existing_ports(): void
    {
        $authoring = FlowAuthoring::withHostKinds(app(NodeKindRegistry::class));
        $described = $authoring->describeKind($authoring->kinds()->get('lab_assert'));

        $this->assertSame(['pass', 'fail'], $described['ports']['outputs']);
        $fields = array_column($described['emits']['fields'], null, 'path');
        $this->assertArrayHasKey('value', $fields);
        $this->assertSame('any', $fields['value']['type']);
        $this->assertStringContainsString('{{ in.value.results }}', $fields['value']['description']);
        $this->assertStringContainsString('both', $fields['value']['description']);
    }

    #[DataProvider('laneAssertions')]
    public function test_every_lane_retains_the_fixture_after_a_count_or_broken_assertion(
        string $runtime,
        string $fixture,
        string $expression,
        string $branch,
        bool $broken,
    ): void {
        RuntimeExecutors::forget();
        $why = (new RuntimeExecutors)->refusal(TestSpec::LAB_FLOW, $runtime);
        if ($why !== null) {
            $this->markTestSkipped("The {$runtime} flow lane cannot run here: {$why}");
        }
        Hermetic::install();
        $schema = ['version' => 1, 'metadata' => ['name' => 'assertion input retention'], 'graph' => [
            'nodes' => [
                ['id' => 'start', 'kind' => 'manual_trigger', 'position' => ['x' => 0, 'y' => 0]],
                ['id' => 'fixture', 'kind' => 'lab_fixture', 'position' => ['x' => 1, 'y' => 0], 'config' => ['fixture' => $fixture]],
                ['id' => 'assert', 'kind' => 'lab_assert', 'position' => ['x' => 2, 'y' => 0], 'config' => ['expression' => $expression]],
                ['id' => 'pass', 'kind' => 'lab_snapshot', 'position' => ['x' => 3, 'y' => 0], 'config' => ['label' => 'pass']],
                ['id' => 'fail', 'kind' => 'lab_snapshot', 'position' => ['x' => 3, 'y' => 1], 'config' => ['label' => 'fail']],
            ],
            'edges' => [
                ['id' => 'start', 'source' => 'start', 'target' => 'fixture'],
                ['id' => 'input', 'source' => 'fixture', 'target' => 'assert'],
                ['id' => 'pass', 'source' => 'assert', 'sourceHandle' => 'pass', 'target' => 'pass'],
                ['id' => 'fail', 'source' => 'assert', 'sourceHandle' => 'fail', 'target' => 'fail'],
            ],
        ]];

        $result = RuntimeExecutors::flow($runtime)->run($schema, []);

        $this->assertTrue($result['ok'], implode('; ', $result['errors']));
        $this->assertCount(1, $result['snapshots']);
        $this->assertSame($branch, $result['snapshots'][0]['label']);
        $payload = $result['snapshots'][0]['value'];
        $this->assertArrayHasKey('value', $payload);
        $this->assertSame($result['outputs']['fixture'], $payload['value']);
        $this->assertSame($branch === 'pass', $payload['passed']);
        $this->assertSame($broken, $payload['broken'] ?? false);
        $this->assertSame($broken ? null : ($fixture === 'empty' ? '0' : '5'), $payload['actual']);
    }

    public static function laneAssertions(): array
    {
        $cases = [];
        foreach (['php', 'node', 'python', 'rust'] as $runtime) {
            $cases[$runtime.' pass'] = [$runtime, 'customers', '{{ in.count }}', 'pass', false];
            $cases[$runtime.' fail'] = [$runtime, 'empty', '{{ in.count }}', 'fail', false];
            $cases[$runtime.' broken'] = [$runtime, 'customers', '{{ in.missing }}', 'fail', true];
        }

        return $cases;
    }
}
