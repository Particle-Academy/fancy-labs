//! The Flow lab's RUST lane: run an exported graph on fancy-flow-rs.
//!
//! ```text
//! flabs-flow-lane version
//! flabs-flow-lane kinds
//! flabs-flow-lane run <request.json>
//! ```
//!
//! `run` reads `{"schema", "initialInputs", "workflows", "snapshotLimits"}` and prints
//! `{"ok", "errors", "warnings", "paused", "paused_detail", "outputs", "unsupported",
//! "snapshots", "snapshots_omitted", "engine_identity"}`. The identity names this
//! runtime and the crate version and commit baked in from Cargo.lock.
//! `snapshots` is what each `lab_snapshot`
//! recorded, as `{"node", "label", "value"}` in run order, up to
//! `snapshotLimits.maxCount` (default 20) with the rest counted as omitted; the
//! size bound is applied by the PHP side, once for every engine.
//! `kinds` prints every kind id this engine has an executor for, the lab's included.
//!
//! The same contract as lanes/node/flow-runner.mjs and lanes/python/flow_runner.py;
//! the PHP side is App\Lab\Lanes\ProcessFlowRuntime. The lab's five kinds are
//! ported below from app/Flow/Nodes. The box matches LabFlowServiceProvider where
//! this engine has a seam for it: the echo HTTP client (its default) and the
//! stored workflows the request carries for `subflow`. The injected router
//! chooses the first declared route with the same offline explanation as the
//! other lanes. No model or provider is called.

mod md5;

use std::collections::BTreeSet;
use std::rc::Rc;

use fancy_flow::capabilities::{LlmClient, LlmRouteChoice, LlmRouteRequest, StaticWorkflowResolver};
use fancy_flow::nodes::structural::Subflow;
use fancy_flow::nodes::support::expr;
use fancy_flow::nodes::support::ExecutorDeps;
use fancy_flow::registry::builtin;
use fancy_flow::runtime::{ExecutionContext, LogLevel, Port, RunEvent};
use fancy_flow::{
    executor, import_workflow, ExecutorRegistry, FlowRunner, NodeKind, NodeKindRegistry,
    PortDescriptor, RunAborted, RunOptions,
};
use fancy_json::{Map, Value};

const PAUSE_PREFIX: &str = "fancy-flow:pause:";
const DEFAULT_SNAPSHOT_COUNT: u64 = 20;
const ENGINE: &str = "fancy-flow";
// The version and commit the lane is BUILT against, from Cargo.lock (build.rs).
// This was a typed constant, "0.1.0+96cec8c", while Cargo.toml pinned 8f24773:
// eight commits apart. fancy-flow-rs has no release tag, so the crate version
// alone would not say which code ran; the commit is reported as `commit`.
const ENGINE_VERSION: &str = env!("FANCY_FLOW_VERSION");
const ENGINE_COMMIT: &str = env!("FANCY_FLOW_COMMIT");

// ------------------------------------------------------------------ lab kinds --

fn option<'a>(ctx: &'a ExecutionContext<'_>, key: &str) -> Option<&'a Value> {
    ctx.option(key)
}

fn obj(pairs: Vec<(&str, Value)>) -> Value {
    let mut map = Map::new();
    for (key, value) in pairs {
        map.insert(key, value);
    }
    Value::Object(map)
}

fn customer(id: u64, name: &str, email: Option<&str>, tier: &str) -> Value {
    obj(vec![
        ("id", Value::from(id)),
        ("name", Value::from(name)),
        ("email", email.map_or(Value::Null, Value::from)),
        ("tier", Value::from(tier)),
    ])
}

fn lab_fixture(ctx: &mut ExecutionContext<'_>) -> Result<Value, RunAborted> {
    let name = ctx.option_string("fixture", "customers");
    let rows: Vec<Value> = match name.as_str() {
        "customers" => vec![
            customer(1, "Ada Lovelace", Some("ada@example.test"), "pro"),
            customer(2, "Grace Hopper", Some("grace@example.test"), "pro"),
            customer(3, "Alan Turing", Some("alan@example.test"), "free"),
            customer(4, "Katherine Johnson", Some("katherine@example.test"), "free"),
            customer(5, "Margaret Hamilton", None, "pro"),
        ],
        "orders" => (1..=12u64)
            .map(|i| {
                obj(vec![
                    ("id", Value::from(i)),
                    ("customer_id", Value::from(((i - 1) % 5) + 1)),
                    ("total_cents", Value::from(1000 * i)),
                    ("status", Value::from(if i % 3 == 0 { "refunded" } else { "paid" })),
                ])
            })
            .collect(),
        _ => vec![],
    };
    let count = rows.len() as u64;

    Ok(obj(vec![
        ("rows", Value::Array(rows)),
        ("count", Value::from(count)),
        ("fixture", Value::from(name.as_str())),
    ]))
}

fn lab_assert(ctx: &mut ExecutionContext<'_>) -> Result<Value, RunAborted> {
    let expression = ctx.option_string("expression", "");
    let expectation = ctx.option_string("expectation", "");

    let mut trimmed = expression.trim();
    if trimmed.starts_with("{{") && trimmed.ends_with("}}") && trimmed.len() >= 4 {
        trimmed = trimmed[2..trimmed.len() - 2].trim();
    }

    let inputs = Value::Object(ctx.inputs().clone());

    let Some(value) = expr::resolve_path(trimmed, &inputs) else {
        return Ok(Port::branch(
            "fail",
            obj(vec![
                ("passed", Value::Bool(false)),
                ("actual", Value::Null),
                ("expectation", Value::from(expectation.as_str())),
                ("value", ctx.input("in").cloned().unwrap_or(Value::Null)),
                ("broken", Value::Bool(true)),
                (
                    "reason",
                    Value::from(
                        format!(
                            "Expression {expression} did not resolve against this node's inputs. That is a broken assertion, not a failed one \u{2014} the path names nothing, so there was never a value to test."
                        )
                        .as_str(),
                    ),
                ),
            ]),
        ));
    };

    let passed = expr::truthy(&value);
    Ok(Port::branch(
        if passed { "pass" } else { "fail" },
        obj(vec![
            ("passed", Value::Bool(passed)),
            ("actual", Value::from(expr::text(Some(&value)).as_str())),
            ("expectation", Value::from(expectation.as_str())),
            ("value", ctx.input("in").cloned().unwrap_or(Value::Null)),
        ]),
    ))
}

fn criteria_of(config: &Map) -> Vec<String> {
    let parsed;
    let criteria = match config.get("criteria") {
        Some(Value::String(raw)) => {
            parsed = fancy_json::parse(raw).unwrap_or(Value::Null);
            &parsed
        }
        Some(value) => value,
        None => return vec![],
    };

    criteria
        .as_array()
        .map(|items| {
            items
                .iter()
                .filter_map(Value::as_str)
                .filter(|s| !s.is_empty())
                .map(ToString::to_string)
                .collect()
        })
        .unwrap_or_default()
}

/// `json_encode(sorted($value), JSON_UNESCAPED_SLASHES)`, byte for byte: `lab_score`
/// hashes it, so a separator, an escape or an empty map spelled differently
/// from PHP would change every score.
fn php_json(value: &Value, out: &mut String) {
    match value {
        Value::Null => out.push_str("null"),
        Value::Bool(b) => out.push_str(if *b { "true" } else { "false" }),
        Value::Number(n) => out.push_str(&fancy_json::to_string(&Value::Number(*n))),
        Value::String(s) => php_string(s, out),
        Value::Array(items) => {
            out.push('[');
            for (i, item) in items.iter().enumerate() {
                if i > 0 {
                    out.push(',');
                }
                php_json(item, out);
            }
            out.push(']');
        }
        Value::Object(map) => {
            let mut entries: Vec<(&str, &Value)> = map.iter().collect();
            let is_list = entries.iter().enumerate().all(|(i, (k, _))| *k == i.to_string());
            if entries.is_empty() || is_list {
                out.push('[');
                for (i, (_, item)) in entries.iter().enumerate() {
                    if i > 0 {
                        out.push(',');
                    }
                    php_json(item, out);
                }
                out.push(']');
            } else {
                // Keys sorted, as LabScoreExecutor hashes them: engines disagree
                // on map key order.
                entries.sort_by(|a, b| a.0.cmp(b.0));
                out.push('{');
                for (i, (key, item)) in entries.iter().enumerate() {
                    if i > 0 {
                        out.push(',');
                    }
                    php_string(key, out);
                    out.push(':');
                    php_json(item, out);
                }
                out.push('}');
            }
        }
    }
}

fn php_string(s: &str, out: &mut String) {
    out.push('"');
    for c in s.chars() {
        match c {
            '"' => out.push_str("\\\""),
            '\\' => out.push_str("\\\\"),
            '\u{08}' => out.push_str("\\b"),
            '\u{0C}' => out.push_str("\\f"),
            '\n' => out.push_str("\\n"),
            '\r' => out.push_str("\\r"),
            '\t' => out.push_str("\\t"),
            c if (c as u32) < 0x20 || (c as u32) > 0x7f => {
                let mut units = [0u16; 2];
                for unit in c.encode_utf16(&mut units) {
                    out.push_str(&format!("\\u{unit:04x}"));
                }
            }
            c => out.push(c),
        }
    }
    out.push('"');
}

fn lab_score(ctx: &mut ExecutionContext<'_>) -> Result<Value, RunAborted> {
    let criteria = criteria_of(ctx.config());
    let mut material = String::new();
    php_json(ctx.input("in").unwrap_or(&Value::Null), &mut material);

    let mut scores = Map::new();
    let mut total: u64 = 0;
    for name in &criteria {
        let digest = md5::hex(format!("{name}|{material}").as_bytes());
        let score = u64::from_str_radix(&digest[..4], 16).unwrap_or(0) % 11;
        scores.insert(name.as_str(), Value::from(score));
        total += score;
    }

    Ok(obj(vec![
        ("total", Value::from(total)),
        (
            "criteria",
            Value::Array(criteria.iter().map(|c| Value::from(c.as_str())).collect()),
        ),
        ("scores", Value::Object(scores)),
    ]))
}

/// The handles this node's incoming edges deliver on, or `None` when none are
/// known. Read from the EDGES, not the inputs: an engine may also expose a
/// handle-less edge's value under the source node's id, and `$props` when the
/// workflow declares inputs. Neither is a handle that reached the node.
fn snapshot_handles(ctx: &ExecutionContext<'_>) -> Option<Vec<String>> {
    let graph = ctx.graph()?;
    let node_id = &ctx.node().id;
    let mut handles: Vec<String> = Vec::new();
    for edge in graph.edges.iter().filter(|edge| &edge.target == node_id) {
        let handle = edge.target_handle.clone().unwrap_or_else(|| "in".to_string());
        if !handles.contains(&handle) {
            handles.push(handle);
        }
    }
    if handles.is_empty() { None } else { Some(handles) }
}

/// `in` alone stays unwrapped; any other delivered handle records every delivered handle.
fn snapshot_value(inputs: &Map, handles: Option<&[String]>) -> Value {
    let Some(handles) = handles else {
        return inputs.get("in").cloned().unwrap_or(Value::Null);
    };
    let mut delivered = Map::new();
    for handle in handles {
        if let Some(value) = inputs.get(handle) {
            delivered.insert(handle.as_str(), value.clone());
        }
    }
    if delivered.keys().all(|key| key == "in") {
        return delivered.get("in").cloned().unwrap_or(Value::Null);
    }
    Value::Object(delivered)
}

fn lab_snapshot(ctx: &mut ExecutionContext<'_>) -> Result<Value, RunAborted> {
    let label = ctx.option_string("label", "snapshot");
    let handles = snapshot_handles(ctx);
    let node_id = ctx.node().id.clone();
    let mut event = RunEvent::log(LogLevel::Info, &format!("snapshot: {label}"), Some(&node_id));
    event.detail = Some(obj(vec![
        ("snapshot", Value::from(label.as_str())),
        ("value", snapshot_value(ctx.inputs(), handles.as_deref())),
    ]));
    ctx.emit(event);
    Ok(Value::Null)
}

fn lab_gate(ctx: &mut ExecutionContext<'_>) -> Result<Value, RunAborted> {
    let question = ctx.option_string("question", "Approve?");
    let decision = option(ctx, "__decision").cloned();

    let Some(decision) = decision else {
        return Err(ctx.pause_for_human(
            "approval",
            Some(obj(vec![("question", Value::from(question.as_str()))])),
        ));
    };

    let approved = decision == Value::Bool(true) || decision.as_str() == Some("approved");
    Ok(Port::branch(
        if approved { "approved" } else { "denied" },
        obj(vec![
            ("approved", Value::Bool(approved)),
            ("question", Value::from(question.as_str())),
        ]),
    ))
}

const LAB_KINDS: [&str; 5] = ["lab_fixture", "lab_assert", "lab_score", "lab_snapshot", "lab_gate"];

fn register_lab_kinds(kinds: &mut NodeKindRegistry) {
    // The run-relevant declarations only — ports, pause, side effects. The
    // authoring surface is served to the agent by the PHP lab on every lane.
    kinds.register(NodeKind::new("lab_fixture", "data", "Lab Fixture").side_effects("none"));
    kinds.register(
        NodeKind::new("lab_assert", "logic", "Lab Assert")
            .outputs(vec![PortDescriptor::new("pass"), PortDescriptor::new("fail")])
            .side_effects("none"),
    );
    kinds.register(NodeKind::new("lab_score", "ai", "Lab Score").side_effects("none"));
    kinds.register(
        NodeKind::new("lab_snapshot", "output", "Lab Snapshot")
            .side_effects("idempotent")
            .output_shape(vec![]),
    );
    kinds.register(
        NodeKind::new("lab_gate", "human", "Lab Gate")
            .outputs(vec![PortDescriptor::new("approved"), PortDescriptor::new("denied")])
            .pauses_for("approval")
            .side_effects("none"),
    );
}

// --------------------------------------------------------------- hermetic box --

struct FirstRoute;

impl LlmClient for FirstRoute {
    fn choose(&self, request: &LlmRouteRequest) -> Option<LlmRouteChoice> {
        request.routes.first().map(|route| LlmRouteChoice {
            port: route.port.clone(),
            reason: "The lab routes deterministically: the first declared route.".to_string(),
        })
    }
}

fn registry() -> NodeKindRegistry {
    let mut kinds = NodeKindRegistry::new();
    builtin::register(&mut kinds, true);
    register_lab_kinds(&mut kinds);
    kinds
}

fn executors(kinds: &NodeKindRegistry, workflows: Option<&Map>) -> ExecutorRegistry {
    let deps = Rc::new(ExecutorDeps { router: Rc::new(FirstRoute), ..ExecutorDeps::default() });
    let mut registry = builtin::executors(&deps);

    let mut resolver = StaticWorkflowResolver::new();
    if let Some(workflows) = workflows {
        for (name, schema) in workflows.iter() {
            resolver = resolver.with(name, import_workflow(schema, false, kinds).graph);
        }
    }
    registry.bind(
        "subflow",
        Rc::new(Subflow::new(Rc::clone(&deps), Some(Rc::new(resolver)))),
    );

    registry
        .bind("lab_fixture", executor(lab_fixture))
        .bind("lab_assert", executor(lab_assert))
        .bind("lab_score", executor(lab_score))
        .bind("lab_snapshot", executor(lab_snapshot))
        .bind("lab_gate", executor(lab_gate));

    registry
}

/// A kind id as the lab names it: `@particle-academy/wait` is `wait`.
fn bare(kind: &str) -> String {
    match kind.strip_prefix('@').and_then(|rest| rest.split_once('/')) {
        Some((_, name)) => name.to_string(),
        None => kind.to_string(),
    }
}

fn walked_past(kinds: &NodeKindRegistry, kind: &str) -> bool {
    kinds
        .get(kind)
        .is_some_and(|k| k.category == "layout" || k.category == "annotation")
}

// ------------------------------------------------------------------- the run --

fn strings(items: Vec<String>) -> Value {
    Value::Array(items.into_iter().map(|s| Value::from(s.as_str())).collect())
}

/// The exact record `lab_snapshot` emits: info, `snapshot: <label>`, `{snapshot, value}`.
fn snapshot_of(event: &RunEvent) -> Option<Value> {
    if event.kind != "log" || event.level.map(LogLevel::as_str) != Some("info") {
        return None;
    }
    let detail = event.detail.as_ref()?.as_object()?;
    let label = detail.get("snapshot")?.as_str()?;
    if !detail.contains_key("value") || event.message.as_deref() != Some(format!("snapshot: {label}").as_str()) {
        return None;
    }
    Some(obj(vec![
        ("node", event.node_id.as_deref().map_or(Value::Null, Value::from)),
        ("label", Value::from(label)),
        ("value", detail.get("value").cloned().unwrap_or(Value::Null)),
    ]))
}

fn snapshot_limit(request: &Value) -> usize {
    let count = request
        .get("snapshotLimits")
        .and_then(|limits| limits.get("maxCount"))
        .and_then(Value::as_f64)
        .map_or(DEFAULT_SNAPSHOT_COUNT, |n| if n > 0.0 { n as u64 } else { 0 });
    usize::try_from(count).unwrap_or(usize::MAX)
}

fn run(request: &Value) -> Result<Value, String> {
    let kinds = registry();
    let executors = executors(&kinds, request.get("workflows").and_then(Value::as_object));
    let schema = request.get("schema").ok_or("the request has no schema")?;
    let imported = import_workflow(schema, false, &kinds);

    let unsupported: BTreeSet<String> = imported
        .graph
        .nodes
        .iter()
        .filter_map(|node| node.kind.clone())
        .filter(|kind| !executors.has_kind(kind) && !walked_past(&kinds, kind))
        .map(|kind| bare(&kind))
        .collect();

    let mut answer = Map::new();
    answer.insert("engine_identity", obj(vec![
        ("runtime", Value::from("rust")),
        ("name", Value::from(ENGINE)),
        ("version", Value::from(ENGINE_VERSION)),
        ("commit", Value::from(ENGINE_COMMIT)),
    ]));

    if !unsupported.is_empty() {
        answer.insert("ok", Value::Bool(false));
        answer.insert("errors", Value::Array(vec![]));
        answer.insert("warnings", Value::Array(vec![]));
        answer.insert("paused", Value::Bool(false));
        answer.insert("paused_detail", Value::Null);
        answer.insert("outputs", Value::Object(Map::new()));
        answer.insert("unsupported", strings(unsupported.into_iter().collect()));
        answer.insert("snapshots", Value::Array(vec![]));
        answer.insert("snapshots_omitted", Value::from(0u64));
        return Ok(Value::Object(answer));
    }

    let mut options = RunOptions::new();
    if let Some(seeds) = request.get("initialInputs").and_then(Value::as_object) {
        for (node_id, seeded) in seeds.iter() {
            options
                .initial_inputs
                .insert(node_id.to_string(), seeded.as_object().cloned().unwrap_or_default());
        }
    }

    let result = FlowRunner::with_kinds(&kinds)
        .run(&imported.graph, &executors, &options)
        .map_err(|aborted| aborted.reason)?;

    let warnings: Vec<String> = result
        .events
        .iter()
        .filter(|e| e.kind == "log" && e.level.map(LogLevel::as_str) == Some("warn"))
        .map(|e| e.message.clone().unwrap_or_default())
        .collect();

    // What `lab_snapshot` recorded rides its events, not its output.
    let found: Vec<Value> = result.events.iter().filter_map(snapshot_of).collect();
    let limit = snapshot_limit(request);
    let omitted = found.len().saturating_sub(limit);
    let snapshots: Vec<Value> = found.into_iter().take(limit).collect();

    let error = result.error.clone();
    let paused = error.as_deref().is_some_and(|e| e.starts_with(PAUSE_PREFIX));

    let mut outputs = Map::new();
    for (node_id, value) in &result.outputs {
        outputs.insert(node_id.as_str(), value.clone());
    }

    answer.insert("ok", Value::Bool(result.ok));
    answer.insert(
        "errors",
        match (&error, paused) {
            (Some(e), false) => strings(vec![e.clone()]),
            _ => Value::Array(vec![]),
        },
    );
    answer.insert("warnings", strings(warnings));
    answer.insert("paused", Value::Bool(paused));
    answer.insert(
        "paused_detail",
        if paused {
            fancy_json::parse(&error.unwrap_or_default()[PAUSE_PREFIX.len()..]).unwrap_or(Value::Null)
        } else {
            Value::Null
        },
    );
    answer.insert("outputs", Value::Object(outputs));
    answer.insert("unsupported", Value::Array(vec![]));
    answer.insert("snapshots", Value::Array(snapshots));
    answer.insert("snapshots_omitted", Value::from(u64::try_from(omitted).unwrap_or(u64::MAX)));

    Ok(Value::Object(answer))
}

fn main() {
    let args: Vec<String> = std::env::args().skip(1).collect();

    let answer: Result<Value, String> = match args.first().map(String::as_str) {
        Some("version") => Ok(obj(vec![
            ("name", Value::from(ENGINE)),
            ("version", Value::from(ENGINE_VERSION)),
            ("commit", Value::from(ENGINE_COMMIT)),
        ])),
        Some("kinds") => {
            let kinds = registry();
            let executors = executors(&kinds, None);
            let mut ids: BTreeSet<String> = LAB_KINDS.iter().map(ToString::to_string).collect();
            for kind in kinds.all() {
                if executors.has_kind(&kind.name) {
                    ids.insert(bare(&kind.name));
                }
            }
            Ok(strings(ids.into_iter().collect()))
        }
        Some("run") => args
            .get(1)
            .ok_or_else(|| "run needs a request file".to_string())
            .and_then(|path| std::fs::read_to_string(path).map_err(|e| e.to_string()))
            .and_then(|text| fancy_json::parse(&text).map_err(|e| format!("{e:?}")))
            .and_then(|request| run(&request)),
        other => Err(format!("unknown operation: {other:?}")),
    };

    let answer = answer.and_then(|mut value| {
        if args.first().map(String::as_str) == Some("run") && !env!("FLABS_JSON_COMMIT").is_empty() {
            // The request parser already ran. Exercise the selected writer and
            // parse its output before recording the driver's direct API calls.
            let encoded = fancy_json::to_string(&value);
            fancy_json::parse(&encoded).map_err(|error| format!("The selected JSON writer did not produce JSON: {error:?}"))?;
            let identity = value.as_object_mut()
                .and_then(|object| object.get_mut("engine_identity"))
                .and_then(Value::as_object_mut)
                .ok_or_else(|| "The Rust execution has no engine identity".to_string())?;
            identity.insert("json", obj(vec![
                ("schema", Value::from("rust-json-execution.v1")),
                ("name", Value::from("fancy-json")),
                ("version", Value::from(env!("FLABS_JSON_VERSION"))),
                ("commit", Value::from(env!("FLABS_JSON_COMMIT"))),
                ("source_sha256", Value::from(env!("FLABS_JSON_SOURCE_SHA256"))),
                ("host_key", Value::from(env!("FLABS_JSON_HOST_KEY"))),
                ("calls", obj(vec![("parse", Value::from(2u64)), ("serialize", Value::from(1u64))])),
            ]));
        }
        Ok(value)
    });

    match answer {
        Ok(value) => print!("{}", fancy_json::to_string(&value)),
        Err(message) => {
            eprintln!("{message}");
            std::process::exit(1);
        }
    }
}
