<?php

declare(strict_types=1);

namespace App\Lab;

use FancyFlow\Laravel\Models\Workflow as WorkflowModel;
use FancyFlow\Nodes\Support\EchoHttpClient;
use FancyFlow\Nodes\Support\HttpClient;

/**
 * Make a lab run hermetic: no network, no clock drift, nothing outside the box.
 *
 * ## Why this is not optional
 *
 * The first full run failed three scenarios for reasons that had nothing to do
 * with the agent or the engine:
 *
 *   - `api_request` resolved a real hostname and got `cURL error 6`;
 *   - `subflow` looked up a workflow in a table that had no rows;
 *   - `llm_router` had no configured model.
 *
 * Every one of those was reported as a STRUCTURAL FAILURE of the agent's graph,
 * which is a lie of exactly the kind this lab exists to catch. **A harness that
 * fails for environmental reasons and reports it as a defect in its subject is
 * worse than no harness**, because its output looks like evidence.
 *
 * The fix is to close the box rather than to loosen the check. A graph that
 * calls an API should still be judged on whether it calls it correctly — so the
 * call is intercepted and answered, not skipped.
 *
 * ## What is deliberately NOT faked
 *
 * The engine, the executors, the registries and the MCP tools all run for real.
 * The only things replaced are the edges of the world: HTTP, and the stored
 * workflow a `subflow` resolves. Faking anything inside the boundary would mean
 * the lab was testing its own doubles.
 */
final class Hermetic
{
    /** The workflow name a `subflow` scenario is expected to reach for. */
    public const SUBFLOW_NAME = 'existing-workflow';

    public static function install(): void
    {
        // HTTP determinism is bound in LabFlowServiceProvider::register(), which
        // is the only point early enough -- see the note there.
        self::seedSubflowTarget();
    }

    /**
     * Make the outbound builtins deterministic -- through the ENGINE's own seam.
     *
     * `api_request` and `webhook_out` take an injectable `HttpClient`, and
     * `EchoHttpClient` is the deterministic implementation the package ships for
     * exactly this. Binding it in the container is a supported extension point,
     * so the nodes still run for real; only the far end of the socket changes.
     *
     * **`Http::fake('*')` was the first attempt and it was wrong.** Laravel's
     * HTTP client is shared, so faking every URL also intercepted PRISM'S CALL
     * TO THE MODEL -- the agent stopped being able to think, and it surfaced as
     * "the envelope is not JSON-RPC 2.0". A blunt fake reaches further than the
     * thing it was aimed at, and in a harness that means silently changing the
     * subject under test.
     *
     * The injectable contract keeps the blast radius exactly one dependency
     * wide, and it is the seam the package documents.
     */
    private static function fakeOutboundHttp(): void
    {
        app()->instance(HttpClient::class, new EchoHttpClient);
    }

    /**
     * Give `subflow` something real to resolve.
     *
     * The `composed` scenario asks the agent to INVOKE an existing workflow
     * rather than reimplement it — which is only a meaningful instruction if one
     * exists. Without this the scenario tested whether the agent could invent a
     * workflow that was never there, and reported its absence as the agent's
     * mistake.
     *
     * Idempotent: the lab runs repeatedly in one process during a full sweep.
     */
    private static function seedSubflowTarget(): void
    {
        if (! class_exists(WorkflowModel::class)) {
            return;
        }

        if (WorkflowModel::query()->where('name', self::SUBFLOW_NAME)->exists()) {
            return;
        }

        WorkflowModel::query()->create([
            'name' => self::SUBFLOW_NAME,
            'version' => 1,
            // The column is `schema` and it holds the FULL WorkflowSchema --
            // nodes nested under `graph`, kinds named with `kind`. Taken from a
            // round trip through `Workflow::export()` rather than from memory;
            // the wrong shape imports as `ok: true` with zero nodes, which is a
            // silent empty success and would make the subflow resolve to
            // nothing while reporting fine.
            'schema' => self::subflowTarget(),
        ]);
    }

    /**
     * The stored workflow a `subflow` resolves, as a WorkflowSchema.
     *
     * One definition for every engine: the PHP lab seeds it into the workflows
     * table, and the Node, Python and Rust lane runners are handed it in their
     * request, so a `subflow` reaches the same graph on every lane.
     *
     * @return array<string,mixed>
     */
    public static function subflowTarget(): array
    {
        return [
            'version' => 1,
            'metadata' => ['name' => self::SUBFLOW_NAME],
            'graph' => [
                'nodes' => [
                    ['id' => 'in', 'kind' => 'manual_trigger'],
                    ['id' => 'work', 'kind' => 'transform', 'config' => ['expression' => '{{ in }}']],
                ],
                'edges' => [
                    ['id' => 'e1', 'source' => 'in', 'target' => 'work'],
                ],
            ],
        ];
    }
}
