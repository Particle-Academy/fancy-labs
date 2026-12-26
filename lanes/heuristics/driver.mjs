/** Finite real-browser control; all servers and child handles belong to this run. */
import { createServer } from 'node:http';
import { readFileSync, writeFileSync } from 'node:fs';
import { resolve, sep } from 'node:path';
import { pathToFileURL } from 'node:url';
import { spawn } from 'node:child_process';
import { createInterface } from 'node:readline';
import { once } from 'node:events';

const job = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const output = process.argv[3];
const result = { schema: 'flabs.heuristics-browser.v1', errors: [], denied_console: [],
  network: {requests: [], responses: [], failures: []}, releases: {}, teardown: { host_exit: null, frontend_closed: false, browser_closed: false } };
const fixture = job.fixture.dir;
const roots = { '/collector/': resolve(fixture, 'node_modules/@particle-academy/fancy-heuristics-js/dist'),
  '/pixel/': resolve(fixture, 'node_modules/@particle-academy/fancy-pixel/dist') };
let host, browser, server, hostClosed;
let hostStderr = '';
const sleep = ms => new Promise(resolveSleep => setTimeout(resolveSleep, ms));
const projection = state => ({ events: state.events, sessions: state.sessions });
function serve(req, res) {
  const path = new URL(req.url, 'http://localhost').pathname;
  for (const [prefix, root] of Object.entries(roots)) {
    if (path.startsWith(prefix)) {
      const file = resolve(root, decodeURIComponent(path.slice(prefix.length)));
      if (!file.startsWith(root + sep)) { res.writeHead(403).end(); return; }
      try { res.writeHead(200, { 'content-type': file.endsWith('.map') ? 'application/json' : 'text/javascript' }).end(readFileSync(file)); }
      catch { res.writeHead(404).end(); }
      return;
    }
  }
  if (path === '/favicon.ico') { res.writeHead(204).end(); return; }
  res.writeHead(200, { 'content-type': 'text/html' }).end('<!doctype html><meta charset="utf-8"><title>Heuristics browser</title><h1>Fixture</h1><div id="pixel"></div>');
}

async function state() {
  const response = await fetch(result.server_origin + '/lab/state', { signal: AbortSignal.timeout(job.poll_timeout * 1000) });
  if (!response.ok) throw new Error('The Python host state request failed: ' + response.status);
  return response.json();
}
async function until(check) {
  const deadline = Date.now() + job.poll_timeout * 1000;
  do {
    const value = await state();
    if (check(value)) return value;
    if (result.errors.length) throw new Error('The browser reported an error before its expected storage appeared.');
    await sleep(50);
  } while (Date.now() < deadline);
  throw new Error('The expected browser request did not reach Python storage before the configured deadline.');
}

async function run() {
  for (const [key, name] of [['collector', 'fancy-heuristics-js'], ['pixel', 'fancy-pixel']]) {
    result.releases[key] = JSON.parse(readFileSync(resolve(fixture, 'node_modules/@particle-academy', name, 'package.json'), 'utf8')).version;
  }
  server = createServer(serve);
  server.listen(0, '127.0.0.1');
  await once(server, 'listening');
  const port = server.address().port;
  result.origin = `http://localhost:${port}`;
  result.denied_origin = `http://127.0.0.1:${port}`;
  const now = Date.now();
  writeFileSync(resolve(job.out, 'heuristics-host-job.json'), JSON.stringify({ origin: result.origin, now,
    database: resolve(job.out, 'analytics.sqlite'), measurement: resolve(job.out, 'heuristics-python.json'), state: resolve(job.out, 'heuristics-state.json') }));
  host = spawn(job.python, ['-I', '-B', job.host_script, resolve(job.out, 'heuristics-host-job.json')], { stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true });
  hostClosed = new Promise(resolveClose => host.once('close', (code, signal) => resolveClose({code, signal})));
  host.stderr.on('data', chunk => { hostStderr += chunk; });
  const listening = await new Promise((resolveReady, reject) => {
    const timer = setTimeout(() => reject(new Error('The Python host did not announce its private port.')), job.ready_timeout * 1000);
    const lines = createInterface({ input: host.stdout });
    host.once('error', error => { clearTimeout(timer); reject(error); });
    host.once('exit', code => { clearTimeout(timer); reject(new Error('Python host exited before readiness: ' + code)); });
    lines.once('line', line => {
      clearTimeout(timer);
      try { const value = JSON.parse(line); if (!Number.isInteger(value.listening) || value.listening <= 0) throw new Error('Bad host port'); resolveReady(value.listening); }
      catch (error) { reject(error); }
    });
  });
  result.server_origin = `http://localhost:${listening}`;
  const { chromium } = await import(pathToFileURL(job.playwright).href);
  browser = await chromium.launch({ headless: true, timeout: job.ready_timeout * 1000,
    args: ['--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1, EXCLUDE localhost'],
    ...(job.channel ? {channel: job.channel} : {}), ...(job.executablePath ? {executablePath: job.executablePath} : {}) });
  const context = await browser.newContext();
  context.setDefaultTimeout(job.poll_timeout * 1000);
  // No Playwright routing/interception: the browser must perform its own CORS
  // preflight, cookie and blocked-origin checks on the real network.
  context.on('request', request => {
    result.network.requests.push({method: request.method(), url: request.url(), type: request.resourceType()});
    if (!['localhost', '127.0.0.1'].includes(new URL(request.url()).hostname)) result.errors.push('A non-loopback request was attempted.');
  });
  context.on('response', response => {
    result.network.responses.push({url: response.url(), status: response.status()});
  });
  context.on('requestfailed', request => {
    const error = request.failure()?.errorText ?? 'unknown';
    const aborted = error === 'net::ERR_ABORTED';
    const expectedDenied = request.frame().url().startsWith(result.denied_origin + '/');
    result.network.failures.push({url: request.url(), error, aborted, expectedDenied});
    if (!aborted && !expectedDenied) result.errors.push('Browser request failed: ' + error);
  });
  await context.addCookies([{ name: 'heuristics_lab', value: 'credential-sentinel', url: result.server_origin, sameSite: 'Lax' }]);
  const page = await context.newPage();
  page.on('pageerror', error => result.errors.push(String(error)));
  page.on('console', message => { if (message.type() === 'error' || message.type() === 'warning') result.errors.push(message.text()); });
  await page.goto(result.origin + '/fixture?private-query#private-fragment');
  await page.evaluate(async ({endpoint, now}) => {
    const { EventBuffer, buildEvent } = await import('/collector/index.js');
    const buffer = new EventBuffer({ siteKey: 'browser-site', sessionId: 'browser-session', endpoint, now: () => now,
      context: {lang: 'en', utm: {source: 'browser-lab'}} });
    const events = [buildEvent('ui.view', {path: '/fixture?private-query#private-fragment', ts: now - 2000}),
      buildEvent('ui.activate', {path: '/fixture', ts: now - 1000, x:25,y:25,vw:100,vh:100}),
      buildEvent('pointer.sample', {path: '/fixture', ts: now - 500, x:25,y:25,vw:100,vh:100}),
      buildEvent('pointer.sample', {path: '/fixture', ts: now, x:75,y:75,vw:100,vh:100})];
    for (const event of events) buffer.add(event);
    buffer.flush(); // Real SDK default transport: JSON sendBeacon, not an intercepted send spy.
  }, {endpoint: result.server_origin + '/heuristics', now});
  const before = await until(value => value.events.filter(e => e.site_key === 'browser-site').length === 4);
  result.before_replay = projection(before);
  const batch = before.requests.find(r => r.method === 'POST' && r.batch?.siteKey === 'browser-site')?.batch;
  if (!batch) throw new Error('The real serialized SDK batch was not observed.');
  result.replay = await page.evaluate(async ({endpoint, batch}) => {
    const response = await fetch(endpoint + '/collect', { method:'POST', credentials:'include', headers:{'Content-Type':'application/json'}, body:JSON.stringify(batch) });
    return {status:response.status, body:await response.json()};
  }, {endpoint: result.server_origin + '/heuristics', batch});
  result.after_replay = projection(await state());
  await page.evaluate(async ({endpoint, now}) => {
    const { mountPixel, sendPixelBeacon } = await import('/pixel/index.js');
    window.heuristicsPixel = mountPixel({style:'badge',mode:'placed',target:'#pixel',siteKey:'pixel-site',endpoint,collect:false});
    if (!sendPixelBeacon(endpoint, {siteKey:'pixel-adversarial',style:'badge',mode:'placed',visible:true,path:'/fixture?private-query#private-fragment',ts:now})) throw new Error('The released pixel refused to queue its beacon.');
  }, {endpoint: result.server_origin + '/heuristics', now});
  await until(value => value.pings.some(p => p.site_key === 'pixel-site') && value.pings.some(p => p.site_key === 'pixel-adversarial'));
  const deniedPage = await context.newPage();
  deniedPage.on('pageerror', error => result.errors.push('Denied-page script: ' + String(error)));
  deniedPage.on('console', message => { if (message.type() === 'error') result.denied_console.push(message.text()); });
  await deniedPage.goto(result.denied_origin + '/denied');
  result.denied_blocked = await deniedPage.evaluate(async endpoint => {
    try { await fetch(endpoint + '/collect', {method:'POST',credentials:'include',headers:{'Content-Type':'application/json'},body:JSON.stringify({siteKey:'denied',events:[]})}); return false; }
    catch { return true; }
  }, result.server_origin + '/heuristics');
  await until(value => value.requests.some(r => r.method === 'OPTIONS' && r.origin === result.denied_origin));
}

try { await run(); }
catch (error) { result.errors.push(String(error?.stack ?? error)); }
finally {
  if (browser) {
    try { await browser.close(); result.teardown.browser_closed = true; }
    catch (error) { result.errors.push('Browser teardown: ' + String(error)); }
  }
  if (server) {
    try { await new Promise((resolveClose, reject) => server.close(error => error ? reject(error) : resolveClose())); result.teardown.frontend_closed = true; }
    catch (error) { result.errors.push('Frontend teardown: ' + String(error)); }
  }
  if (host) {
    host.stdin.end();
    let timer;
    try {
      const closed = await Promise.race([hostClosed, new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('Host did not drain.')), job.shutdown_timeout * 1000); })]);
      result.teardown.host_exit = closed.code;
    } catch (error) { host.kill(); result.errors.push(String(error)); }
    finally { clearTimeout(timer); }
    writeFileSync(resolve(job.out, 'heuristics-host.log'), hostStderr);
    if (hostStderr) result.errors.push('Python host wrote stderr; see heuristics-host.log.');
    try { result.state = JSON.parse(readFileSync(resolve(job.out, 'heuristics-state.json'), 'utf8')); }
    catch { result.errors.push('The drained Python host wrote no stored-state receipt.'); }
  }
  writeFileSync(output, JSON.stringify(result, null, 2));
}
process.exitCode = result.errors.length ? 1 : 0;
