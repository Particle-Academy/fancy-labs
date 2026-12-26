// The `template-builder-v1` benchmark's driver (App\Lab\Template\TemplateBuilderRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// A person builds a quote template from nothing in @particle-academy/fancy-template-ui,
// in the sidecar's headless browser, only through the package's `data-ftb-*`
// handles and react-fancy's own:
//
//   1. the builder opens with the host's required-once "Quote totals" block, which
//      cannot be removed and is not offered a second time;
//   2. page: A4, a letterhead header (text + a field chip) and a footer with
//      page-number chips;
//   3. a heading with a field chip, rich text with two field chips, a picture
//      from the host's picker;
//   4. a repeating section over the line items, a page each, holding a heading
//      and a text block built from the item's fields;
//   5. the totals block is moved to the end WITH THE KEYBOARD;
//   6. the exact preview settles; its page images are fetched and hashed;
//   7. staged proposals (as a bridge would hand them over) change nothing until
//      a person presses Accept, and Reject applies nothing;
//   8. the saved template is rendered again directly by the host, with no
//      builder involved (POST /verify): its page count and page hashes are
//      what the preview showed;
//   9. the saved template is reopened in a fresh builder, which must emit no
//      change and compile to the identical document.
//
// The front serves the built app and proxies /preview, /pages and /verify to
// `php -S` on the template host. The driver records FACTS; the lab judges them
// (App\Lab\Template\TemplateBuilderChecks).
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { createServer, request as httpRequest } from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { steps: [], observations: {}, coverage: null, errors: [], console: [], browser: null, timing: {} };
const coverageEntries = [];
const started = Date.now();
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((resolve, reject) => {
  const s = createNetServer();
  s.once('error', reject);
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
});

// --------------------------------------------------------------- the backend

function httpJson(port, method, path, body) {
  return new Promise((resolve, reject) => {
    const data = body === undefined ? null : Buffer.from(JSON.stringify(body));
    const req = httpRequest({ host: '127.0.0.1', port, path, method,
      headers: { Accept: 'application/json', ...(data ? { 'Content-Type': 'application/json', 'Content-Length': data.length } : {}) } }, (res) => {
      const chunks = [];
      res.on('data', (c) => chunks.push(c));
      res.on('end', () => {
        const buf = Buffer.concat(chunks);
        resolve({ status: res.statusCode, buf, json: () => JSON.parse(buf.toString('utf8')) });
      });
    });
    req.on('error', reject);
    req.setTimeout(120_000, () => req.destroy(new Error('timeout')));
    if (data) req.write(data);
    req.end();
  });
}

async function startBackend() {
  const port = await freePort();
  const command = job.start.command.map((part) => part.replace('{port}', String(port)));
  const child = spawn(command[0], command.slice(1), { cwd: job.start.cwd, env: job.start.env, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true });
  let out = '';
  child.stdout.on('data', (d) => { out += d; });
  child.stderr.on('data', (d) => { out += d; });
  const exited = new Promise((r) => child.once('exit', (code) => r(code)));
  const deadline = Date.now() + 60_000;
  while (Date.now() < deadline) {
    if (child.exitCode !== null) throw new Error(`the host exited ${child.exitCode}: ${out.slice(-800)}`);
    const status = await httpJson(port, 'GET', '/lab/health').then((r) => r.status).catch(() => 0);
    if (status === 200) return { port, child, exited, logs: () => out };
    await sleep(150);
  }
  child.kill();
  throw new Error(`the host did not start: ${out.slice(-800)}`);
}

async function stopBackend(backend) {
  if (!backend?.child) return;
  backend.child.kill();
  await Promise.race([backend.exited, sleep(5_000)]);
}

// ------------------------------------------------------------------ the front

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.map': 'application/json', '.svg': 'image/svg+xml' };

function frontHandler(getBackendPort) {
  return (req, res) => {
    const path = new URL(req.url, 'http://front').pathname;
    if (req.method === 'GET' && (path === '/' || path === '/index.html' || path.startsWith('/assets/'))) {
      const file = normalize(join(job.dist, path === '/' ? 'index.html' : path));
      if (!file.startsWith(normalize(job.dist)) || !existsSync(file)) {
        res.writeHead(404);
        return res.end();
      }
      res.writeHead(200, { 'Content-Type': TYPES[extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
      return res.end(readFileSync(file));
    }
    const upstream = httpRequest({ host: '127.0.0.1', port: getBackendPort(), path: req.url, method: req.method, headers: req.headers }, (up) => {
      res.writeHead(up.statusCode ?? 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', () => {
      res.writeHead(502, { 'Content-Type': 'application/json' });
      res.end('{"code":"BACKEND_UNREACHABLE"}');
    });
    req.pipe(upstream);
  };
}

// ------------------------------------------------------------------ helpers

let page;
const lab = (expr) => page.evaluate(expr);

async function step(name, fn) {
  const t = Date.now();
  try {
    const facts = (await fn()) ?? {};
    result.steps.push({ name, ok: true, ms: Date.now() - t, ...facts });
  } catch (error) {
    result.steps.push({ name, ok: false, ms: Date.now() - t, error: String(error?.message ?? error).slice(0, 600) });
    await page.screenshot({ path: join(job.out, 'screenshots', `${name}.png`), fullPage: true }).catch(() => null);
  }
}

const click = async (selector) => {
  const el = page.locator(selector).first();
  await el.waitFor({ state: 'visible', timeout: 15_000 });
  await el.click();
};

/** The ids of the blocks in a list, top to bottom. */
const order = (parent = 'root') => page.$$eval(`[data-ftb-list="${parent}"] [data-react-fancy-reorderable-grid-item]`, (cells, p) =>
  cells.filter((c) => c.closest('[data-ftb-list]')?.getAttribute('data-ftb-list') === p).map((c) => ({
    id: c.getAttribute('data-reorderable-id'),
    type: c.querySelector('[data-ftb-type]')?.getAttribute('data-ftb-type') ?? null,
  })), parent);

async function addBlock(type, parent = 'root') {
  const before = new Set((await order(parent)).map((b) => b.id));
  await click(`[data-ftb-add-trigger="${parent}"]`);
  await click(`[data-ftb-add="${type}"]`);
  await page.waitForFunction(([p, n]) => document.querySelectorAll(`[data-ftb-list="${p}"] [data-react-fancy-reorderable-grid-item]`).length > n || document.querySelector(`[data-ftb-empty="${p}"]`) === null,
    [parent, before.size], { timeout: 10_000 }).catch(() => null);
  await sleep(150);
  const added = (await order(parent)).find((b) => !before.has(b.id));
  if (!added) throw new Error(`adding ${type} to ${parent} added no block`);
  return added.id;
}

async function select(id) {
  await click(`[data-ftb-select="${id}"]`);
  await page.locator(`[data-ftb-block-settings="${id}"]`).waitFor({ timeout: 10_000 });
}

/** Replace a rich-text field's content with typed text. */
async function typeInto(handle, text) {
  const content = page.locator(`[data-ftb-rich="${handle}"] [data-react-fancy-editor-content]`).first();
  await content.waitFor({ timeout: 10_000 });
  await content.click();
  await page.keyboard.press('Control+A');
  await page.keyboard.press('Backspace');
  if (text) await page.keyboard.type(text, { delay: 5 });
}

/** Put the caret at the end of a field and insert a field chip through the picker. */
async function chip(handle, token) {
  const content = page.locator(`[data-ftb-rich="${handle}"] [data-react-fancy-editor-content]`).first();
  await content.click();
  await page.keyboard.press('Control+End');
  await click(`[data-ftb-rich="${handle}"] [data-ftb-field-picker]`);
  await click(`[data-ftb-field="${token}"]`);
  await sleep(150);
}

/** Type at the end of a field, entering it first (a picker leaves focus outside). */
async function typeAtEnd(handle, text) {
  const content = page.locator(`[data-ftb-rich="${handle}"] [data-react-fancy-editor-content]`).first();
  await content.click();
  await page.keyboard.press('Control+End');
  await page.keyboard.type(text, { delay: 5 });
}

async function tab(label) {
  await page.getByRole('tab', { name: label }).first().click();
  await sleep(150);
}

const saved = () => lab(() => window.__tb.template);

// ------------------------------------------------------------------- the run

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});
result.browser = browser.version();
let backend = null;
let backendPort = 0;
const front = createServer(frontHandler(() => backendPort));
const frontPort = await freePort();
await new Promise((r) => front.listen(frontPort, '127.0.0.1', r));
const origin = `http://127.0.0.1:${frontPort}`;

try {
  backend = await startBackend();
  backendPort = backend.port;
  const context = await browser.newContext({ viewport: { width: 1600, height: 1000 } });
  page = await context.newPage();
  await page.coverage.startJSCoverage({ resetOnNavigation: false });
  page.on('console', (m) => { if (m.type() === 'error') result.console.push(m.text().slice(0, 300)); });
  page.on('pageerror', (e) => result.console.push(String(e?.message ?? e).slice(0, 300)));
  await page.goto(origin + '/', { waitUntil: 'networkidle' });

  const ids = {};

  await step('opens', async () => {
    await page.locator('[data-ftb-builder="lab-quote"]').waitFor({ timeout: 20_000 });
    const blocks = await order();
    ids.totals = blocks.find((b) => b.type === 'host:acme:totals')?.id ?? null;
    const removeDisabled = ids.totals ? await page.locator(`[data-ftb-remove="${ids.totals}"]`).isDisabled() : null;
    await click('[data-ftb-add-trigger="root"]');
    const offeredAgain = (await page.locator('[data-ftb-add="host:acme:totals"]').count()) > 0;
    await page.keyboard.press('Escape');
    await sleep(150);
    return { blocks: blocks.map((b) => b.type), totals: ids.totals, removeDisabled, offeredAgain,
      handles: { builder: true, list: (await page.locator('[data-ftb-block-list]').count()) > 0, preview: (await page.locator('[data-ftb-preview]').count()) > 0 } };
  });

  await step('page', async () => {
    await tab('Page');
    await page.locator('[data-ftb-page] select').first().selectOption('a4');
    await typeInto('band:header:left', 'Acme Engines Ltd');
    await typeInto('band:header:right', 'Quote ');
    await chip('band:header:right', 'quote.number');
    await typeInto('band:footer:center', 'Page ');
    await chip('band:footer:center', '$page');
    await typeAtEnd('band:footer:center', ' of ');
    await chip('band:footer:center', '$pages');
    await tab('Block');
    const t = await saved();
    return { page: t?.document?.page ?? null };
  });

  await step('blocks', async () => {
    ids.heading = await addBlock('heading');
    await select(ids.heading);
    await typeInto(`${ids.heading}:runs`, 'Quote ');
    await chip(`${ids.heading}:runs`, 'quote.number');

    ids.text = await addBlock('text');
    await select(ids.text);
    await typeInto(`${ids.text}:paras`, 'Dear ');
    await chip(`${ids.text}:paras`, 'customer.name');
    await typeAtEnd(`${ids.text}:paras`, ', here is the quote you asked for. {{ not a field }}');

    ids.image = await addBlock('image');
    await select(ids.image);
    await click(`[data-ftb-pick-image="${ids.image}"]`);
    await sleep(200);
    return { ids: { ...ids } };
  });

  await step('repeat', async () => {
    ids.repeat = await addBlock('repeat');
    await select(ids.repeat);
    await page.locator(`[data-ftb-block-settings="${ids.repeat}"] select`).first().selectOption('lines');
    await page.locator(`[data-ftb-block-settings="${ids.repeat}"] [role="switch"]`).first().click();
    ids.itemHeading = await addBlock('heading', ids.repeat);
    await select(ids.itemHeading);
    await typeInto(`${ids.itemHeading}:runs`, '');
    await chip(`${ids.itemHeading}:runs`, 'item.title');
    ids.itemText = await addBlock('text', ids.repeat);
    await select(ids.itemText);
    await typeInto(`${ids.itemText}:paras`, '');
    await chip(`${ids.itemText}:paras`, 'item.body');
    await typeAtEnd(`${ids.itemText}:paras`, ' Amount: ');
    await chip(`${ids.itemText}:paras`, 'item.amount');
    return { inRepeat: (await order(ids.repeat)).map((b) => b.type) };
  });

  await step('keyboard-move', async () => {
    const before = (await order()).map((b) => b.type);
    const cell = page.locator(`[data-reorderable-id="${ids.totals}"]`).first();
    await cell.focus();
    await page.keyboard.press(' ');
    await page.keyboard.press('End');
    await page.keyboard.press(' ');
    await sleep(300);
    return { before, after: (await order()).map((b) => b.type) };
  });

  await step('exact-preview', async () => {
    // Settle: no new preview request for 2.5 s after the last edit.
    let last = -1;
    for (let i = 0; i < 60; i++) {
      const n = await lab(() => window.__tb.previews.length);
      if (n === last && n > 0) break;
      last = n;
      await sleep(2_500);
    }
    const previews = await lab(() => window.__tb.previews);
    const latest = previews.at(-1) ?? null;
    const mode = await page.locator('[data-ftb-preview]').getAttribute('data-mode');
    const shown = await page.$$eval('[data-ftb-preview] img', (imgs) => imgs.map((i) => i.getAttribute('src')));
    const hashes = [];
    if (latest) {
      for (let p = 1; p <= latest.count; p++) {
        const r = await httpJson(backendPort, 'GET', `/pages/${latest.key}/${p}.png?scale=1`);
        hashes.push(r.status === 200 ? createHash('sha256').update(r.buf).digest('hex') : `HTTP ${r.status}`);
      }
    }
    await page.screenshot({ path: join(job.out, 'screenshots', 'builder.png'), fullPage: true }).catch(() => null);
    return { mode, previews: previews.length, count: latest?.count ?? null, key: latest?.key ?? null, hashes, shown: shown.length };
  });

  await step('pending', async () => {
    const t0 = await saved();
    const changes0 = await lab(() => window.__tb.changes);
    await lab(() => window.__tb.setPending([
      { id: 'agent-accent', op: { t: 'set_page', patch: { accent: '#AA3300' } }, actor: { kind: 'agent', name: 'Lab agent' } },
      { id: 'agent-break', op: { t: 'insert', node: { id: 'agent-break-node', type: 'pageBreak', parent: null, order: '0', props: {} } }, actor: { kind: 'agent', name: 'Lab agent' } },
    ]));
    await page.locator('[data-ftb-pending="agent-accent"]').waitFor({ timeout: 10_000 });
    await sleep(500);
    const whileStaged = { changes: await lab(() => window.__tb.changes), accent: (await saved())?.editor?.page?.accent ?? null };
    await click('[data-ftb-reject="agent-break"]');
    await sleep(300);
    const afterReject = { changes: await lab(() => window.__tb.changes), hasBreakNode: Boolean((await saved())?.editor?.tree?.nodes?.['agent-break-node']) };
    await click('[data-ftb-accept="agent-accent"]');
    await sleep(500);
    const t1 = await saved();
    return {
      before: { changes: changes0, accent: t0?.editor?.page?.accent ?? null },
      whileStaged, afterReject,
      afterAccept: { changes: await lab(() => window.__tb.changes), accent: t1?.editor?.page?.accent ?? null, hasBreakNode: Boolean(t1?.editor?.tree?.nodes?.['agent-break-node']) },
      accepted: await lab(() => window.__tb.accepted), rejected: await lab(() => window.__tb.rejected),
    };
  });

  // The accent change re-renders: let the preview settle again before saving.
  await sleep(3_000);
  const template = await saved();
  const data = await lab(() => window.__tb.data ?? null);
  result.observations.template = template;
  result.observations.data = data;

  await step('verify', async () => {
    const r = await httpJson(backendPort, 'POST', '/verify', { template, data });
    const body = r.json();
    result.observations.verify = body;
    const previews = await lab(() => window.__tb.previews);
    const latest = previews.at(-1) ?? null;
    const hashes = [];
    if (latest) {
      for (let p = 1; p <= latest.count; p++) {
        const pg = await httpJson(backendPort, 'GET', `/pages/${latest.key}/${p}.png?scale=1`);
        hashes.push(pg.status === 200 ? createHash('sha256').update(pg.buf).digest('hex') : `HTTP ${pg.status}`);
      }
    }
    return { status: r.status, count: body.count ?? null, previewCount: latest?.count ?? null, pages: body.pages ?? [], previewPages: hashes, inspect: body.inspect ?? null, error: body.error ?? null };
  });

  await step('reopen', async () => {
    await page.goto(origin + '/?reopen', { waitUntil: 'networkidle' });
    await page.locator('[data-ftb-builder="lab-quote"]').waitFor({ timeout: 20_000 });
    await sleep(2_000);
    const changes = await lab(() => window.__tb.changes);
    const recompiled = await lab(() => window.__tb.recompiled());
    const drift = (await page.locator('[data-ftb-drift]').count()) > 0;
    return { changes, drift, identical: JSON.stringify(recompiled) === JSON.stringify(template?.document ?? null) };
  });

  coverageEntries.push(...(await page.coverage.stopJSCoverage().catch(() => [])));
  await context.close();
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  await stopBackend(backend);
  await browser.close().catch(() => null);
  front.close();
  result.coverage = loadedPackages(coverageEntries, {
    resolveScript: (url) => {
      try {
        const path = new URL(url).pathname;
        return path.startsWith('/assets/') ? join(job.dist, path) : null;
      } catch {
        return null;
      }
    },
  });
  result.timing.total_ms = Date.now() - started;
  write();
}
