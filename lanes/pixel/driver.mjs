// The `pixel` benchmark's driver (App\Lab\Pixel\PixelRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// The Fancy badge on a consumer's site, in the sidecar's headless browser.
// This process serves three host pages and a collector standing in for the
// fancy-heuristics ingestion host, all at http://pixel.localhost:<port>
// (Chromium resolves *.localhost to loopback). Every page loads the
// candidate's OWN global build, the file a consumer's <script> tag loads
// (job.bundle, from the fixture's node_modules), byte for byte:
//
//   /embed   the one-line embed: a floating badge, data-* configured, pointed
//            at /heuristics, analytics consent granted. The visitor clicks
//            "Start a trial".
//   /denied  the same embed with consent left out. The visitor clicks and leaves.
//   /styles  the three styles the docs page demos (badge, mark, beacon), each
//            placed in its own slot through the fancyPixelQ queue, with NO
//            endpoint: badge-only.
//
// The collector records every request with the phase it arrived in. The
// driver records FACTS; the lab judges them (App\Lab\Pixel\PixelChecks).
import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const SCRIPT = '/vendor/fancy-pixel.global.min.js';
const BUTTON = 'Start a trial';

const result = {
  version: null, bundle: null, browser: null, origin: null, coverage: null,
  observations: { requests: [] }, errors: [], timing: {},
};
const started = Date.now();
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
mkdirSync(join(job.out, 'coverage'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const sha256 = (bytes) => createHash('sha256').update(bytes).digest('hex');

// ------------------------------------------------------------- the candidate

const bundle = readFileSync(job.bundle);
result.version = JSON.parse(readFileSync(join(job.package, 'package.json'), 'utf8')).version ?? null;
result.bundle = { path: job.bundle, installed_sha256: sha256(bundle), served_sha256: null, served: 0 };

// Coverage: the bundle's source map names its sources relative to the package
// (../src/mount.ts, ../node_modules/@particle-academy/fancy-heuristics-js/...).
// A copy beside the run, with those resolved to absolute paths, lets
// loadedPackages map each function that ran to the package it came from. The
// copy is only read; the browser is served the installed file.
const map = JSON.parse(readFileSync(`${job.bundle}.map`, 'utf8'));
const base = resolve(dirname(job.bundle), map.sourceRoot ?? '');
map.sources = map.sources.map((s) => resolve(base, s));
delete map.sourceRoot;
writeFileSync(join(job.out, 'coverage', 'fancy-pixel.global.min.js'), bundle);
writeFileSync(join(job.out, 'coverage', 'fancy-pixel.global.min.js.map'), JSON.stringify(map));

// ---------------------------------------------------------------- the server

let phase = 'setup';
let origin = '';

const recorder = `<script>
window.__shown = [];
document.addEventListener('fancy-pixel:shown', function (e) {
  var d = e.detail || {};
  window.__shown.push({ style: d.style, mode: d.mode, siteKey: d.siteKey,
    host: !!(d.host && d.host.hasAttribute && d.host.hasAttribute('data-fancy-pixel')) });
});
</script>`;

const page = (title, body) => `<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>${title}</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
${recorder}
</head><body style="font-family: system-ui, sans-serif; margin: 2rem;">
${body}
</body></html>`;

const site = () => `<main><h1>Acme Analytics</h1><p>Dashboards for teams that ship.</p>
<button type="button" id="cta">${BUTTON}</button></main>`;

const pages = {
  '/embed': () => page('Acme: embed', `${site()}
<script src="${SCRIPT}" data-style="badge" data-mode="floating" data-site="lab-site" data-endpoint="${origin}/heuristics" data-consent="granted"></script>`),
  '/denied': () => page('Acme: no consent', `${site()}
<script src="${SCRIPT}" data-style="badge" data-mode="floating" data-site="lab-denied" data-endpoint="${origin}/heuristics"></script>`),
  '/styles': () => page('Acme: styles', `<main><h1>Badge styles</h1>
<section><h2>Badge</h2><div id="slot-badge"></div></section>
<section><h2>Mark</h2><div id="slot-mark"></div></section>
<section><h2>Beacon</h2><div id="slot-beacon"></div></section></main>
<script>
window.fancyPixelQ = window.fancyPixelQ || [];
['badge', 'mark', 'beacon'].forEach(function (s) {
  window.fancyPixelQ.push(['init', { style: s, mode: 'placed', target: '#slot-' + s, siteKey: 'lab-' + s }]);
});
</script>
<script src="${SCRIPT}"></script>`),
};

const server = createServer((req, res) => {
  const url = new URL(req.url ?? '/', 'http://x');
  if (req.method === 'POST' && url.pathname.startsWith('/heuristics/')) {
    const chunks = [];
    req.on('data', (c) => chunks.push(c));
    req.on('end', () => {
      const text = Buffer.concat(chunks).toString('utf8');
      let body = null;
      try { body = JSON.parse(text); } catch { body = { unparsed: text.slice(0, 500) }; }
      result.observations.requests.push({ phase, method: req.method, path: url.pathname, content_type: req.headers['content-type'] ?? null, body });
      res.writeHead(204).end();
    });
    return;
  }
  if (req.method === 'GET' && url.pathname === SCRIPT) {
    result.bundle.served_sha256 = sha256(bundle);
    result.bundle.served++;
    res.writeHead(200, { 'content-type': 'text/javascript; charset=utf-8', 'cache-control': 'no-store' }).end(bundle);
    return;
  }
  if (req.method === 'GET' && url.pathname === `${SCRIPT}.map`) {
    res.writeHead(200, { 'content-type': 'application/json' }).end(readFileSync(`${job.bundle}.map`));
    return;
  }
  if (req.method === 'GET' && pages[url.pathname]) {
    res.writeHead(200, { 'content-type': 'text/html; charset=utf-8', 'cache-control': 'no-store' }).end(pages[url.pathname]());
    return;
  }
  if (url.pathname === '/favicon.ico') {
    res.writeHead(204).end();
    return;
  }
  // Anything else (a source map request included) is recorded: nothing else should be asked for.
  result.observations.requests.push({ phase, method: req.method, path: url.pathname, content_type: req.headers['content-type'] ?? null, body: null });
  res.writeHead(404).end();
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
origin = `http://${job.host}:${server.address().port}`;
result.origin = origin;

// ---------------------------------------------------------------- the browser

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});
result.browser = browser.version();
const coverage = [];
const shown = [];

const requestsIn = (p) => result.observations.requests.filter((q) => q.phase === p);
const until = async (test, ms = 10_000) => {
  const deadline = Date.now() + ms;
  while (Date.now() < deadline) {
    if (test()) return true;
    await sleep(100);
  }
  return false;
};

async function visit(name, path) {
  phase = name;
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const tab = await context.newPage();
  const errors = [];
  tab.on('pageerror', (err) => errors.push(String(err?.message ?? err).slice(0, 300)));
  tab.on('console', (msg) => { if (msg.type() === 'error') errors.push(msg.text().slice(0, 300)); });
  await tab.coverage.startJSCoverage({ resetOnNavigation: false });
  await tab.goto(`${origin}${path}`, { waitUntil: 'load' });
  return { context, tab, errors };
}

async function leave(visit, name) {
  await visit.tab.screenshot({ path: join(job.out, 'screenshots', `${name}.png`), fullPage: true }).catch(() => null);
  shown.push(...(await visit.tab.evaluate(() => window.__shown ?? []).catch(() => [])));
  coverage.push(...(await visit.tab.coverage.stopJSCoverage().catch(() => [])));
  // Closing the context fires pagehide, which is when a collector flushes.
  await visit.context.close();
}

const visibleBeacon = (p, site) => () => requestsIn(p).some((q) => q.path === '/heuristics/pixel' && q.body?.siteKey === site && q.body?.visible === true);

try {
  // ---- 1. the consented embed
  const embed = await visit('embed', '/embed');
  await embed.tab.waitForFunction(() => document.querySelector('[data-fancy-pixel]')?.shadowRoot?.querySelector('.fp-badge') != null, null, { timeout: 15_000 });
  await until(visibleBeacon('embed', 'lab-site'));
  const e = await embed.tab.evaluate(() => {
    const hosts = [...document.querySelectorAll('[data-fancy-pixel]')];
    const host = hosts[0];
    const root = host?.shadowRoot ?? null;
    const chip = root?.querySelector('.fp-badge');
    const box = chip?.getBoundingClientRect();
    const link = root?.querySelector('a');
    return {
      hosts: hosts.length,
      style: host?.getAttribute('data-fancy-pixel-style') ?? null,
      mode: host?.getAttribute('data-fancy-pixel-mode') ?? null,
      shadow: root ? root.mode : null,
      width: box?.width ?? 0,
      height: box?.height ?? 0,
      in_viewport: box ? box.top >= 0 && box.left >= 0 && box.bottom <= innerHeight && box.right <= innerWidth : false,
      label: link?.getAttribute('aria-label') ?? null,
      text: (chip?.innerText ?? '').replace(/\s+/g, ' ').trim(),
      name: root?.querySelector('.fp-name')?.textContent ?? null,
    };
  });
  writeFileSync(join(job.out, 'embed.html'), await embed.tab.content());
  await embed.tab.getByRole('button', { name: BUTTON }).click();
  await until(() => requestsIn('embed').some((q) => q.path === '/heuristics/collect' && (q.body?.events ?? []).some((ev) => ev.name === 'ui.activate')));
  result.observations.embed = { hosts: e.hosts, style: e.style, mode: e.mode, shadow: e.shadow, width: e.width, height: e.height,
    in_viewport: e.in_viewport, page_errors: embed.errors };
  result.observations.wordmark = { text: e.text, name: e.name };
  result.observations.labels = { embed: e.label };
  await leave(embed, 'embed');
  await sleep(500);

  // ---- 2. the embed with no consent
  const denied = await visit('denied', '/denied');
  result.observations.denied = { clicked: false, left: false };
  await until(visibleBeacon('denied', 'lab-denied'));
  await denied.tab.getByRole('button', { name: BUTTON }).click();
  result.observations.denied.clicked = true;
  // Longer than the collector's flush interval (1.5 s), then leave the page.
  await sleep(2500);
  result.observations.denied.page_errors = denied.errors;
  await leave(denied, 'denied');
  result.observations.denied.left = true;
  await sleep(1000);

  // ---- 3. the three styles, badge-only
  const styles = await visit('styles', '/styles');
  await styles.tab.waitForFunction(() => document.querySelectorAll('[data-fancy-pixel]').length >= 3, null, { timeout: 15_000 }).catch(() => null);
  const s = await styles.tab.evaluate(() => Object.fromEntries(['badge', 'mark', 'beacon'].map((style) => {
    const slot = document.getElementById(`slot-${style}`);
    const host = slot?.querySelector('[data-fancy-pixel]') ?? null;
    if (!host) return [style, null];
    const root = host.shadowRoot;
    const link = root?.querySelector('a');
    const box = root?.querySelector('.fp-badge, .fp-mark, .fp-beacon')?.getBoundingClientRect();
    return [style, {
      style: host.getAttribute('data-fancy-pixel-style'),
      in_slot: host.parentElement === slot && host.getAttribute('data-fancy-pixel-mode') === 'placed',
      width: box?.width ?? 0,
      height: box?.height ?? 0,
      text: (link?.innerText ?? '').replace(/\s+/g, ' ').trim(),
      glyph: root?.querySelector('svg') != null,
      dot: root?.querySelector('.fp-dot') != null,
      ring: root?.querySelector('.fp-pulse-ring') != null,
      href: link?.getAttribute('href') ?? null,
      label: link?.getAttribute('aria-label') ?? null,
    }];
  })));
  for (const style of ['badge', 'mark', 'beacon']) {
    if (s[style]) {
      result.observations.labels[style] = s[style].label;
      delete s[style].label;
    }
  }
  result.observations.styles = Object.fromEntries(Object.entries(s).filter(([, v]) => v !== null));
  result.observations.styles_page_errors = styles.errors;
  await sleep(2500);
  await leave(styles, 'styles');
  await sleep(500);

  result.observations.shown = shown;
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
  result.observations.shown = shown;
} finally {
  await browser.close().catch(() => null);
  server.close();
  result.coverage = loadedPackages(coverage, {
    resolveScript: (url) => {
      try {
        return new URL(url).pathname === SCRIPT ? join(job.out, 'coverage', 'fancy-pixel.global.min.js') : null;
      } catch {
        return null;
      }
    },
  });
  result.timing.total_ms = Date.now() - started;
  write();
}
