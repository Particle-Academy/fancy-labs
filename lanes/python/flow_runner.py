"""The Flow lab's PYTHON lane: run an exported graph on fancy-flow (Python).

    python lanes/python/flow_runner.py version
    python lanes/python/flow_runner.py kinds
    python lanes/python/flow_runner.py run <request.json>

`run` reads {"schema", "initialInputs", "workflows", "snapshotLimits"} and prints
{"ok", "errors", "warnings", "paused", "paused_detail", "outputs", "unsupported",
"snapshots", "snapshots_omitted"}. `snapshots` is what each `lab_snapshot`
recorded, as {"node", "label", "value"} in run order, up to
`snapshotLimits.maxCount` (default 20) with the rest counted as omitted; the
size bound is applied by the PHP side, once for every engine.
`kinds` prints every kind id this engine has an executor for, the lab's included.

The same contract as lanes/node/flow-runner.mjs and lanes/rust; the PHP side is
App\\Lab\\Lanes\\ProcessFlowRuntime. The lab's five kinds are ported below from
app/Flow/Nodes, and the hermetic box matches LabFlowServiceProvider: the echo
HTTP client, the first-declared-route router, and the stored workflows the
request carries for `subflow`.
"""

from __future__ import annotations

import hashlib
import json
import sys
import traceback
from importlib.metadata import version as installed_version

from installed_commit import installed_commit

from fancy_flow import (
    ConfigField,
    FlowRunner,
    NodeKind,
    NodeKindRegistry,
    Port,
    PortDescriptor,
    RunEvent,
    RunOptions,
    builtin,
    capabilities,
    import_workflow,
)
from fancy_flow.nodes.support import expr
from fancy_flow.nodes.support.deps import ExecutorDeps

PAUSE_PREFIX = "fancy-flow:pause:"
DEFAULT_SNAPSHOT_COUNT = 20
ROUTE_REASON = "The lab routes deterministically: the first declared route."


# ---------------------------------------------------------------- lab kinds --

CUSTOMERS = [
    {"id": 1, "name": "Ada Lovelace", "email": "ada@example.test", "tier": "pro"},
    {"id": 2, "name": "Grace Hopper", "email": "grace@example.test", "tier": "pro"},
    {"id": 3, "name": "Alan Turing", "email": "alan@example.test", "tier": "free"},
    {"id": 4, "name": "Katherine Johnson", "email": "katherine@example.test", "tier": "free"},
    {"id": 5, "name": "Margaret Hamilton", "email": None, "tier": "pro"},
]


def lab_fixture(ctx):
    name = str(ctx.option("fixture", "customers"))
    if name == "customers":
        rows = CUSTOMERS
    elif name == "orders":
        rows = [
            {
                "id": i,
                "customer_id": ((i - 1) % 5) + 1,
                "total_cents": 1000 * i,
                "status": "refunded" if i % 3 == 0 else "paid",
            }
            for i in range(1, 13)
        ]
    else:
        rows = []
    return {"rows": rows, "count": len(rows), "fixture": name}


def lab_assert(ctx):
    expression = str(ctx.option("expression", "") or "")
    expectation = str(ctx.option("expectation", "") or "")

    trimmed = expression.strip()
    if trimmed.startswith("{{") and trimmed.endswith("}}"):
        trimmed = trimmed[2:-2].strip()

    resolution = expr.try_resolve_path(trimmed, ctx.inputs)
    if not resolution.resolved:
        return Port.branch("fail", {
            "passed": False,
            "actual": None,
            "expectation": expectation,
            "value": ctx.input("in"),
            "broken": True,
            "reason": (
                f"Expression {expression} did not resolve against this node's inputs. That is a broken "
                "assertion, not a failed one — the path names nothing, so there was never a value to test."
            ),
        })

    passed = expr.truthy(resolution.value)
    return Port.branch("pass" if passed else "fail", {
        "passed": passed,
        "actual": expr.text(resolution.value),
        "expectation": expectation,
        "value": ctx.input("in"),
    })


def criteria_of(config):
    criteria = config.get("criteria", [])
    if isinstance(criteria, str):
        try:
            criteria = json.loads(criteria)
        except ValueError:
            criteria = []
    if not isinstance(criteria, list):
        return []
    return [c for c in criteria if isinstance(c, str) and c != ""]


def php_json(value) -> str:
    """`json_encode(sorted($value), JSON_UNESCAPED_SLASHES)`, byte for byte.

    `lab_score` hashes it, so a separator, a unicode escape or an empty map
    spelled differently from PHP would change every score.
    """
    if isinstance(value, dict):
        if not value:
            return "[]"
        keys = list(value.keys())
        if keys == [str(i) for i in range(len(keys))] or keys == list(range(len(keys))):
            return "[" + ",".join(php_json(value[k]) for k in keys) + "]"
        # Keys sorted, as LabScoreExecutor hashes them: engines disagree on map key order.
        return "{" + ",".join(json.dumps(str(k)) + ":" + php_json(value[k]) for k in sorted(value.keys(), key=str)) + "}"
    if isinstance(value, (list, tuple)):
        return "[" + ",".join(php_json(v) for v in value) + "]"
    return json.dumps(value, ensure_ascii=True)


def lab_score(ctx):
    criteria = criteria_of(ctx.config())
    subject = ctx.input("in")
    material = php_json(subject)

    scores = {}
    total = 0
    for name in criteria:
        score = int(hashlib.md5(f"{name}|{material}".encode("utf-8")).hexdigest()[:4], 16) % 11
        scores[name] = score
        total += score

    return {"total": total, "criteria": criteria, "scores": scores}


def snapshot_handles(ctx):
    """The handles this node's incoming edges deliver on, or None when none are known.

    Read from the EDGES, not the inputs: the engine also exposes a handle-less
    edge's value under the source node's id, and `$props` when the workflow
    declares inputs. Neither is a handle that reached the node.
    """
    graph = getattr(ctx, "graph", None)
    handles = []
    for edge in getattr(graph, "edges", None) or ():
        if edge.target == ctx.node.id:
            handle = edge.target_handle or "in"
            if handle not in handles:
                handles.append(handle)
    return handles or None


def snapshot_value(inputs, handles):
    """`in` alone stays unwrapped; any other delivered handle records every delivered handle."""
    inputs = dict(inputs or {})
    if handles is None:
        return inputs.get("in")
    delivered = {h: inputs[h] for h in handles if h in inputs}
    if set(delivered) <= {"in"}:
        return delivered.get("in")
    return delivered


def lab_snapshot(ctx):
    label = str(ctx.option("label", "snapshot"))
    ctx.emit(RunEvent.log("info", "snapshot: " + label, ctx.node.id, {"snapshot": label, "value": snapshot_value(ctx.inputs, snapshot_handles(ctx))}))
    return None


def lab_gate(ctx):
    question = str(ctx.option("question", "Approve?"))
    decision = ctx.option("__decision")
    if decision is None:
        ctx.pause_for_human("approval", {"question": question})
    approved = decision is True or decision == "approved"
    return Port.branch("approved" if approved else "denied", {"approved": approved, "question": question})


LAB_EXECUTORS = {
    "lab_fixture": lab_fixture,
    "lab_assert": lab_assert,
    "lab_score": lab_score,
    "lab_snapshot": lab_snapshot,
    "lab_gate": lab_gate,
}


def lab_kinds():
    """The kinds' RUN-relevant declarations: ports, pause, side effects.

    Their authoring surface (labels, config schema, output shapes) is served to
    the agent by the PHP lab on every lane, so only what the engine reads when
    it walks a graph is declared here.
    """
    return [
        NodeKind(name="lab_fixture", category="data", label="Lab Fixture",
                 config_schema=(ConfigField(type="select", key="fixture", label="Fixture", required=True),),
                 default_config={"fixture": "customers"}, side_effects="none"),
        NodeKind(name="lab_assert", category="logic", label="Lab Assert",
                 outputs=(PortDescriptor("pass"), PortDescriptor("fail")), side_effects="none"),
        NodeKind(name="lab_score", category="ai", label="Lab Score",
                 default_config={"criteria": ["accuracy"]}, side_effects="none"),
        NodeKind(name="lab_snapshot", category="output", label="Lab Snapshot",
                 side_effects="idempotent", output_shape=[]),
        NodeKind(name="lab_gate", category="human", label="Lab Gate",
                 outputs=(PortDescriptor("approved"), PortDescriptor("denied")),
                 pauses_for_human="approval", side_effects="none"),
    ]


# ------------------------------------------------------------ hermetic box --

class FirstRoute:
    def choose_route(self, request):
        if not request.routes:
            raise RuntimeError("llm_router has no routes to choose from.")
        return capabilities.LlmRouteChoice(port=request.routes[0].port, reason=ROUTE_REASON)


class StoredWorkflows:
    def __init__(self, workflows, registry):
        self._graphs = {name: import_workflow(schema, registry=registry).graph for name, schema in workflows.items()}

    def resolve(self, ref, version=None):
        return self._graphs.get(ref)


def registry_and_executors(workflows=None):
    registry = builtin.register(NodeKindRegistry(), with_structural=True)
    for kind in lab_kinds():
        registry.register(kind)

    executors = builtin.executors(ExecutorDeps())
    for name, executor in LAB_EXECUTORS.items():
        executors.bind(name, executor)

    capabilities.set_llm_client(FirstRoute())
    capabilities.set_workflow_resolver(StoredWorkflows(workflows or {}, registry))
    return registry, executors


# ----------------------------------------------------------------- the run --

def walked_past(registry, kind):
    """A layout or annotation kind has no executor by design: the engine skips it."""
    declared = registry.get(kind)
    return declared is not None and declared.category in ("layout", "annotation")


def is_snapshot(event):
    """The exact record `lab_snapshot` emits: info, `snapshot: <label>`, {snapshot, value}."""
    detail = event.detail
    return (
        event.type == "log"
        and event.level == "info"
        and isinstance(detail, dict)
        and isinstance(detail.get("snapshot"), str)
        and "value" in detail
        and event.message == "snapshot: " + detail["snapshot"]
    )


def snapshot_limit(request):
    limits = request.get("snapshotLimits") or {}
    count = limits.get("maxCount", DEFAULT_SNAPSHOT_COUNT)
    return max(0, int(count)) if isinstance(count, (int, float)) else DEFAULT_SNAPSHOT_COUNT


def snapshots_of(events, limit):
    """What the run's snapshots recorded, which `lab_snapshot` carries on its events, not its output."""
    found = [
        {"node": e.node_id, "label": e.detail["snapshot"], "value": e.detail["value"]}
        for e in events if is_snapshot(e)
    ]
    return found[:limit], max(0, len(found) - limit)


def run(request):
    registry, executors = registry_and_executors(request.get("workflows") or {})
    imported = import_workflow(request["schema"], registry=registry)

    unsupported = sorted({
        node.kind for node in imported.graph.nodes
        if node.kind is not None and not executors.has_kind(node.kind) and not walked_past(registry, node.kind)
    })
    if unsupported:
        return {"ok": False, "errors": [], "warnings": [], "paused": False, "paused_detail": None,
                "outputs": {}, "unsupported": unsupported, "snapshots": [], "snapshots_omitted": 0}

    result = FlowRunner(kinds=registry).run(
        imported.graph,
        executors,
        options=RunOptions(initial_inputs=request.get("initialInputs") or {}),
    )

    warnings = [str(e.message) for e in result.events if e.type == "log" and e.level == "warn"]
    paused = bool(result.error) and str(result.error).startswith(PAUSE_PREFIX)
    snapshots, omitted = snapshots_of(result.events, snapshot_limit(request))

    return {
        "ok": bool(result.ok),
        "errors": [] if (result.error is None or paused) else [str(result.error)],
        "warnings": warnings,
        "paused": paused,
        "paused_detail": json.loads(str(result.error)[len(PAUSE_PREFIX):]) if paused else None,
        "outputs": result.outputs,
        "unsupported": [],
        "snapshots": snapshots,
        "snapshots_omitted": omitted,
    }


def main(argv):
    op, *rest = argv
    if op == "version":
        result = {"name": "fancy-flow", "version": installed_version("fancy-flow"), "commit": installed_commit("fancy-flow")}
    elif op == "kinds":
        _, executors = registry_and_executors()
        index = builtin.kind_id_index()
        names = [*index.keys(), *LAB_EXECUTORS.keys()]
        result = sorted({name for name in names if executors.has_kind(name)})
    elif op == "run":
        with open(rest[0], encoding="utf-8") as handle:
            result = run(json.load(handle))
    else:
        print(f"unknown operation: {op}", file=sys.stderr)
        return 1

    # UTF-8 bytes: a piped stdout on Windows is cp1252 (see doc_writer.py).
    sys.stdout.buffer.write(json.dumps(result, ensure_ascii=False, default=str).encode("utf-8"))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main(sys.argv[1:]))
    except Exception:  # noqa: BLE001 - reported to the lane, never swallowed
        traceback.print_exc(file=sys.stderr)
        sys.exit(1)
