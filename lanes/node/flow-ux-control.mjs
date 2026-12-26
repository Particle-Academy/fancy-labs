// Deterministic FlowRunnerUx control. No provider, browser, build or npm command.
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { lstatSync, readFileSync, realpathSync, renameSync, writeFileSync } from 'node:fs';
import { Session } from 'node:inspector';
import { registerHooks } from 'node:module';
import { dirname, isAbsolute, relative, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { strictFixtureResolve } from './fixture-strict.mjs';

const AUTO = '@particle-academy/fancy-auto-common';
const FLOW = '@particle-academy/fancy-flow';
const SCHEMA = 'flow-ux-execution-v1';

function requireControl(value, code, message) {
  if (!value) throw Object.assign(new Error(message), { code });
}
function inside(root, path) {
  const rel = relative(root, path);
  return rel !== '' && !rel.startsWith('..'+sep) && rel !== '..' && !isAbsolute(rel);
}
const hash = bytes => createHash('sha256').update(bytes).digest('hex');
const post = (session, name, params = {}) => new Promise((ok, fail) => session.post(name, params, (error, result) => error ? fail(error) : ok(result)));

function verify(job) {
  requireControl(isAbsolute(job.base), 'candidate_bytes', 'An absolute isolated runtime is required.');
  const base = realpathSync(job.base);
  const packages = {};
  for (const name of [AUTO, FLOW]) {
    const expected = job.packages?.[name];
    requireControl(expected && typeof expected.files === 'object' && expected.files !== null
      && Object.keys(expected.files).length > 0, 'candidate_bytes', 'Missing expected package bytes for '+name);
    const root = realpathSync(resolve(base, 'node_modules', name));
    requireControl(inside(base, root), 'candidate_bytes', 'Package left its isolated runtime: '+name);
    for (const [file, digest] of Object.entries(expected.files)) {
      requireControl(typeof digest === 'string' && /^[0-9a-f]{64}$/.test(digest)
        && !file.includes('\\') && !file.split('/').some(p=>p===''||p==='.'||p==='..'), 'candidate_bytes', 'Invalid expected file.');
      const path = resolve(root, file);
      requireControl(inside(root, path) && !lstatSync(path).isSymbolicLink() && inside(root, realpathSync(path))
        && hash(readFileSync(path)) === digest, 'candidate_bytes', 'Selected package bytes differ: '+name+'/'+file);
    }
    const manifest = JSON.parse(readFileSync(resolve(root, 'package.json'), 'utf8'));
    requireControl(manifest.name === name && manifest.version === expected.version, 'candidate_bytes', 'Selected package identity differs: '+name);
    requireControl(expected.reference === null || /^[0-9a-f]{40}$/.test(expected.reference), 'candidate_bytes', 'Invalid selected commit.');
    packages[name] = { root, expected };
  }
  return { base, packages };
}

function measurement(profile, packages, limits) {
  const measured = [];
  for (const [name, {root, expected}] of Object.entries(packages)) {
    const functions = [];
    for (const script of profile.result) {
      if (!script.url.startsWith('file://')) continue;
      const path = fileURLToPath(script.url);
      if (!inside(root, path)) continue;
      const file = relative(root, path).replaceAll('\\', '/');
      // A dependency nested below this package is still another package.
      if (file.split('/').includes('node_modules')) continue;
      const bytes = readFileSync(path);
      requireControl(bytes.length <= limits.max_source_bytes && expected.files[file] === hash(bytes),
        'candidate_bytes', 'Executed source differs from selected bytes: '+name+'/'+file);
      const sourceLength = bytes.toString('utf8').length;
      for (const fn of script.functions) {
        const range = fn.ranges[0];
        if (!range || range.count <= 0) continue;
        // The whole-module evaluation range is not a function execution proof.
        if (fn.functionName === '' && range.startOffset === 0 && range.endOffset === sourceLength) continue;
        requireControl(range.startOffset >= 0 && range.endOffset > range.startOffset && range.endOffset <= sourceLength,
          'own_execution', 'Invalid execution range.');
        functions.push({file,sha256:expected.files[file],name:fn.functionName,start:range.startOffset,end:range.endOffset,count:range.count});
        requireControl(functions.length <= limits.max_functions, 'own_execution', 'Execution evidence exceeds its configured function limit.');
      }
    }
    requireControl(functions.length > 0, 'own_execution', name+' was loaded but its own code was not measured executing.');
    measured.push({name,version:expected.version,reference:expected.reference,functions});
  }
  return {schema:SCHEMA,phase:'after-imports',packages:measured};
}

export async function runControl(job) {
  let hooks, session, unsubscribe;
  let measuring = false;
  const output = {ok:false,errors:[],checks:[],measurement:null,paid_calls:0};
  try {
    const limits = {max_functions:job.limits?.max_functions??256,max_source_bytes:job.limits?.max_source_bytes??10485760};
    requireControl(Object.values(limits).every(n=>Number.isSafeInteger(n)&&n>0),'configuration','Control limits must be positive integers.');
    requireControl(typeof job.actor === 'string' && job.actor !== '' && job.payload && typeof job.payload === 'object', 'configuration', 'An actor and payload are required.');
    const verified = verify(job);
    const parent = pathToFileURL(resolve(verified.base, 'package.json')).href;
    hooks = registerHooks({resolve:strictFixtureResolve({root:resolve(verified.base,'node_modules'),parent,target:import.meta.url})});
    const engine = await import(FLOW+'/engine');
    const uxApi = await import(FLOW+'/ux');
    const activity = await import(AUTO);
    for (const name of [AUTO,FLOW]) {
      const entry = fileURLToPath(import.meta.resolve(name===FLOW?FLOW+'/ux':AUTO));
      requireControl(inside(verified.packages[name].root,realpathSync(entry)), 'candidate_bytes', 'An entrypoint resolved outside the selected package.');
    }
    // Import-time side effects are outside the measurement window.
    session = new Session(); session.connect();
    await post(session,'Profiler.enable');
    await post(session,'Profiler.startPreciseCoverage',{callCount:true,detailed:true});
    measuring = true;
    const events = [];
    unsubscribe = activity.onActivity(event=>events.push(event), {source:'flow',agentId:job.actor});
    let calls = 0;
    const ux = uxApi.createFlowRunnerUx({actor:{id:job.actor,source:'flow'},effects:{echo:async params=>{
      calls++; return {received:params};
    }}});
    ux.registerKinds();
    const node = {id:'effect',type:'ux_echo',position:{x:0,y:0},data:{kind:'ux_echo',label:'Control effect',config:job.payload}};
    const result = await engine.runFlow({nodes:[node],edges:[]},ux.executors,()=>{}, {initialInputs:{}});
    requireControl(result.ok===true && calls===1,'effect_result','The Flow effect did not execute exactly once.');
    try { assert.deepEqual(result.outputs?.effect,{effect:'echo',result:{received:job.payload}}); }
    catch { throw Object.assign(new Error('The Flow effect returned the wrong result.'),{code:'effect_result'}); }
    output.checks.push({name:'effect_result',pass:true});
    requireControl(events.length===1,'activity_payload','The effect must emit one activity event.');
    const event = events[0];
    try {
      assert.equal(event.agentId,job.actor); assert.equal(event.source,'flow'); assert.equal(event.action,'ux_echo');
      assert.equal(event.target?.kind,'ux'); assert.equal(event.target?.label,'echo'); assert.deepEqual(event.meta,job.payload);
    } catch { throw Object.assign(new Error('The auto-common activity payload is wrong.'),{code:'activity_payload'}); }
    output.checks.push({name:'activity_payload',pass:true});
    unsubscribe(); unsubscribe = null;
    await ux.dispatch('echo',job.payload);
    requireControl(calls===2 && events.length===1,'unsubscribe','The activity listener remained subscribed.');
    output.checks.push({name:'unsubscribe',pass:true});
    const profile = await post(session,'Profiler.takePreciseCoverage');
    await post(session,'Profiler.stopPreciseCoverage'); measuring=false;
    verify(job);
    output.measurement = measurement(profile,verified.packages,limits);
    output.checks.push({name:'own_execution',pass:true});
    output.ok=true;
  } catch (error) {
    output.errors.push({code:error.code??'control',message:String(error.message)});
    output.measurement=null;
  } finally {
    if (unsubscribe) unsubscribe();
    if (session) {
      try { if(measuring) await post(session,'Profiler.stopPreciseCoverage'); } catch {}
      session.disconnect();
    }
    hooks?.deregister();
  }
  return output;
}

if (process.argv[1] && pathToFileURL(resolve(process.argv[1])).href===import.meta.url) {
  const [, , input, output] = process.argv;
  try {
    requireControl(isAbsolute(input??'') && isAbsolute(output??'') && dirname(input)===dirname(output),'configuration','Control files must share an owned absolute directory.');
    const result = await runControl(JSON.parse(readFileSync(input,'utf8')));
    const temporary=output+'.next';
    writeFileSync(temporary,JSON.stringify(result),{flag:'wx'}); renameSync(temporary,output);
    process.exitCode=result.ok?0:1;
  } catch(error) {
    process.stderr.write(String(error.message)+'\n'); process.exitCode=1;
  }
}
