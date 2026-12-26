/**
 * WorkflowSchema → React Flow, with a layout that makes an agent's graph legible.
 *
 * ## Why a layout at all
 *
 * `fancy-flow` stores a `position` on every node, and the MCP authoring tools do
 * not ask an agent to choose one — so a graph built through them arrives with
 * every node at `{x: 0, y: 0}`, stacked in a single unreadable pile.
 *
 * That is correct of the authoring API: making a text-driven agent invent screen
 * coordinates would be asking it to do a job it cannot see. The consequence is
 * simply that a VIEWER has to lay them out, which is what this does.
 *
 * ## The layout
 *
 * Longest-path layering: a node sits one column right of its furthest-upstream
 * predecessor, and stacks vertically among its siblings in that column. That
 * puts triggers on the left, terminals on the right, and makes a branch visibly
 * a branch.
 *
 * A node's own position is honoured when it has a real one, so a graph that was
 * laid out by a human editor is not rearranged underneath them.
 */

export type SchemaNode = {
    id: string;
    kind?: string;
    type?: string;
    position?: { x: number; y: number };
    config?: Record<string, unknown>;
};

export type SchemaEdge = {
    id: string;
    source: string;
    target: string;
    sourceHandle?: string | null;
    targetHandle?: string | null;
};

export type WorkflowSchema = {
    version?: number;
    metadata?: Record<string, unknown>;
    graph?: { nodes?: SchemaNode[]; edges?: SchemaEdge[] };
    nodes?: SchemaNode[];
    edges?: SchemaEdge[];
};

const COLUMN = 240;
const ROW = 110;

/** Nodes and edges from either schema shape — nested under `graph`, or flat. */
export function partsOf(schema: WorkflowSchema | null | undefined): {
    nodes: SchemaNode[];
    edges: SchemaEdge[];
} {
    if (!schema) return { nodes: [], edges: [] };

    return {
        nodes: schema.graph?.nodes ?? schema.nodes ?? [],
        edges: schema.graph?.edges ?? schema.edges ?? [],
    };
}

/**
 * Column index per node: one past the deepest predecessor.
 *
 * Iterative rather than recursive, and capped by the node count — a stored graph
 * can contain a cycle (the engine supports them), and a naive depth walk would
 * not return.
 */
function depths(nodes: SchemaNode[], edges: SchemaEdge[]): Record<string, number> {
    const depth: Record<string, number> = {};
    nodes.forEach((n) => (depth[n.id] = 0));

    for (let pass = 0; pass < nodes.length; pass++) {
        let moved = false;

        for (const edge of edges) {
            if (!(edge.source in depth) || !(edge.target in depth)) continue;

            const next = depth[edge.source] + 1;
            if (next > depth[edge.target]) {
                depth[edge.target] = next;
                moved = true;
            }
        }

        if (!moved) break;
    }

    return depth;
}

export function toFlow(schema: WorkflowSchema | null | undefined) {
    const { nodes, edges } = partsOf(schema);
    const depth = depths(nodes, edges);
    const usedRows: Record<number, number> = {};

    const flowNodes = nodes.map((node) => {
        const column = depth[node.id] ?? 0;
        const row = usedRows[column] ?? 0;
        usedRows[column] = row + 1;

        // Honour a REAL position so a human-arranged graph is not rearranged
        // underneath them. `{0,0}` is the authoring default, not a choice.
        const authored =
            node.position && (node.position.x !== 0 || node.position.y !== 0) ? node.position : null;

        const kind = (node.kind ?? node.type ?? '').replace('@particle-academy/', '');

        return {
            id: node.id,
            position: authored ?? { x: column * COLUMN, y: row * ROW },
            data: { label: `${node.id}\n${kind}`, kind },
            style: {
                fontSize: 11,
                borderRadius: 8,
                width: 190,
                whiteSpace: 'pre-line' as const,
            },
        };
    });

    const flowEdges = edges.map((edge) => ({
        id: edge.id,
        source: edge.source,
        target: edge.target,
        sourceHandle: edge.sourceHandle ?? undefined,
        targetHandle: edge.targetHandle ?? undefined,
        // The handle is drawn as the edge LABEL, deliberately. A named source
        // port is the single most common thing to get wrong in a flow graph —
        // an edge naming a port the node does not publish delivers nothing,
        // silently — so it is the one detail a viewer must not have to hover to
        // see.
        label: edge.sourceHandle ?? undefined,
        labelStyle: { fontSize: 10 },
        animated: false,
    }));

    return { nodes: flowNodes, edges: flowEdges };
}
