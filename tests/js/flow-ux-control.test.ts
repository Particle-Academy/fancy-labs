import assert from 'node:assert/strict';
import { test } from 'node:test';
import { spawnSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, readdirSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, isAbsolute, join, relative, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const script = join(project, 'lanes/node/flow-ux-control.mjs');
const autoName = '@particle-academy/fancy-auto-common';
const flowName = '@particle-academy/fancy-flow';
const observer = `
const listeners = new Set();
export function onActivity(listener, filter) {
  const wrapped = event => { if(event.source === filter.source && event.agentId === filter.agentId) listener(event) };
  listeners.add(wrapped); return () => listeners.delete(wrapped);
}
export function createEffectDispatcher(effects, {actor}) {
  return { async dispatch(name, params) {
    const result = await effects[name](params);
    const event = {agentId:actor.id, source:actor.source, action:'ux_'+name, target:{kind:'ux',label:name}, meta:params, timestamp:Date.now()};
    for(const listener of listeners) listener(event);
    return result;
  }, names:() => Object.keys(effects) };
}
`;
const ux = `
import {createEffectDispatcher} from '${autoName}';
export function createFlowRunnerUx({effects,actor}) {
  const dispatcher=createEffectDispatcher(effects,{actor});
  return {dispatch:dispatcher.dispatch,registerKinds(){},executors:{
    ux_echo:async({node})=>({effect:'echo',result:await dispatcher.dispatch('echo',node.data.config)})
  }};
}
`;
const engine = `
export async function runFlow(graph, executors) {
  const outputs={};
  for(const node of graph.nodes) outputs[node.id]=await executors[node.data.kind]({node,inputs:{}});
  return {ok:true,outputs};
}
`;

function put(path, bytes) { mkdirSync(dirname(path), { recursive: true }); writeFileSync(path, bytes); }
function cleanup(root) {
  const actual = realpathSync(root);
  const owned = relative(realpathSync(tmpdir()), actual);
  assert.ok(!isAbsolute(owned) && /^flabs-flow-ux-(?:unit|released)-[^/\\]+$/.test(owned), 'Refuse cleanup outside the owned direct temporary child');
  rmSync(actual, { recursive: true, force: true });
}
function files(root) {
  const result = {};
  function visit(dir) {
    for (const entry of readdirSync(dir, { withFileTypes: true })) {
      const path = join(dir, entry.name);
      if (entry.isDirectory() && entry.name !== 'node_modules') visit(path);
      else if (entry.isFile() && /(?:\.m?js|\.cjs|package\.json)$/.test(entry.name)) {
        result[path.slice(root.length + 1).replaceAll('\\', '/')] = createHash('sha256').update(readFileSync(path)).digest('hex');
      }
    }
  }
  visit(root);
  return result;
}
function setup(defect = '') {
  const root = mkdtempSync(join(tmpdir(), 'flabs-flow-ux-unit-'));
  const base = join(root, 'runtime');
  const flowRoot = join(base, 'node_modules', flowName);
  const autoRoot = join(base, 'node_modules', autoName);
  put(join(base, 'package.json'), '{"private":true,"type":"module"}');
  put(join(flowRoot, 'package.json'), JSON.stringify({ name: flowName, version: '1.0.0', type: 'module',
    exports: { './engine': './engine.mjs', './ux': './ux.mjs', './observer': './observer.mjs' } }));
  put(join(flowRoot, 'engine.mjs'), engine);
  put(join(flowRoot, 'ux.mjs'), ux);
  put(join(flowRoot, 'observer.mjs'), observer);
  put(join(autoRoot, 'package.json'), JSON.stringify({ name: autoName, version: '0.2.1', type: 'module', exports: './index.mjs' }));
  let code = observer;
  if (defect === 'effect_dropped') code = code.replace('const result = await effects[name](params);', 'const result = undefined;');
  if (defect === 'activity_payload') code = code.replace('meta:params', 'meta:{wrong:true}');
  if (defect === 'unsubscribe_ignored') code = code.replace('return () => listeners.delete(wrapped);', 'return () => {};');
  if (defect === 'loaded_only') code = `export {onActivity,createEffectDispatcher} from '${flowName}/observer';`;
  if (defect === 'nested_only') {
    code = `export {onActivity,createEffectDispatcher} from './node_modules/unrelated/index.mjs';`;
    put(join(autoRoot, 'node_modules/unrelated/package.json'), '{"name":"unrelated","type":"module"}');
    put(join(autoRoot, 'node_modules/unrelated/index.mjs'), observer);
  }
  put(join(autoRoot, 'index.mjs'), code);
  const job = { base, actor: 'fixture-flow-ux', payload: { message: 'fixture-only', score: 7 },
    packages: {
      [autoName]: { version: '0.2.1', reference: 'a'.repeat(40), files: files(autoRoot) },
      [flowName]: { version: '1.0.0', reference: 'b'.repeat(40), files: files(flowRoot) },
    } };
  if (defect === 'nested_only') {
    job.packages[autoName].files['node_modules/unrelated/index.mjs'] = createHash('sha256').update(observer).digest('hex');
    job.packages[autoName].files['node_modules/unrelated/package.json'] = createHash('sha256').update('{"name":"unrelated","type":"module"}').digest('hex');
  }
  // Same version, different bytes: release fallback must fail before execution.
  if (defect === 'released_fallback') put(join(autoRoot, 'index.mjs'), observer+'\n// installed release, not the selected artifact\n');
  put(join(root, 'job.json'), JSON.stringify(job));
  return { root, job };
}
function call(root) {
  const output = join(root, 'result.json');
  const child = spawnSync(process.execPath, [script, join(root, 'job.json'), output], {
    cwd: project, encoding: 'utf8', timeout: 15000,
    env: { ...process.env, NODE_OPTIONS: '', NODE_PATH: '', NODE_V8_COVERAGE: '' },
  });
  assert.ok(!child.error, String(child.error));
  assert.ok(existsSync(output), 'The control must retain its result; child stderr: '+child.stderr);
  return { exit: child.status, report: JSON.parse(readFileSync(output, 'utf8')), stderr: child.stderr };
}

test('a real effect, activity and unsubscribe retain measured candidate execution', () => {
  const {root} = setup();
  try {
    const {exit,report,stderr} = call(root);
    assert.equal(exit, 0, stderr+JSON.stringify(report));
    assert.equal(report.ok, true);
    assert.equal(report.paid_calls, 0);
    assert.equal(report.measurement.schema, 'flow-ux-execution-v1');
    assert.deepEqual(report.measurement.packages.map(p=>p.name).sort(), [autoName, flowName].sort());
    assert.ok(report.measurement.packages.every(p=>p.functions.length>0));
  } finally { cleanup(root); }
});

for (const [defect,reason] of [
  ['effect_dropped','effect_result'], ['activity_payload','activity_payload'],
  ['unsubscribe_ignored','unsubscribe'], ['released_fallback','candidate_bytes'],
  ['loaded_only','own_execution'],
  ['nested_only','own_execution'],
]) test('planted '+defect+' fails and earns no execution credit', () => {
  const {root} = setup(defect);
  try {
    const {exit,report} = call(root);
    assert.notEqual(exit, 0);
    assert.equal(report.ok, false);
    assert.ok(report.errors.some(error=>error.code===reason), JSON.stringify(report));
    assert.equal(report.measurement, null);
    assert.equal(report.paid_calls, 0);
  } finally { cleanup(root); }
});

test('the same control executes the installed released Flow /ux API without a build', () => {
  const root = mkdtempSync(join(tmpdir(), 'flabs-flow-ux-released-'));
  try {
    const base = process.env.FLABS_TEST_FLOW_UX_RELEASE_BASE || dirname(realpathSync(join(project,'node_modules')));
    const packages = {};
    for (const name of [autoName,flowName]) {
      const packageRoot=join(base,'node_modules',name);
      const manifest=JSON.parse(readFileSync(join(packageRoot,'package.json'),'utf8'));
      packages[name]={version:manifest.version,reference:null,files:files(packageRoot)};
    }
    put(join(root,'job.json'),JSON.stringify({base,actor:'released-api-control',payload:{message:'released-only',score:7},packages}));
    const {exit,report,stderr}=call(root);
    assert.equal(exit,0,stderr+JSON.stringify(report));
    assert.equal(report.ok,true);
    assert.ok(report.measurement.packages.every(p=>p.reference===null));
  } finally { cleanup(root); }
});
