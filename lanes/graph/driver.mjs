// The `graph` benchmark's driver (App\Lab\Graph\GraphRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// fancy-graph's built-in views in the sidecar's headless browser, as a
// consumer's app uses them: this process serves the fixture's Vite build
// (lanes/graph/app, built against the candidate) at http://graph.localhost:<port>
// and drives every preset, 2D and 3D, through the view's own handle and its
// data-fancy-graph* attributes, with the real mouse where a person would click.
//
// The driver records FACTS. Every expectation lives in App\Lab\Graph\GraphChecks,
// computed from the same data file the app renders (lanes/graph/app/data.json),
// never from what fancy-graph answered.
import { createReadStream, existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { extname, join, normalize, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { version: null, browser: null, origin: null, coverage: null, presets: null, observations: { views: {} }, page_errors: [], console_errors: [], errors: [], timing: {} };
const started = Date.now();
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));
result.version = JSON.parse(readFileSync(join(job.package, 'package.json'), 'utf8')).version ?? null;

// ---------------------------------------------------------------- the server

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8', '.css': 'text/css', '.map': 'application/json', '.json': 'application/json', '.svg': 'image/svg+xml' };
const dist = resolve(job.dist);
const server = createServer((req, res) => {
  const url = new URL(req.url ?? '/', 'http://x');
  const path = url.pathname === '/' ? '/index.html' : url.pathname;
  const file = normalize(join(dist, path));
  if (!file.startsWith(dist) || !existsSync(file) || !statSync(file).isFile()) {
    res.writeHead(url.pathname === '/favicon.ico' ? 204 : 404).end();
    return;
  }
  res.writeHead(200, { 'content-type': TYPES[extname(file)] ?? 'application/octet-stream', 'cache-control': 'no-store' });
  createReadStream(file).pipe(res);
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const origin = `http://${job.host}:${server.address().port}`;
result.origin = origin;

// ---------------------------------------------------------------- the browser

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
  args: ['--enable-unsafe-swiftshader'],
});
result.browser = browser.version();
const page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
page.on('pageerror', (e) => result.page_errors.push(String(e?.message ?? e).slice(0, 300)));
page.on('console', (m) => { if (m.type() === 'error') result.console_errors.push(m.text().slice(0, 300)); });
await page.coverage.startJSCoverage({ resetOnNavigation: false });

const T = 'n4';     // the node the driver picks, steps from and focuses: it has a parent, children and no cross link
const HTML = 'n7';  // the node whose label is markup

const attrs = () => page.evaluate(() => {
  const r = document.querySelector('[data-fancy-graph]');
  const a = (n) => r?.getAttribute(`data-fancy-graph-${n}`) ?? null;
  return { renderer: a('renderer'), preset: a('preset'), theme: a('theme'), nodes: a('node-count'), links: a('link-count'), selected: a('selected'), focused: a('focused') };
});

// Pixels the view actually drew: copy its canvas onto a 2D canvas and count the
// pixels that differ from the corner (the background), and read the corner.
const pixels = () => page.evaluate(() => {
  const src = document.querySelector('[data-fancy-graph] canvas');
  if (!src) return null;
  const c = document.createElement('canvas');
  c.width = 200;
  c.height = 140;
  const g = c.getContext('2d');
  g.drawImage(src, 0, 0, 200, 140);
  const d = g.getImageData(0, 0, 200, 140).data;
  const bg = [d[0], d[1], d[2]];
  let drawn = 0;
  for (let i = 0; i < d.length; i += 4) if (Math.abs(d[i] - bg[0]) + Math.abs(d[i + 1] - bg[1]) + Math.abs(d[i + 2] - bg[2]) > 30) drawn++;
  return { corner: bg, drawn, total: 200 * 140 };
});

// The colour each node is painted, read off the canvas at the node's own screen
// centre, as each type's most common colour across its nodes (an overlapping
// link or neighbour then cannot decide it).
const typeColours = () => page.evaluate(() => {
  const src = document.querySelector('[data-fancy-graph] canvas');
  if (!src) return null;
  const rect = src.getBoundingClientRect();
  const c = document.createElement('canvas');
  c.width = src.width;
  c.height = src.height;
  const g = c.getContext('2d');
  g.drawImage(src, 0, 0);
  const sx = src.width / rect.width;
  const sy = src.height / rect.height;
  const byType = {};
  for (const n of window.__lab.data.nodes) {
    const p = window.__lab.handle.screenPosition(n.id);
    if (!p) continue;
    const x = Math.round(p.x * sx);
    const y = Math.round(p.y * sy);
    if (x < 0 || y < 0 || x >= c.width || y >= c.height) continue;
    const d = g.getImageData(x, y, 1, 1).data;
    const key = [d[0], d[1], d[2]].map((v) => Math.round(v / 24) * 24).join(',');
    ((byType[n.group] ??= {})[key] ??= { n: 0, rgb: [d[0], d[1], d[2]] }).n++;
  }
  return Object.fromEntries(Object.entries(byType).map(([t, counts]) => {
    const top = Object.values(counts).sort((a, b) => b.n - a.n)[0];
    return [t, { rgb: top.rgb, of: Object.values(counts).reduce((s, v) => s + v.n, 0), votes: top.n }];
  }));
});

const labels = () => page.evaluate(() => [...document.querySelectorAll('[data-fancy-graph-label]')]
  .filter((e) => e.style.display !== 'none' && e.getAttribute('data-fancy-graph-label'))
  .map((e) => ({ id: e.getAttribute('data-fancy-graph-label'), text: e.textContent })));
const markupInLabels = () => page.evaluate(() => document.querySelectorAll('[data-fancy-graph-labels] b, [data-fancy-graph-labels] i, [data-fancy-3d-overlay-root] b, [data-fancy-3d-overlay-root] i').length);

// Public handle observations only. The expected members, lens choices and
// recency date come from the lab's input, never the candidate's answers.
async function cosmosLenses() {
  try {
    const defaults = await page.evaluate(() => {
      const h = window.__lab.handle;
      const m = h.getMeta();
      const s = h.getState();
      const root = document.querySelector('[data-fancy-graph]');
      return {
        node_ids: [...m.ids],
        counts: { nodes: s.nodeCount, links: s.linkCount, synthetic_nodes: s.syntheticNodeCount, synthetic_links: s.syntheticLinkCount },
        root_counts: Object.fromEntries(['nodes', 'links', 'synthetic_nodes', 'synthetic_links'].map((key) => {
          const name = { nodes: 'node', links: 'link', synthetic_nodes: 'synthetic-node', synthetic_links: 'synthetic-link' }[key];
          return [key, Number(root?.getAttribute(`data-fancy-graph-${name}-count`) ?? 'unobserved')];
        })),
        clusters: h.getClusters().map((c) => ({ id: c.id, members: c.members.map((i) => m.ids[i]) })),
        cores: m.galaxies.map((g) => ({ id: m.ids[g.core], galaxy: g.key, synthetic: m.bodies[g.core].synthetic, position: h.positionOf(m.ids[g.core]) })),
        links: window.__lab.prepared().links,
        gravity: [...m.gravity],
        systems: m.bodies.flatMap((b, i) => b.kind === 0
          ? [{ id: m.ids[i], synthetic: b.synthetic, position: h.positionOf(m.ids[i]) }] : []),
      };
    });
    defaults.search_matches = {};
    const inputTypes = await page.evaluate(() => [...new Set(window.__lab.data.nodes.map((n) => n.group))].sort());
    for (const query of [...inputTypes, 'n4']) {
      await page.evaluate((search) => window.__lab.mount('3d', 'cosmos', { theme: 'dark', search }), query);
      defaults.search_matches[query] = await page.evaluate(() => window.__lab.handle.getState().matches);
    }
    await page.evaluate(() => window.__lab.mount('3d', 'cosmos', { theme: 'dark', cosmos: { galaxies: false } }));
    const disabled = await page.evaluate(() => ({ clusters: window.__lab.handle.getClusters() }));
    await page.screenshot({ path: join(job.out, 'screenshots', '3d-cosmos-no-galaxies.png') });
    await page.evaluate(() => window.__lab.mount('3d', 'cosmos', {
      theme: 'dark', cosmos: { galaxies: { by: { field: 'type' } } },
    }));
    const galaxies = await page.evaluate(() => {
      const h = window.__lab.handle;
      const ids = h.getMeta().ids;
      return { clusters: h.getClusters().map((c) => ({ id: c.id, members: c.members.map((i) => ids[i]) })) };
    });
    await page.screenshot({ path: join(job.out, 'screenshots', '3d-cosmos-galaxies.png') });
    await page.evaluate(() => {
      const at = window.__lab.data.nodes.find((n) => n.id === 'n39').data.at;
      return window.__lab.mount('3d', 'cosmos', {
        theme: 'dark',
        cosmos: {
          constellations: [{ id: 'projects', label: 'Projects', match: { field: 'type', value: 'project' } }],
          comets: { field: 'at', within: '1d', now: new Date(Date.parse(at) + 12 * 60 * 60 * 1000).toISOString() },
        },
      });
    });
    const configured = await page.evaluate(() => {
      const h = window.__lab.handle;
      const m = h.getMeta();
      return {
        constellations: h.getConstellations(),
        comets: m.bodies.flatMap((b, i) => b.tail > 0
          ? [{ id: m.ids[i], tail: b.tail, position: h.positionOf(m.ids[i]) }] : []),
      };
    });
    // Pause through the public API, then compare actual canvas bytes with
    // each lens layer hidden/shown. Metadata alone cannot prove it drew.
    await page.evaluate(() => window.__lab.handle.setPaused(true));
    await page.evaluate(() => window.__lab.frames(5));
    configured.paint = {};
    configured.paint_stable = {};
    for (const [name, layer] of [['comets', 'comets'], ['constellations', 'constellation:projects']]) {
      const off = await page.evaluate((id) => window.__lab.handle.setLayer(id, false), layer);
      await page.evaluate(() => window.__lab.frames(3));
      const stable = await page.evaluate(() => {
        window.__lab.handle.renderFrame(0);
        const src = document.querySelector('[data-fancy-graph] canvas');
        const canvas = document.createElement('canvas');
        canvas.width = src.width; canvas.height = src.height;
        const context = canvas.getContext('2d');
        context.drawImage(src, 0, 0);
        window.__graphLayerPixels = context.getImageData(0, 0, src.width, src.height).data;
        window.__lab.handle.renderFrame(0);
        context.drawImage(src, 0, 0);
        const after = context.getImageData(0, 0, src.width, src.height).data;
        const before = window.__graphLayerPixels;
        let changed = 0;
        for (let i = 0; i < after.length; i++) if (after[i] !== before[i]) changed++;
        return changed;
      });
      const on = await page.evaluate((id) => window.__lab.handle.setLayer(id, true), layer);
      await page.evaluate(() => window.__lab.frames(3));
      configured.paint_stable[name] = stable;
      configured.paint[name] = off && on ? await page.evaluate(() => {
        window.__lab.handle.renderFrame(0);
        const src = document.querySelector('[data-fancy-graph] canvas');
        const canvas = document.createElement('canvas');
        canvas.width = src.width; canvas.height = src.height;
        const context = canvas.getContext('2d');
        context.drawImage(src, 0, 0);
        const after = context.getImageData(0, 0, src.width, src.height).data;
        const before = window.__graphLayerPixels;
        let changed = 0;
        for (let i = 0; i < after.length; i += 4) {
          if (after[i] !== before[i] || after[i + 1] !== before[i + 1] || after[i + 2] !== before[i + 2]) changed++;
        }
        delete window.__graphLayerPixels;
        return changed;
      }) : 0;
    }
    configured.labels = await page.locator('[data-fancy-graph-constellation-label]:visible').allTextContents();
    const accepted = await page.evaluate(() => window.__lab.handle.selectConstellation('projects', { source: 'agent' }));
    await page.evaluate(() => window.__lab.frames(8));
    configured.constellation_selected = accepted && await page.evaluate(() => window.__lab.handle.getState().constellation === 'projects');
    await page.screenshot({ path: join(job.out, 'screenshots', '3d-cosmos-lenses.png') });
    return { default: defaults, disabled, galaxies, configured };
  } catch (error) {
    return { error: String(error?.message ?? error).slice(0, 500) };
  }
}

async function view(kind, preset) {
  const key = `${kind}:${preset}`;
  const o = {};
  const dark = kind === '3d';
  const first = dark ? 'dark' : 'light';
  const second = dark ? 'light' : 'dark';
  try {
    // ---- render
    await page.evaluate(([k, p, t]) => window.__lab.mount(k, p, { theme: t }), [kind, preset, first]);
    o.mounted = { attrs: await attrs(), pixels: await pixels() };
    o.colours = await typeColours();
    await page.screenshot({ path: join(job.out, 'screenshots', `${kind}-${preset}.png`) });

    // ---- pick and select with the real mouse
    const at = await page.evaluate((id) => window.__lab.handle.screenPosition(id), T);
    o.pick = { at, selected: null, selections: [] };
    if (at) {
      await page.mouse.click(at.x, at.y);
      await page.evaluate(() => window.__lab.frames(5));
      o.pick.selected = (await attrs()).selected;
      o.pick.selections = await page.evaluate(() => window.__lab.selections);
    }

    // ---- labels are text
    await page.evaluate((id) => window.__lab.handle.select(id, { source: 'agent' }), HTML);
    await page.evaluate(() => window.__lab.frames(8));
    o.labels = { shown: await labels(), markup_elements: await markupInLabels() };

    // ---- focus steps along links, in link order
    await page.evaluate((id) => window.__lab.handle.focus(id), T);
    await page.evaluate(() => window.__lab.frames(5));
    const next = await page.evaluate(() => window.__lab.handle.stepFocus('next'));
    await page.evaluate(() => window.__lab.frames(5));
    const after = await page.evaluate(() => window.__lab.handle.stepFocus('previous'));
    await page.evaluate(() => window.__lab.frames(5));
    o.step = { from: T, next, previous_back: after, focused_attr: (await attrs()).focused, neighbors: await page.evaluate((id) => window.__lab.handle.neighbors(id).map((n) => n.id), T) };
    o.step.neighbor_links = await page.evaluate((id) => window.__lab.handle.neighbors(id).map((n) => ({ id: n.id, synthetic: n.synthetic === true })), T);

    // ---- camera, through the analog API
    const cam0 = await page.evaluate(() => window.__lab.handle.getCamera());
    const orbited = await page.evaluate(() => window.__lab.handle.orbit(0.3, 0));
    await page.evaluate(() => window.__lab.frames(3));
    const cam1 = await page.evaluate(() => window.__lab.handle.getCamera());
    await page.evaluate(() => window.__lab.handle.zoom(2));
    await page.evaluate(() => window.__lab.frames(3));
    const cam2 = await page.evaluate(() => window.__lab.handle.getCamera());
    o.camera = { before: cam0, orbit_returned: orbited, after_orbit: cam1, after_zoom: cam2 };

    // ---- the preset's own shape, from positions and clusters
    o.shape = await page.evaluate(() => {
      const h = window.__lab.handle;
      const ids = window.__lab.data.nodes.map((n) => n.id);
      return { positions: Object.fromEntries(ids.map((id) => [id, h.positionOf(id)])), clusters: h.getClusters().map((c) => ({ id: c.id, members: c.members.length })) };
    });
    if (kind === '3d' && preset === 'cosmos') {
      o.shape.cosmos = await cosmosLenses();
    }
    await page.evaluate(([k, p]) => window.__lab.mount(k, p, { theme: 'light', selected: 'n4' }), [kind, preset]);
    o.shape.centred_on_selection = await page.evaluate(() => window.__lab.handle.positionOf('n4'));

    // ---- neighbourhood mode, focused: only the focus and its neighbours labelled
    await page.evaluate(([k, p, t, f]) => window.__lab.mount(k, p, { theme: t, neighborhood: true, focused: f }), [kind, preset, first, T]);
    await page.evaluate(() => window.__lab.frames(10));
    o.neighbourhood = { focused_attr: (await attrs()).focused, labels: (await labels()).map((l) => l.id) };
    await page.screenshot({ path: join(job.out, 'screenshots', `${kind}-${preset}-neighbourhood.png`) });

    // ---- the other theme
    await page.evaluate(([k, p, t]) => window.__lab.mount(k, p, { theme: t }), [kind, preset, second]);
    o.theme = { first, second, first_attrs: o.mounted.attrs, second_attrs: await attrs(), first_pixels: o.mounted.pixels, second_pixels: await pixels() };
  } catch (error) {
    o.error = String(error?.message ?? error).slice(0, 500);
  }
  result.observations.views[key] = o;
}

try {
  await page.goto(`${origin}/`);
  await page.waitForFunction(() => document.title === 'graph lab ready', null, { timeout: 30_000 });
  result.presets = await page.evaluate(() => window.__lab.presets());
  for (const kind of ['2d', '3d']) for (const preset of result.presets[kind] ?? []) await view(kind, preset);
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  const coverage = await page.coverage.stopJSCoverage().catch(() => []);
  await browser.close().catch(() => null);
  server.close();
  result.coverage = loadedPackages(coverage, {
    resolveScript: (url) => {
      try {
        const path = new URL(url).pathname;
        return path.startsWith('/assets/') ? join(dist, path) : null;
      } catch {
        return null;
      }
    },
  });
  result.timing.total_ms = Date.now() - started;
  write();
}
