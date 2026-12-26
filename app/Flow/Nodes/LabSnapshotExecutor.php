<?php

declare(strict_types=1);

namespace App\Flow\Nodes;

use FancyFlow\Contracts\NodeExecutor;
use FancyFlow\Runtime\ExecutionContext;
use FancyFlow\Runtime\RunEvent;

/**
 * `lab_snapshot` — record what reached the node for the run report.
 *
 * What it records: a node that received only `in` (or nothing) records that
 * value as it is. A node that received any other handle records a map of
 * EVERY handle that delivered, keyed by handle, `in` included. Recording only
 * `in` made a snapshot wired on `results_check` + `count_check` (the
 * batch-scoring reference graph) record null although it ran.
 *
 * Terminal, and its kind declares `outputShape: []` — it EMITS NOTHING
 * addressable. That is a claim, and a different one from `null`, which means
 * nobody has said what this node emits. An agent must not read them alike:
 * `[]` is grounds to refuse `{{ in.anything }}` downstream; `null` is not.
 *
 * Keeping one node of each in the lab is what stops that distinction being
 * theoretical.
 */
final class LabSnapshotExecutor implements NodeExecutor
{
    public function execute(ExecutionContext $ctx): mixed
    {
        $label = (string) $ctx->option('label', 'snapshot');

        // The snapshot rides the event stream rather than the return value,
        // which is what lets the kind honestly declare it emits nothing.
        $ctx->emit(RunEvent::log('info', 'snapshot: '.$label, $ctx->node->id, [
            'snapshot' => $label,
            'value' => self::recorded($ctx->inputs, self::handles($ctx)),
        ]));

        return null;
    }

    /**
     * The handles this node's incoming edges deliver on (`in` for a handle-less
     * edge), or null when the graph is not known or nothing is wired in.
     *
     * Read from the EDGES, not the inputs map: an engine also exposes a
     * handle-less edge's value under the source node's id, and `$props` when
     * the workflow declares inputs. Neither is a handle that reached the node.
     *
     * @return list<string>|null
     */
    private static function handles(ExecutionContext $ctx): ?array
    {
        $handles = [];
        foreach ($ctx->graph?->edges ?? [] as $edge) {
            if ($edge->target === $ctx->node->id) {
                $handles[$edge->targetHandle ?? 'in'] = true;
            }
        }

        return $handles === [] ? null : array_keys($handles);
    }

    /**
     * What a snapshot records: `in` alone stays unwrapped (every graph that
     * wires the snapshot on `in`, or on a handle-less edge, reads it that way);
     * any other delivered handle records every delivered handle, keyed by
     * handle. With no known incoming edges it records `in`, as it always did.
     *
     * @param  array<string,mixed>  $inputs
     * @param  list<string>|null  $handles
     */
    public static function recorded(array $inputs, ?array $handles): mixed
    {
        if ($handles === null) {
            return $inputs['in'] ?? null;
        }

        $delivered = [];
        foreach ($handles as $handle) {
            if (array_key_exists($handle, $inputs)) {
                $delivered[$handle] = $inputs[$handle];
            }
        }

        if (array_diff(array_keys($delivered), ['in']) === []) {
            return $delivered['in'] ?? null;
        }

        return $delivered;
    }
}
