<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\McpLoopback;
use Prism\Mcp\Facades\PrismMcp;
use Prism\Mcp\Tools\RemoteTool;
use Tests\TestCase;

/**
 * The lab reaches `fancy-flow-mcp` the way a CONSUMER does — over MCP.
 *
 * Prism core can hold a `Laravel\Mcp\Server\Tool` in-process through
 * `Tool::make()`, and taking that shortcut would test less: it skips the
 * transport, the JSON-RPC envelope, tool discovery and result framing, which
 * between them are most of what actually breaks for someone integrating.
 *
 * So this asserts the round trip: prism-mcp's real client, laravel/mcp's real
 * route, `FlowBuilderServer`'s real tools. Only the socket is removed
 * ({@see McpLoopback}), and that boundary is stated rather than hidden.
 *
 * The load-bearing case is the last one. It is not enough that the server
 * answers — it must answer with THIS APPLICATION'S OWN node kinds. A flow MCP
 * that can only describe builtins cannot author the lab's flows, which is the
 * precise gap a consumer hit and the reason `withHostKinds` exists.
 */
final class FlowMcpRoundTripTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        McpLoopback::install();

        // Discovery is required now that the locked server supports this
        // revision. A protocol or transport regression must fail the gate.
        PrismMcp::server('flow')->tools();
    }

    public function test_the_client_discovers_the_flow_authoring_tools_over_mcp(): void
    {
        $tools = PrismMcp::server('flow')->tools();

        $this->assertNotEmpty($tools, 'no tools came back over the MCP round trip');

        foreach ($tools as $tool) {
            $this->assertInstanceOf(RemoteTool::class, $tool);
            $this->assertSame('flow', $tool->serverName());
            $this->assertSame('mcp__flow__'.$tool->remoteName(), $tool->name());
        }

        $names = array_map(
            static fn (RemoteTool $tool) => $tool->remoteName(),
            $tools,
        );

        // The authoring verbs the agent needs to build anything at all. Named
        // individually rather than counted: a count passes while the one tool
        // the agent cannot work without is missing.
        foreach ([
            'list_node_kinds',
            'describe_node_kind',
            'create_workflow',
            'add_node',
            'connect_nodes',
            'configure_node',
            'validate_workflow',
            'export_workflow',
            'run_workflow',
        ] as $needed) {
            $this->assertContains($needed, $names, "the agent cannot author without {$needed}");
        }
    }

    public function test_list_node_kinds_returns_the_labs_own_kinds_not_only_builtins(): void
    {
        // THE load-bearing assertion of this file. An MCP that answers but
        // cannot see the host's kinds is worse than one that fails: the agent
        // gets a confident catalogue that is quietly missing everything the
        // application is actually built from.
        $payload = $this->callTool('list_node_kinds', []);

        foreach (['lab_fixture', 'lab_assert', 'lab_score', 'lab_snapshot', 'lab_gate'] as $labKind) {
            $this->assertStringContainsString($labKind, $payload, "{$labKind} is invisible over MCP");
        }

        // And the builtins are still there -- host kinds ADD, never replace.
        $this->assertStringContainsString('llm_call', $payload);
    }

    public function test_describe_node_kind_reports_lab_assert_real_ports_over_the_wire(): void
    {
        // `connect_nodes` validates against these. If the wire reported `out`
        // for a node publishing pass/fail, the agent would author an edge that
        // delivers nothing -- and nothing would say so until a template
        // rendered empty.
        $payload = $this->callTool('describe_node_kind', ['kind' => 'lab_assert']);

        $this->assertStringContainsString('pass', $payload);
        $this->assertStringContainsString('fail', $payload);
    }

    /**
     * Call one MCP tool through the round trip and return its text payload.
     *
     * @param  array<string,mixed>  $arguments
     */
    private function callTool(string $name, array $arguments): string
    {
        $tools = PrismMcp::server('flow')->tools();

        foreach ($tools as $tool) {
            if ($tool instanceof RemoteTool && $tool->serverName() === 'flow' && $tool->remoteName() === $name) {
                return (string) $tool->handle(...$arguments);
            }
        }

        $this->fail("tool {$name} was not offered by the server");
    }
}
