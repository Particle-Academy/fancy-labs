// The Flow lab's NODE lane: run an exported graph on @particle-academy/fancy-flow.
//
//     node lanes/node/flow-runner.mjs version
//     node lanes/node/flow-runner.mjs kinds
//     node lanes/node/flow-runner.mjs run <request.json>
//
// `run` reads {"schema", "initialInputs", "workflows", "snapshotLimits"} and prints
// {"ok", "errors", "warnings", "paused", "paused_detail", "outputs", "unsupported",
// "snapshots", "snapshots_omitted"}. `snapshots` is what each `lab_snapshot`
// recorded, as {"node", "label", "value"} in run order, up to
// `snapshotLimits.maxCount` (default 20) with the rest counted as omitted; the
// size bound is applied by the PHP side, once for every engine.
// `kinds` prints every kind id this engine has an executor for, the lab's included.
//
// The same contract as lanes/python/flow_runner.py and lanes/rust; the PHP side
// is App\Lab\Lanes\ProcessFlowRuntime. The lab's five kinds are ported below
// from app/Flow/Nodes, and the box matches LabFlowServiceProvider where the Node
// engine has a seam for it: the first-declared-route router and the stored
// workflows the request carries for `subflow`.
//
// The Node engine ships executors for the structural and logic kinds only; a
// Node host supplies `api_request`, `llm_call`, `wait` and the rest. This lane
// does NOT write those for it. A graph using one is answered as `unsupported`
// and the lab reports that as a fact about the engine, not a failure of the
// graph — a lab-authored executor would make this lane agree with PHP about
// code the engine does not contain.

import { createHash } from "node:crypto";
import { readFileSync } from "node:fs";

import {
  getNodeKind,
  kindIds,
  listNodeKinds,
  pauseForHuman,
  PAUSE_PREFIX,
  registerNodeKind,
  runFlow,
  text,
  truthy,
  tryResolvePath,
} from "@particle-academy/fancy-flow/engine";
import { registerLlmClient, registerWorkflowResolver } from "@particle-academy/fancy-flow/registry";
import { importWorkflow } from "@particle-academy/fancy-flow/schema";
import { installedCommit, installedManifest } from "./installed-commit.mjs";
import { measureFlowExecution } from "./flow-coverage.mjs";

const ROUTE_REASON = "The lab routes deterministically: the first declared route.";

// ---------------------------------------------------------------- lab kinds --

const option = (ctx, key, fallback) => {
  const value = ctx.node.data?.config?.[key];
  // PHP `??`: null means absent.
  return value === undefined || value === null ? fallback : value;
};

const input = (ctx, port) => {
  const value = ctx.inputs?.[port];
  return value === undefined ? null : value;
};

const CUSTOMERS = [
  { id: 1, name: "Ada Lovelace", email: "ada@example.test", tier: "pro" },
  { id: 2, name: "Grace Hopper", email: "grace@example.test", tier: "pro" },
  { id: 3, name: "Alan Turing", email: "alan@example.test", tier: "free" },
  { id: 4, name: "Katherine Johnson", email: "katherine@example.test", tier: "free" },
  { id: 5, name: "Margaret Hamilton", email: null, tier: "pro" },
];

function labFixture(ctx) {
  const name = String(option(ctx, "fixture", "customers"));
  let rows = [];
  if (name === "customers") {
    rows = CUSTOMERS;
  } else if (name === "orders") {
    for (let i = 1; i <= 12; i++) {
      rows.push({ id: i, customer_id: ((i - 1) % 5) + 1, total_cents: 1000 * i, status: i % 3 === 0 ? "refunded" : "paid" });
    }
  }
  return { rows, count: rows.length, fixture: name };
}

function labAssert(ctx) {
  const expression = String(option(ctx, "expression", ""));
  const expectation = String(option(ctx, "expectation", ""));

  let trimmed = expression.trim();
  if (trimmed.startsWith("{{") && trimmed.endsWith("}}")) {
    trimmed = trimmed.slice(2, -2).trim();
  }

  const resolution = tryResolvePath(trimmed, ctx.inputs);
  if (!resolution.resolved) {
    return {
      branch: "fail",
      value: {
        passed: false,
        actual: null,
        expectation,
        value: ctx.inputs.in ?? null,
        broken: true,
        reason: `Expression ${expression} did not resolve against this node's inputs. That is a broken assertion, not a failed one — the path names nothing, so there was never a value to test.`,
      },
    };
  }

  const passed = truthy(resolution.value);
  return { branch: passed ? "pass" : "fail", value: { passed, actual: text(resolution.value), expectation, value: ctx.inputs.in ?? null } };
}

function criteriaOf(config) {
  let criteria = config?.criteria ?? [];
  if (typeof criteria === "string") {
    try {
      criteria = JSON.parse(criteria);
    } catch {
      criteria = [];
    }
  }
  return Array.isArray(criteria) ? criteria.filter((c) => typeof c === "string" && c !== "") : [];
}

// `json_encode(sorted($value), JSON_UNESCAPED_SLASHES)`, byte for byte: `lab_score`
// hashes it, so an empty map or a unicode escape spelled differently from PHP
// would change every score.
function phpString(value) {
  return JSON.stringify(value).replace(/[\u0080-\uffff]/g, (c) => "\\u" + c.charCodeAt(0).toString(16).padStart(4, "0"));
}

function phpJson(value) {
  if (value === null || value === undefined) return "null";
  if (Array.isArray(value)) return "[" + value.map(phpJson).join(",") + "]";
  if (typeof value === "object") {
    const keys = Object.keys(value);
    if (keys.length === 0) return "[]";
    if (keys.every((k, i) => k === String(i))) return "[" + keys.map((k) => phpJson(value[k])).join(",") + "]";
    // Keys sorted, as LabScoreExecutor hashes them: engines disagree on map key order.
    return "{" + [...keys].sort().map((k) => phpString(k) + ":" + phpJson(value[k])).join(",") + "}";
  }
  if (typeof value === "string") return phpString(value);
  return JSON.stringify(value);
}

function labScore(ctx) {
  const criteria = criteriaOf(ctx.node.data?.config ?? {});
  const material = phpJson(input(ctx, "in"));
  const scores = {};
  let total = 0;
  for (const name of criteria) {
    const score = parseInt(createHash("md5").update(`${name}|${material}`, "utf8").digest("hex").slice(0, 4), 16) % 11;
    scores[name] = score;
    total += score;
  }
  return { total, criteria, scores };
}

// The handles this node's incoming edges deliver on, or null when none are
// known. Read from the EDGES, not the inputs: the engine also exposes a
// handle-less edge's value under the source node's id, and `$props` when the
// workflow declares inputs. Neither is a handle that reached the node.
function snapshotHandles(ctx) {
  const handles = [];
  for (const edge of ctx.graph?.edges ?? []) {
    if (edge.target !== ctx.node.id) continue;
    const handle = edge.targetHandle ?? "in";
    if (!handles.includes(handle)) handles.push(handle);
  }
  return handles.length > 0 ? handles : null;
}

// `in` alone stays unwrapped; any other delivered handle records every delivered handle.
function snapshotValue(inputs, handles) {
  const all = inputs ?? {};
  if (handles === null) return all.in === undefined ? null : all.in;
  const delivered = {};
  for (const handle of handles) {
    if (all[handle] !== undefined) delivered[handle] = all[handle];
  }
  const keys = Object.keys(delivered);
  if (keys.every((key) => key === "in")) return delivered.in ?? null;
  return delivered;
}

function labSnapshot(ctx) {
  const label = String(option(ctx, "label", "snapshot"));
  ctx.emit({ type: "log", nodeId: ctx.node.id, level: "info", message: `snapshot: ${label}`, detail: { snapshot: label, value: snapshotValue(ctx.inputs, snapshotHandles(ctx)) } });
  return null;
}

function labGate(ctx) {
  const question = String(option(ctx, "question", "Approve?"));
  const decision = option(ctx, "__decision", null);
  if (decision === null) {
    pauseForHuman(ctx, "approval", { question });
  }
  const approved = decision === true || decision === "approved";
  return { branch: approved ? "approved" : "denied", value: { approved, question } };
}

const LAB_EXECUTORS = {
  lab_fixture: labFixture,
  lab_assert: labAssert,
  lab_score: labScore,
  lab_snapshot: labSnapshot,
  lab_gate: labGate,
};

// The run-relevant declarations only — ports, pause, side effects. The authoring
// surface is served to the agent by the PHP lab on every lane.
function registerLabKinds() {
  registerNodeKind({ name: "lab_fixture", category: "data", label: "Lab Fixture", sideEffects: "none" });
  registerNodeKind({ name: "lab_assert", category: "logic", label: "Lab Assert", outputs: [{ id: "pass" }, { id: "fail" }], sideEffects: "none" });
  registerNodeKind({ name: "lab_score", category: "ai", label: "Lab Score", sideEffects: "none" });
  registerNodeKind({ name: "lab_snapshot", category: "output", label: "Lab Snapshot", sideEffects: "idempotent", outputShape: [] });
  registerNodeKind({ name: "lab_gate", category: "human", label: "Lab Gate", outputs: [{ id: "approved" }, { id: "denied" }], pausesForHuman: "approval", sideEffects: "none" });
}

// ------------------------------------------------------------ hermetic box --

function installBox(workflows) {
  registerLabKinds();

  registerLlmClient({
    chooseRoute(request) {
      if (!request.routes?.length) throw new Error("llm_router has no routes to choose from.");
      return { port: request.routes[0].port, reason: ROUTE_REASON };
    },
  });

  const graphs = {};
  for (const [name, schema] of Object.entries(workflows ?? {})) {
    graphs[name] = importWorkflow(schema).graph;
  }
  registerWorkflowResolver((ref) => graphs[ref] ?? null);
}

const WALKED_PAST = new Set(["layout", "annotation"]);
const DEFAULT_SNAPSHOT_COUNT = 20;

// The exact record `lab_snapshot` emits: info, `snapshot: <label>`, {snapshot, value}.
function isSnapshot(event) {
  const detail = event.detail;
  return (
    event.type === "log" &&
    event.level === "info" &&
    detail !== null &&
    typeof detail === "object" &&
    !Array.isArray(detail) &&
    typeof detail.snapshot === "string" &&
    Object.hasOwn(detail, "value") &&
    event.message === `snapshot: ${detail.snapshot}`
  );
}

function snapshotLimit(request) {
  const count = request.snapshotLimits?.maxCount;
  return typeof count === "number" && Number.isFinite(count) ? Math.max(0, Math.trunc(count)) : DEFAULT_SNAPSHOT_COUNT;
}

function kindOf(node) {
  return node.type || node.data?.kind || null;
}

function hasExecutor(kind) {
  if (LAB_EXECUTORS[kind]) return true;
  const definition = getNodeKind(kind);
  return Boolean(definition?.executor);
}

// ----------------------------------------------------------------- the run --

async function run(request) {
  installBox(request.workflows);
  const imported = importWorkflow(request.schema);

  const unsupported = [
    ...new Set(
      imported.graph.nodes
        .map(kindOf)
        .filter((kind) => kind !== null && !hasExecutor(kind) && !WALKED_PAST.has(getNodeKind(kind)?.category))
        // Bare, as the lab names kinds: import canonicalises to `@particle-academy/…`.
        .map((kind) => kind.replace(/^@[^/]+\//, "")),
    ),
  ].sort();

  if (unsupported.length > 0) {
    return { ok: false, errors: [], warnings: [], paused: false, paused_detail: null, outputs: {}, unsupported, snapshots: [], snapshots_omitted: 0 };
  }

  const warnings = [];
  // What `lab_snapshot` recorded rides its events, not its output.
  const limit = snapshotLimit(request);
  const snapshots = [];
  let omitted = 0;
  const execute = () => runFlow(
    imported.graph,
    LAB_EXECUTORS,
    (event) => {
      if (event.type === "log" && event.level === "warn") warnings.push(String(event.message));
      if (isSnapshot(event)) {
        if (snapshots.length < limit) {
          snapshots.push({ node: event.nodeId ?? null, label: event.detail.snapshot, value: event.detail.value ?? null });
        } else {
          omitted++;
        }
      }
    },
    { initialInputs: request.initialInputs ?? {} },
  );
  const base = process.argv.find(arg => arg.startsWith('--flabs-npm-base='))?.slice('--flabs-npm-base='.length);
  const captured = process.argv.includes('--flabs-measure-flow')
    ? await measureFlowExecution(execute, base)
    : {value: await execute()};
  const result = captured.value;

  const error = result.error ?? null;
  const paused = typeof error === "string" && error.startsWith(PAUSE_PREFIX);

  return {
    ok: Boolean(result.ok),
    errors: error === null || paused ? [] : [String(error)],
    warnings,
    paused,
    paused_detail: paused ? JSON.parse(error.slice(PAUSE_PREFIX.length)) : null,
    outputs: result.outputs ?? {},
    unsupported: [],
    snapshots,
    snapshots_omitted: omitted,
    ...(captured.measurement ? {flow_measurement: captured.measurement} : {}),
    ...(captured.measurement_error ? {flow_measurement_error: captured.measurement_error} : {}),
  };
}

async function main([op, ...rest]) {
  let result;

  if (op === "version") {
    // Read off disk: the package's `exports` do not publish its package.json.
    const pkg = installedManifest('@particle-academy/fancy-flow');
    result = { name: pkg.name, version: pkg.version, commit: installedCommit(pkg.name), loaded_file: import.meta.resolve('@particle-academy/fancy-flow/engine') };
  } else if (op === "kinds") {
    registerLabKinds();
    const ids = new Set(Object.keys(LAB_EXECUTORS));
    for (const definition of listNodeKinds()) {
      if (definition.executor) for (const id of kindIds(definition)) ids.add(id);
    }
    result = [...ids].sort();
  } else if (op === "run") {
    result = await run(JSON.parse(readFileSync(rest[0], "utf8")));
  } else {
    process.stderr.write(`unknown operation: ${op}\n`);
    process.exit(1);
  }

  process.stdout.write(JSON.stringify(result));
}

main(process.argv.slice(2)).catch((error) => {
  process.stderr.write(String(error?.stack ?? error) + "\n");
  process.exit(1);
});
