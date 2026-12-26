<?php

declare(strict_types=1);

namespace App\Lab\FlowMcp;

final class FlowMcpBrief
{
    public static function get(): array
    {
        return ['slug' => FlowMcpRunner::REFERENCE, 'title' => 'Node workflow MCP: real stdio authoring and execution',
            'brief' => 'Install the exact selected packed fancy-flow-mcp-js candidate in an isolated plain Node consumer. Start its real stdio server as a separate process and connect an external JSON-RPC client. Negotiate MCP, discover the authoring tools, build and connect a manual trigger and a transform, validate, execute, export, import and read back the complete graph. Raw initial_inputs fields must reach the transform with no warning. A seed wrapped in out must return the warning naming its trigger. Unknown kinds, missing workflows, dangling edges and a malformed graph must be refused. Delete an imported copy and prove it is gone. Keep raw request/reply frames and native execution coverage of the exact installed modules. Stop the owned server. Network calls are blocked and any attempt fails. No model or semantic judge is called.',
            'structural' => 'Independent checks of the real transport replies, exact transformed value, warning, graph round trip and negative controls. Candidate tarball integrity, installed module bytes, original receipts and positive native own-function execution must agree before commit credit. Partial drivers and non-zero exits fail.',
            'semantic' => ''];
    }
}
