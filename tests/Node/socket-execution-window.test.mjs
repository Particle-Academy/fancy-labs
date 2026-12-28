import test from 'node:test';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {mkdtemp, mkdir, readFile, rm, writeFile} from 'node:fs/promises';
import {join, resolve} from 'node:path';
import {tmpdir} from 'node:os';
import {fileURLToPath, pathToFileURL} from 'node:url';

const entry = fileURLToPath(new URL('../../lanes/cowork/socket-entry.mjs', import.meta.url));
const timeout = Number(process.env.FLABS_TEST_SOCKET_TIMEOUT_MS ?? 5000);
const sleep = ms => new Promise(resolve => setTimeout(resolve, ms));

async function jsonFile(path) {
  const end = Date.now() + timeout;
  while (Date.now() < end) {
    try { return JSON.parse(await readFile(path, 'utf8')); }
    catch (error) { if (error.code !== 'ENOENT') throw error; }
    await sleep(10);
  }
  throw new Error('No socket phase receipt: ' + path);
}

async function fixture(t, mode = 'ordinary') {
  const root = await mkdtemp(join(tmpdir(), 'socket-window-'));
  const base = join(root, 'host');
  await mkdir(base, {recursive: true});
  const packageFile = async (name, source) => {
    const directory = join(base, 'node_modules/@particle-academy', name);
    await mkdir(directory, {recursive: true});
    await writeFile(join(directory, 'package.json'), JSON.stringify({name: '@particle-academy/' + name, type: 'module', exports: './index.mjs'}));
    await writeFile(join(directory, 'index.mjs'), source);
  };
  await packageFile('fancy-ws', 'export function frame() { return "frame"; }');
  await packageFile('fancy-sockets', 'import {frame} from "@particle-academy/fancy-ws"; export function request() { return frame(); } request();');
  await packageFile('late-source', 'export function late() { return "late"; }');
  let operation = 'request()';
  if (mode === 'late') operation = '(await import("@particle-academy/late-source")).late()';
  if (mode === 'outside') {
    const outside = join(root, 'outside/node_modules/@particle-academy/outside');
    await mkdir(outside, {recursive: true});
    await writeFile(join(outside, 'package.json'), JSON.stringify({name: '@particle-academy/outside', type: 'module'}));
    await writeFile(join(outside, 'index.mjs'), 'export function outside() { return "outside"; }');
    operation = '(await import(' + JSON.stringify(pathToFileURL(resolve(outside, 'index.mjs')).href) + ')).outside()';
  }
  const cli = join(base, 'cli.mjs');
  await writeFile(cli, `import {createServer} from 'node:http';
import {request} from '@particle-academy/fancy-sockets';
const server=createServer(async (_req,res)=>{res.end(${operation});});
server.listen(0,'127.0.0.1',()=>console.log(JSON.stringify({ready:true,port:server.address().port})));
process.on('SIGTERM',()=>server.close(()=>process.exit(0)));
`);
  const output = join(root, 'proof.json');
  const marker = join(root, 'window.json');
  const child = spawn(process.execPath, [entry, base, cli, output, marker], {cwd: base, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true});
  let stdout = '';
  let stderr = '';
  child.stdout.on('data', chunk => { stdout += chunk; });
  child.stderr.on('data', chunk => { stderr += chunk; });
  t.after(async () => {
    if (child.exitCode === null) {
      const closed = new Promise(resolve => child.once('close', resolve));
      child.kill('SIGTERM');
      await closed;
    }
    await rm(root, {recursive: true, force: true});
  });
  const end = Date.now() + timeout;
  while (!stdout.includes('\n') && child.exitCode === null && Date.now() < end) await sleep(10);
  assert.ok(stdout.includes('\n'), 'Server readiness missing: ' + stderr);
  const ready = JSON.parse(stdout.split('\n')[0]);
  assert.equal(ready.ready, true);
  return {child, output, base, marker, port: ready.port, async begin() {
    child.stdin.write('begin\n');
    assert.deepEqual(await jsonFile(marker), {phase: 'requests', ready: true});
  }, async finish() {
    child.stdin.write('finish\n');
    return jsonFile(output);
  }};
}

test('the request window records called server and bridge functions from the isolated host', async t => {
  const f = await fixture(t);
  await f.begin();
  assert.equal(await (await fetch('http://127.0.0.1:' + f.port)).text(), 'frame');
  const proof = await f.finish();
  assert.equal(proof.schema, 'v8-functions-v2');
  assert.equal(proof.phase, 'sockets');
  assert.deepEqual(proof.packages, ['@particle-academy/fancy-sockets', '@particle-academy/fancy-ws']);
  assert.equal(proof.files, 2);
  assert.ok(proof.sources.every(source => source.functions.some(fn => fn.count > 0)));
});

test('imports and calls made before the request window never earn execution credit', async t => {
  const f = await fixture(t);
  await f.begin();
  const proof = await f.finish();
  assert.deepEqual(proof.packages, []);
  assert.equal(proof.files, 0);
});

test('finishing before the request window refuses instead of reporting initialization as execution', async t => {
  const f = await fixture(t);
  const proof = await f.finish();
  assert.match(proof.error, /Invalid socket measurement phase/);
  assert.equal(proof.packages, undefined);
});

test('a module first evaluated in the request window is explicitly excluded', async t => {
  const f = await fixture(t, 'late');
  await f.begin();
  assert.equal(await (await fetch('http://127.0.0.1:' + f.port)).text(), 'late');
  const proof = await f.finish();
  assert.deepEqual(proof.packages, []);
  assert.equal(proof.excluded[0].package, '@particle-academy/late-source');
  assert.equal(proof.excluded[0].reason, 'module-evaluated-during-run');
});

test('a first-party source executed outside the isolated host refuses the proof', async t => {
  const f = await fixture(t, 'outside');
  await f.begin();
  assert.equal(await (await fetch('http://127.0.0.1:' + f.port)).text(), 'outside');
  const proof = await f.finish();
  assert.match(proof.error, /escaped the retained environment/);
  assert.equal(proof.packages, undefined);
});
