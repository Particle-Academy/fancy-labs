// The human-plus-copilot benchmark's driver (App\Lab\KitSite\KitCopilotRunner).
//
//   node copilot.mjs <job.json> <result.json>
//
// 1. Hosts agent-integrations' OWN relay (`createNodeRelay` from
//    `@particle-academy/agent-integrations/relay-server`, loaded from the kit
//    host's node_modules, so it is the installed package under test) on a free
//    loopback port, and registers one session.
// 2. Opens the page in ONE headless browser, with the relay named on
//    `window.__KIT_COPILOT__` before the page loads; the host's copilot module
//    mounts the bridges and connects the page to the relay.
// 3. Acts as the MCP client: initialize, then each step of the brief over the
//    relay's HTTP legs (POST inbox, long-poll outbound), checking the result,
//    the rendered page and the AgentActivity stream (relay notifications AND
//    the page's own record).
//
// The client is written here, against the relay protocol
// (agent-integrations docs/relay-protocol.md), not taken from an SDK: the lab
// adds no third-party code without approval, and the protocol is a few POSTs.
//
// Hermetic: the page may reach its own origin and the declared relay origin;
// any other request is aborted and recorded as a failure.
//
// Run with NODE_V8_COVERAGE: the relay's code runs in THIS process, and the
// coverage written on exit is how the lab knows it ran.

import { consoleErrors } from './console-errors.mjs';
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from './loaded.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const origin = new URL(job.origin).origin;
const started = Date.now();
const result = { origin, connected: false, steps: [], activity: null, console: null, coverage: null, errors: [], timing: {} };
const CONNECTION = new Set(['agent_connected', 'agent_disconnected']);

let relayServer = null;
let browser = null;
let stopped = false;

try {
  const { chromium } = await import(pathToFileURL(job.playwright).href);
  const relayModule = join(job.hostDir, 'node_modules', '@particle-academy', 'agent-integrations', 'dist', 'relay-server.js');
  const { createNodeRelay } = await import(pathToFileURL(relayModule).href);

  // 1. The relay.
  const relay = createNodeRelay({ pathPrefix: '', corsAllowOrigin: origin });
  relayServer = createServer((req, res) => relay.handler(req, res));
  await new Promise((resolve) => relayServer.listen(0, '127.0.0.1', resolve));
  const base = `http://127.0.0.1:${relayServer.address().port}`;
  result.relay = base;
  const session = `lab${randomBytes(8).toString('hex')}`;
  const token = randomBytes(16).toString('hex');
  const registered = await fetch(`${base}/register`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify({ session, token }) });
  if (!registered.ok) throw new Error(`relay register answered ${registered.status}: ${await registered.text()}`);
  const q = `token=${token}&client=lab-copilot`;

  // 2. The page.
  browser = await chromium.launch({ headless: true, ...(job.channel ? { channel: job.channel } : {}), ...(job.executablePath ? { executablePath: job.executablePath } : {}) });
  const context = await browser.newContext({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
  const page = await context.newPage();
  const log = { errors: [], pageErrors: [], failed: [], offOrigin: [] };
  const allowed = new Set([origin, new URL(base).origin]);
  await context.route('**/*', (route) => {
    const url = route.request().url();
    if (url.startsWith('data:') || url.startsWith('blob:')) return route.continue();
    if (!allowed.has(new URL(url).origin)) {
      log.offOrigin.push(url);
      return route.abort('blockedbyclient');
    }
    return route.continue();
  });
  const pageErrors = consoleErrors(log, `${base}/${session}`);
  page.on('console', (m) => { if (m.type() === 'error') pageErrors.record(m.text(), m.location()?.url); });
  page.on('pageerror', (e) => log.pageErrors.push(String(e?.message ?? e).slice(0, 600)));
  page.on('requestfailed', (r) => {
    const url = r.url();
    // A long-poll the page abandons when the run ends is not a failure of the site.
    if (url.startsWith(origin) && !/net::ERR_ABORTED/.test(r.failure()?.errorText ?? '')) log.failed.push(`${r.failure()?.errorText ?? 'failed'} ${url}`);
  });
  await page.addInitScript((config) => { window.__KIT_COPILOT__ = config; }, { baseUrl: base, session, token, bridges: job.bridges });
  await page.coverage.startJSCoverage({ resetOnNavigation: false });

  await page.goto(origin + job.page, { waitUntil: 'load', timeout: 30000 });
  await page.waitForLoadState('networkidle', { timeout: 10000 }).catch(() => {});
  result.connected = await page.waitForFunction(() => document.documentElement.getAttribute('data-kit-copilot') === 'open', null, { timeout: 15000 }).then(() => true).catch(() => false);
  result.copilot = await page.evaluate(() => ({ state: window.__kitCopilot?.state ?? null, error: window.__kitCopilot?.error ?? null, bridges: window.__kitCopilot?.bridges ?? [] }));

  // 3. The client.
  const frames = [];
  let subscriber = null;
  const pollOnce = async (wait) => {
    const r = await fetch(`${base}/${session}/poll?${q}&direction=outbound&wait=${wait}${subscriber ? `&subscriber=${subscriber}` : ''}`);
    const body = await r.json();
    if (!r.ok) throw new Error(`poll answered ${r.status}: ${JSON.stringify(body)}`);
    subscriber = body.subscriber;
    for (const f of body.frames ?? []) frames.push(typeof f === 'string' ? JSON.parse(f) : f);
  };
  const send = async (message) => {
    const r = await fetch(`${base}/${session}/inbox?${q}`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify(message) });
    if (!r.ok) throw new Error(`inbox answered ${r.status}: ${await r.text()}`);
  };
  let nextId = 1;
  const request = async (method, params) => {
    const id = nextId++;
    await send({ jsonrpc: '2.0', id, method, ...(params === undefined ? {} : { params }) });
    const deadline = Date.now() + 10000;
    while (Date.now() < deadline) {
      const reply = frames.find((f) => f.id === id && ('result' in f || 'error' in f));
      if (reply) return reply;
      await sleep(25);
    }
    throw new Error(`no reply to ${method} within 10 s`);
  };
  const clientActivity = () => frames.filter((f) => f.method === 'notifications/agent_activity' && !CONNECTION.has(f.params?.action)).map((f) => f.params);
  const pageActivity = () => page.evaluate(() => window.__kitCopilot?.activity ?? []).then((a) => a.filter((e) => !['agent_connected', 'agent_disconnected'].includes(e?.action)));

  if (result.connected) {
    await pollOnce(0);
    const pump = (async () => {
      while (!stopped) {
        try {
          await pollOnce(2000);
        } catch (e) {
          if (!stopped) result.errors.push(`poll: ${e}`);
          await sleep(200);
        }
      }
    })();

    const init = await request('initialize', { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'flabs-copilot', version: '1' } });
    result.server = init.result?.serverInfo ?? null;
    if (init.error) result.errors.push(`initialize: ${JSON.stringify(init.error)}`);
    await send({ jsonrpc: '2.0', method: 'notifications/initialized' });

    for (const [index, step] of job.steps.entries()) {
      result.steps.push(await runStep(index, step));
    }

    result.activity = { client: clientActivity(), page: await pageActivity() };
    mkdirSync(job.screenshots, { recursive: true });
    await page.screenshot({ path: join(job.screenshots, 'copilot-1280.png'), fullPage: true });
    stopped = true;
    pageErrors.end();
    await fetch(`${base}/${session}/unregister?token=${token}`, { method: 'POST' }).catch(() => {});
    await Promise.race([pump, sleep(2500)]);
  }

  // Browser coverage: the BUILT scripts only, mapped through the build's source maps.
  const entries = await page.coverage.stopJSCoverage();
  const built = entries.filter((e) => {
    try {
      const u = new URL(e.url);
      return u.origin === origin && u.pathname.startsWith('/build/');
    } catch {
      return false;
    }
  });
  result.coverage = loadedPackages(built, { resolveScript: (url) => join(job.hostDir, 'public', decodeURIComponent(new URL(url).pathname)) });
  result.console = log;

  // ---------------------------------------------------------------- steps

  async function runStep(index, step) {
    const t0 = Date.now();
    const out = { index, call: step.call ?? null, human: step.human ? true : false, problems: [] };
    const fail = (what) => out.problems.push(what);
    const beforeClient = clientActivity().length;
    const beforePage = (await pageActivity()).length;

    try {
      if (step.call === 'tools/list') {
        const reply = await request('tools/list');
        const names = (reply.result?.tools ?? []).map((t) => t.name);
        out.tools = names;
        for (const name of step.tools ?? []) if (!names.includes(name)) fail(`tools/list has no ${name}`);
      } else if (step.call) {
        const reply = await request('tools/call', { name: step.call, arguments: step.args ?? {} });
        const r = reply.result ?? null;
        const ok = reply.error === undefined && r !== null && r.isError !== true;
        out.ok = ok;
        out.text = (r?.content ?? []).map((c) => c.text ?? '').join('\n').slice(0, 600) || (reply.error ? JSON.stringify(reply.error) : '');
        out.structured = r?.structuredContent ?? null;
        const expected = step.ok ?? true;
        if (ok !== expected) fail(`${step.call} ${expected ? 'should succeed' : 'should be refused'}, and ${ok ? 'succeeded' : 'was refused'}: ${out.text}`);
        for (const [path, want] of Object.entries(step.result ?? {})) {
          const got = pick(out.structured, path);
          const norm = (v) => (path.includes('*') && Array.isArray(v) ? [...v].sort() : v);
          if (JSON.stringify(norm(got)) !== JSON.stringify(norm(want))) fail(`result ${path} is ${JSON.stringify(got)}, expected ${JSON.stringify(want)}`);
        }
      } else {
        for (const action of step.human) {
          if (action.click) await page.locator(action.click).first().click({ timeout: 5000 });
          if (action.press) await page.keyboard.press(action.press);
          await sleep(300);
        }
      }

      // The rendered page, waited for briefly: React renders after the write.
      if (step.dom) {
        let misses = [];
        const deadline = Date.now() + 3000;
        do {
          misses = await domMisses(step.dom);
          if (misses.length === 0) break;
          await sleep(100);
        } while (Date.now() < deadline);
        out.dom = misses.length === 0 ? 'every check held' : misses;
        for (const m of misses) fail(`page: ${m}`);
      }

      // AgentActivity, from both sides.
      if ('activity' in step) {
        if (step.activity === null) {
          await sleep(600);
          const c = clientActivity().slice(beforeClient);
          const p = (await pageActivity()).slice(beforePage);
          if (c.length > 0) fail(`AgentActivity reached the client and must not have: ${JSON.stringify(c).slice(0, 300)}`);
          if (p.length > 0) fail(`AgentActivity fired in the page and must not have: ${JSON.stringify(p).slice(0, 300)}`);
          out.activity = 'none, as required';
        } else {
          const want = step.activity;
          const match = (e) => e?.target?.kind === want.kind && e?.target?.elementId === want.elementId;
          let c = [];
          let p = [];
          const deadline = Date.now() + 3000;
          do {
            c = clientActivity().slice(beforeClient).filter(match);
            p = (await pageActivity()).slice(beforePage).filter(match);
            if (c.length > 0 && p.length > 0) break;
            await sleep(100);
          } while (Date.now() < deadline);
          if (p.length === 0) fail(`no AgentActivity (${want.kind} on ${want.elementId}) fired in the page`);
          if (c.length === 0) fail(`no AgentActivity (${want.kind} on ${want.elementId}) reached the client over the relay`);
          out.activity = { client: c.length, page: p.length, event: (c[0] ?? p[0]) ? { action: (c[0] ?? p[0]).action, agentId: (c[0] ?? p[0]).agentId, target: (c[0] ?? p[0]).target } : null };
        }
      }
    } catch (e) {
      fail(`threw: ${String(e?.message ?? e).slice(0, 400)}`);
    }

    out.pass = out.problems.length === 0;
    out.ms = Date.now() - t0;
    return out;
  }

  async function domMisses(checks) {
    const misses = [];
    for (const c of checks) {
      const loc = page.locator(c.selector);
      const n = await loc.count();
      if ('count' in c) {
        if (n !== c.count) misses.push(`${c.selector}: ${n} element(s), expected ${c.count}`);
        continue;
      }
      if (n === 0) {
        misses.push(`${c.selector}: not on the page`);
        continue;
      }
      let got = (await loc.first().getAttribute(c.attr)) ?? '';
      // An aria-label check reads what a screen reader announces: the name AND the
      // description it points at. WCAG 2.5.3 (K19) moved ContentReaction's per-reaction
      // detail out of the name into aria-describedby; the counts are still announced.
      if (c.attr === 'aria-label' && 'contains' in c) {
        const described = await loc.first().evaluate((el) => (el.getAttribute('aria-describedby') ?? '')
          .split(/\s+/).filter(Boolean)
          .map((id) => el.ownerDocument.getElementById(id)?.textContent ?? '').join(' '));
        if (described) got = `${got} | ${described}`;
      }
      if ('equals' in c && got !== c.equals) misses.push(`${c.selector} ${c.attr}="${got}", expected "${c.equals}"`);
      if ('contains' in c && !got.includes(c.contains)) misses.push(`${c.selector} ${c.attr}="${got}", expected to contain "${c.contains}"`);
    }
    return misses;
  }
} catch (error) {
  result.errors.push(String(error?.stack ?? error));
} finally {
  stopped = true;
  if (browser) await browser.close().catch(() => {});
  if (relayServer) {
    relayServer.closeAllConnections?.();
    await new Promise((resolve) => relayServer.close(() => resolve()));
  }
}

result.timing.total_ms = Date.now() - started;
writeFileSync(resultPath, JSON.stringify(result, null, 1));
// A normal exit: V8 writes NODE_V8_COVERAGE only on one.
process.exit(0);

function sleep(ms) {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

// `a.b.0.c`, and `a.*.b` collects b from every element of a.
function pick(value, path) {
  const [head, ...rest] = path.split('.');
  if (value === null || value === undefined) return undefined;
  if (head === '*') return Array.isArray(value) ? value.map((v) => (rest.length ? pick(v, rest.join('.')) : v)) : undefined;
  const next = value[head];
  return rest.length ? pick(next, rest.join('.')) : next;
}
