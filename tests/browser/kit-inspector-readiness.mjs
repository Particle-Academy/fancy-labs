// Exercise the real inspector against an owned finite HTTP fixture.
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, isAbsolute, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const [, , playwright, output] = process.argv;
assert.ok(playwright && isAbsolute(playwright) && existsSync(playwright));
assert.ok(output && isAbsolute(output) && !existsSync(output), 'Use a fresh output directory.');
mkdirSync(join(output, 'host/public'), { recursive: true });
const paths = ['/late', '/never', '/changing', '/normal', '/network-busy', '/missing'];
const server = createServer((request, response) => {
  if (request.url === '/pending') { response.writeHead(200); response.write('waiting'); return; }
  const route = request.url;
  const initial = ['/normal', '/network-busy', '/changing'].includes(route) ? 100 : 0;
  const script = route === '/late' ? "setTimeout(()=>document.querySelector('[data-cms-island]').style.height='100px',1200)"
    : route === '/changing' ? "setInterval(()=>document.querySelector('[data-cms-island]').style.height=(100+(Date.now()%100))+'px',16)"
    : route === '/network-busy' ? "fetch('/pending').then(response=>response.text()).catch(()=>{})" : '';
  response.writeHead(200, { 'Content-Type': 'text/html' });
  response.end(`<!doctype html><html lang="en"><head><title>Island readiness</title><link rel="icon" href="data:,"></head><body><main><h1>Island readiness</h1>${route === '/missing' ? '' : `<div data-cms-island="fixture:Panel" style="width:200px;height:${initial}px;overflow:hidden"></div>`}</main><script>${script}</script></body></html>`);
});
let child;
const failures = [];
const check = (name, run) => { try { run(); console.log(`ok ${name}`); } catch (error) { failures.push({ name, message: error.message }); } };
try {
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
  const job = {
    origin: `http://127.0.0.1:${server.address().port}`, hostDir: join(output, 'host'), playwright,
    pages: paths.map(route => ({ route, facts: [], islands: ['fixture:Panel'] })), widths: [1280], acceptance: [],
    axe: join(root, 'resources/kit-site/axe/axe.min.js'), screenshots: join(output, 'screenshots'), hiddenIslands: {},
    diagnostics: { island_timeout_ms: 1800, island_sample_ms: 50, network_idle_timeout_ms: 650 },
  };
  writeFileSync(join(output, 'job.json'), JSON.stringify(job));
  const log = [];
  child = spawn(process.execPath, [join(root, 'lanes/node/kit-site/inspect.mjs'), join(output, 'job.json'), join(output, 'inspection.json')], { cwd: root, env: process.env, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
  child.stdout.on('data', data => log.push(data)); child.stderr.on('data', data => log.push(data));
  const timer = setTimeout(() => child.kill(), 60000);
  const exit = await new Promise((resolve, reject) => { child.once('error', reject); child.once('exit', resolve); });
  clearTimeout(timer);
  writeFileSync(join(output, 'inspector.log'), Buffer.concat(log));
  assert.equal(exit, 0, Buffer.concat(log).toString());
  const inspection = JSON.parse(readFileSync(join(output, 'inspection.json'), 'utf8'));
  assert.deepEqual(inspection.errors, []);
  assert.equal(inspection.pages.length, paths.length);
  const rows = Object.fromEntries(inspection.pages.map(row => [row.route, row]));
  const render = route => rows[route].checks.render;
  check('a late island is measured after it has a stable box', () => {
    assert.deepEqual(render('/late').emptyIslands, []);
    assert.equal(render('/late').islands[0].height, 100);
    assert.equal(render('/late').readiness.islands.limit_reached, false);
  });
  check('an island which never draws is still refused at the limit', () => {
    assert.deepEqual(render('/never').emptyIslands, ['fixture:Panel']);
    assert.equal(render('/never').readiness.islands.limit_reached, true);
    assert.ok(render('/never').readiness.islands.elapsed_ms >= 1800);
  });
  check('a changing island reaches the limit and is measured anyway', () => {
    assert.equal(render('/changing').readiness.islands.limit_reached, true);
    assert.ok(render('/changing').readiness.islands.elapsed_ms >= 1800);
    assert.ok(render('/changing').islands[0].height > 0);
  });
  check('normal pages need no wait after the existing network idle wait', () => {
    const ready = render('/normal').readiness;
    assert.equal(ready.islands.limit_reached, false);
    assert.equal(ready.network_idle.limit_reached, false);
    assert.ok(ready.islands.elapsed_ms <= ready.network_idle.elapsed_ms + ready.islands.sample_ms);
  });
  check('a network idle timeout is visible in the receipt', () => {
    const ready = render('/network-busy').readiness;
    assert.equal(ready.network_idle.limit_reached, true);
    assert.equal(ready.network_idle.limit_ms, 650);
    assert.ok(ready.network_idle.elapsed_ms >= 650);
    assert.deepEqual(render('/network-busy').emptyIslands, []);
  });
  check('a declared but absent island cannot pass vacuously', () => {
    assert.deepEqual(render('/missing').missingIslands, ['fixture:Panel']);
    assert.equal(render('/missing').readiness.islands.limit_reached, true);
  });
  writeFileSync(join(output, 'proof.json'), JSON.stringify({ checks: 6, failures, paid_calls: 0, inspection: join(output, 'inspection.json') }, null, 2));
  assert.deepEqual(failures, []);
} finally {
  if (child && child.exitCode === null) child.kill();
  server.closeAllConnections();
  await new Promise(resolve => server.close(resolve));
}
