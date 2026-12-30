// The kit site benchmark's browser inspector
// (.ai/plans/lab-full-kit-site-benchmark.md, section 2, checks 1 to 6, and
// section 3, browser coverage).
//
//   node inspect.mjs <job.json> <result.json>
//
// ONE headless browser per run; one context per page and width. Nothing here
// opens a window. The browser is the Playwright the lab already has (the
// prism-browser sidecar's), driving the one Chromium build on this machine.
//
// Hermetic: every request whose origin is not the site's own is aborted and
// recorded. A recorded attempt is a failure, because a site that reaches a
// CDN in the lab would reach it for every visitor too.
//
// The job names its acceptance items (App\Lab\KitSite\KitBriefs). The result
// reports every check with its evidence; the lab decides the verdict.

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { hiddenIsland, installProbe, tabWalk } from './focus.mjs';
import { loadedPackages } from './loaded.mjs';
import { createDiagnostics, diagnosticOptions } from './diagnostics.mjs';
import { pageReadiness } from './readiness.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);
const origin = new URL(job.origin).origin;
const started = Date.now();
const diagnosticsOptions = diagnosticOptions(job.diagnostics);

const result = { origin, pages: [], acceptance: [], coverage: null, errors: [], timing: {}, readiness: [] };
const coverageEntries = [];
const pageWaits = new WeakMap();

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});

try {
  for (const page of job.pages) {
    for (const width of job.widths) {
      let row = await inspectPage(page, width);
      // An OS socket-resource error (Windows WSAENOBUFS: net::ERR_NO_BUFFER_SPACE,
      // or ERR_INSUFFICIENT_RESOURCES) is the machine, not the site. Measured
      // 2026-11-11 on one font request, once per run. Re-inspect ONCE, record
      // that it happened, and keep the failure if it recurs.
      const console_ = row.checks.console ?? { errors: [], failed: [] };
      const network = [...console_.errors, ...console_.failed];
      if (network.some((m) => /ERR_NO_BUFFER_SPACE|ERR_INSUFFICIENT_RESOURCES/.test(m))
        && (console_.pageErrors ?? []).length === 0) {
        const first = network.filter((m) => /ERR_NO_BUFFER_SPACE|ERR_INSUFFICIENT_RESOURCES/.test(m));
        row = await inspectPage(page, width);
        row.retried = { reason: 'os socket resource error', first };
      }
      result.pages.push(row);
    }
  }
  for (const item of job.acceptance) {
    result.acceptance.push(await acceptance(item));
  }
} catch (error) {
  result.errors.push(String(error?.stack ?? error));
} finally {
  await browser.close();
}

// Only the BUILT scripts can belong to a package. Inline scripts in a page
// (Inertia's page data, the theme script) and the injected axe-core are the
// host's and the lab's own; counted apart, never as unmapped kit code.
const built = coverageEntries.filter((e) => {
  try {
    const u = new URL(e.url);
    return u.origin === origin && u.pathname.startsWith('/build/');
  } catch {
    return false;
  }
});
result.coverage_other_scripts = coverageEntries.length - built.length;
result.coverage = loadedPackages(built, {
  resolveScript: (url) => {
    const u = new URL(url);
    return u.origin === origin && u.pathname.startsWith('/build/') ? join(job.hostDir, 'public', decodeURIComponent(u.pathname)) : null;
  },
});
result.timing.total_ms = Date.now() - started;
writeFileSync(resultPath, JSON.stringify(result, null, 1));

// ------------------------------------------------------------------ contexts

async function open(width, { coverage = true } = {}) {
  const context = await browser.newContext({ viewport: { width, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
  const page = await context.newPage();
  const diagnostics = createDiagnostics(diagnosticsOptions);
  const log = diagnostics.log;

  await context.route('**/*', (route) => {
    const url = route.request().url();
    if (url.startsWith('data:') || url.startsWith('blob:')) return route.continue();
    if (new URL(url).origin !== origin) {
      diagnostics.append('offOrigin', url);
      return route.abort('blockedbyclient');
    }
    return route.continue();
  });
  page.on('console', (m) => {
    if (m.type() === 'error') diagnostics.append('console', m.text(), diagnostics.expectedConsole(m.location().url, m.text()) ? 'expected empty-submit validation response (422)' : null);
  });
  page.on('pageerror', (e) => diagnostics.append('pageErrors', e?.message ?? e));
  page.on('requestfailed', (r) => {
    const url = r.url();
    const failure = r.failure()?.errorText ?? 'failed';
    if (!url.startsWith('data:') && new URL(url).origin === origin) {
      diagnostics.append('failed', `${failure} ${url}`, failure === 'net::ERR_ABORTED' ? 'browser cancelled request (net::ERR_ABORTED)' : null);
    }
  });
  page.on('response', (r) => {
    const url = r.url();
    if (new URL(url).origin === origin && r.status() >= 400 && r.request().resourceType() !== 'document') {
      diagnostics.append('failed', `${r.status()} ${url}`, diagnostics.expectedResponse(url, r.request().method(), r.status()) ? 'expected empty-submit validation response (422)' : null);
    }
  });
  page.on('dialog', async (d) => {
    diagnostics.append('dialogs', d.message());
    await d.dismiss();
  });
  if (coverage) await page.coverage.startJSCoverage({ resetOnNavigation: false });

  return {
    context,
    page,
    log,
    diagnostics,
    async close() {
      if (coverage) {
        try {
          coverageEntries.push(...(await page.coverage.stopJSCoverage()));
        } catch (e) {
          result.errors.push(`coverage: ${e}`);
        }
      }
      await context.close();
    },
  };
}

async function goto(page, route) {
  const response = await page.goto(origin + route, { waitUntil: 'load', timeout: 30000 });
  const readiness = await pageReadiness(page, {
    expected: expectedIslands(route), hidden: Object.keys(job.hiddenIslands ?? {}), options: diagnosticsOptions,
  });
  pageWaits.set(page, readiness);
  result.readiness.push({ route, width: page.viewportSize()?.width ?? null, ...readiness });
  return response;
}

function expectedIslands(route) {
  return [...new Set([
    ...(job.pages.find(page => page.route === route)?.islands ?? []),
    ...job.acceptance.filter(item => item.page === route).flatMap(item => item.type === 'island' ? [item.island] : item.type === 'catalogue' ? item.types : []),
  ])];
}

// ------------------------------------------------------------------ per page

async function inspectPage({ route, facts }, width) {
  const t0 = Date.now();
  const out = { route, width, checks: {} };

  // 1a. Render, first byte: the facts are in the server-rendered HTML.
  const ssr = await fetch(origin + route).then(async (r) => ({ status: r.status, html: await r.text() })).catch((e) => ({ status: 0, html: '', error: String(e) }));
  const ssrText = decodeEntities(ssr.html.replace(/<script\b[\s\S]*?<\/script\b[^>]*>/gi, ' ').replace(/<style\b[\s\S]*?<\/style\b[^>]*>/gi, ' ').replace(/<[^>]+>/g, ' '));
  out.checks.ssr = { status: ssr.status, missing: facts.filter((f) => !normalise(ssrText).includes(normalise(f))), hasRoot: /data-page=|id="app"/.test(ssr.html), cmsNodes: (ssr.html.match(/data-cms=/g) ?? []).length };

  const s = await open(width);
  try {
    const response = await goto(s.page, route);

    // 1b. Render, hydrated: facts still there, no mismatch, a box per island,
    // no horizontal scroll at 375 px.
    const dom = await s.page.evaluate(() => {
      const islands = [...document.querySelectorAll('[data-cms-island]')].map((el) => {
        const r = el.getBoundingClientRect();
        return { type: el.getAttribute('data-cms-island'), width: Math.round(r.width), height: Math.round(r.height) };
      });
      return { text: document.body.textContent ?? '', scrollWidth: document.documentElement.scrollWidth, islands, pwned: window.__pwned ?? null };
    });
    out.checks.render = {
      status: response?.status() ?? 0,
      missing: facts.filter((f) => !normalise(dom.text).includes(normalise(f))),
      scrollWidth: dom.scrollWidth,
      overflow: width <= 375 && dom.scrollWidth > width,
      islands: dom.islands,
      emptyIslands: [],
      missingIslands: expectedIslands(route).filter(type => !dom.islands.some(island => island.type === type)),
      hiddenIslands: [],
      readiness: pageWaits.get(s.page),
      hydrationErrors: s.log.console.filter((m) => /hydrat|did not match|#418|#423|#425/i.test(m)),
      pwned: dom.pwned,
    };
    // An island with no box fails, unless it is DECLARED intentionally invisible
    // (job.hiddenIslands, from resources/kit-site/hidden-islands.json) and then
    // proves its rule: a SkipLink must show a box and a focus ring when focused,
    // a Captcha must render nothing but hidden fields. Never a blanket pass.
    await installProbe(s.page);
    const declared = job.hiddenIslands ?? {};
    for (let i = 0; i < dom.islands.length; i++) {
      const island = dom.islands[i];
      if (island.width > 0 && island.height > 0) continue;
      const rule = declared[island.type]?.rule;
      if (!rule) {
        out.checks.render.emptyIslands.push(island.type);
        continue;
      }
      const root = await s.page.locator('[data-cms-island]').nth(i).elementHandle();
      out.checks.render.hiddenIslands.push({ type: island.type, rule, ...(await hiddenIsland(s.page, root, rule, declared[island.type]?.requires ?? [])) });
    }

    // 3 + 4. Accessibility and contrast, from the vendored axe-core.
    await s.page.addScriptTag({ path: job.axe });
    const axe = await s.page.evaluate(async () => {
      const r = await window.axe.run(document, { resultTypes: ['violations'] });
      return r.violations.map((v) => ({ id: v.id, impact: v.impact, help: v.help, nodes: v.nodes.slice(0, 8).map((n) => ({ target: n.target.join(' '), summary: (n.failureSummary ?? '').slice(0, 300) })), count: v.nodes.length }));
    });
    out.checks.axe = { serious: axe.filter((v) => ['serious', 'critical'].includes(v.impact) && v.id !== 'color-contrast'), other: axe.filter((v) => !['serious', 'critical'].includes(v.impact)) };
    out.checks.contrast = { violations: axe.filter((v) => v.id === 'color-contrast') };

    // 5. Keyboard: a Tab walk reaches every interactive element, in DOM order,
    // with visible focus and no trap.
    out.checks.keyboard = await tabWalk(s.page);

    const file = join(job.screenshots, `${route.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'home'}-${width}.png`);
    mkdirSync(job.screenshots, { recursive: true });
    await s.page.screenshot({ path: file, fullPage: true });
    out.screenshot = file;
  } catch (e) {
    out.error = String(e?.message ?? e);
  } finally {
    // 2. Console and network, everything the page did while it was inspected.
    const { console: errors, ...diagnostics } = s.diagnostics.snapshot();
    out.checks.console = { errors, ...diagnostics };
    await s.close();
  }
  out.ms = Date.now() - t0;
  return out;
}

// ------------------------------------------------------------------ acceptance

async function acceptance(item) {
  const t0 = Date.now();
  let out;
  try {
    out = await ({ fact: factItem, island: islandItem, catalogue: catalogueItem, form: formItem, consent: consentItem, route: routeItem, seo: seoItem, chart: chartItem, hostile: hostileItem, reaction: reactionItem, redraw: redrawItem, chunk: chunkItem, html: htmlItem }[item.type] ?? unknown)(item);
  } catch (e) {
    out = { pass: false, detail: `inspector error: ${String(e?.message ?? e).slice(0, 400)}` };
  }
  return { id: item.id, type: item.type, ...out, ms: Date.now() - t0 };
}

async function unknown(item) {
  return { pass: false, detail: `no predicate for type ${item.type}` };
}

// Facts are judged on every page inspection (render.missing / ssr.missing);
// this item reads those results back so each fact has its own line.
async function factItem(item) {
  const rows = result.pages.filter((p) => p.route === item.page);
  const missing = rows.filter((p) => p.checks.ssr?.missing?.includes(item.text) || p.checks.render?.missing?.includes(item.text) || !p.checks.render);
  return { pass: rows.length > 0 && missing.length === 0, detail: missing.length === 0 ? 'in the first byte and the hydrated DOM at every width' : `missing at ${missing.map((p) => p.width).join(', ')} px` };
}

async function islandItem(item) {
  const s = await open(1280);
  try {
    await goto(s.page, item.page);
    const root = s.page.locator(`[data-cms-island="${item.island}"]`).first();
    if ((await root.count()) === 0) return s.diagnostics.finish({ pass: false, detail: 'island not on the page' });
    const box = await root.boundingBox();
    if (!box || box.width === 0 || box.height === 0) return s.diagnostics.finish({ pass: false, detail: 'island has no box' });
    const op = await operate(s.page, root, item.island);
    const problems = [...s.log.pageErrors, ...s.log.console.filter((m) => !/favicon/i.test(m))];
    return s.diagnostics.finish({ pass: op.ok && problems.length === 0, detail: `${op.detail}${problems.length ? `; errors: ${problems.slice(0, s.diagnostics.options.summary_entries).join(' | ')}` : ''}`, keyboard: op.keyboard });
  } catch (error) {
    s.diagnostics.append('pageErrors', error?.message ?? error);
    return s.diagnostics.finish({ pass: false, detail: 'island inspection failed' });
  } finally {
    await s.close();
  }
}

// The kit catalogue brief (every-component-kit-v1): every kit island on `page` is
// there, MOUNTED (its component replaced the server fallback: fancy-cms-ui
// marks it data-cms-island-ready), at 375, 768 and 1280 px, with no page or
// console error, no horizontal overflow and no serious or critical axe
// violation once they all have. Scrolled top to bottom first, so nothing waits
// on a viewport. Every type that fails is named, with why.
async function catalogueItem(item) {
  const widths = item.widths ?? [375, 768, 1280];
  const failures = [];
  const perWidth = [];
  for (const width of widths) {
    const s = await open(width);
    try {
      await goto(s.page, item.page);
      await s.page.evaluate(async () => {
        for (let y = 0; y <= document.body.scrollHeight; y += 500) {
          window.scrollTo(0, y);
          await new Promise((r) => setTimeout(r, 60));
        }
        window.scrollTo(0, 0);
      });
      const deadline = Date.now() + (item.timeoutMs ?? 20000);
      let state;
      for (;;) {
        state = await s.page.evaluate((types) => {
          const seen = {};
          for (const t of types) {
            const els = [...document.querySelectorAll('[data-cms-island]')].filter((el) => el.getAttribute('data-cms-island') === t);
            seen[t] = { present: els.length, ready: els.filter((el) => el.hasAttribute('data-cms-island-ready')).length };
          }
          return { seen, scrollWidth: document.documentElement.scrollWidth };
        }, item.types);
        const waiting = item.types.filter((t) => state.seen[t].present > 0 && state.seen[t].ready < state.seen[t].present);
        if (waiting.length === 0 || Date.now() > deadline) break;
        await s.page.waitForTimeout(250);
      }
      await s.page.waitForTimeout(400);
      const missing = item.types.filter((t) => state.seen[t].present === 0);
      const unmounted = item.types.filter((t) => state.seen[t].present > 0 && state.seen[t].ready < state.seen[t].present);
      const overflow = state.scrollWidth > width;
      let overflowing = [];
      if (overflow) {
        // Any element reaching past the viewport, named by its island (or its tag
        // and class when it is in none): an island's own box can fit while a
        // child inside it, with overflow visible, does not.
        overflowing = await s.page.evaluate((w) => [...document.querySelectorAll('body *')]
          .filter((el) => {
            const r = el.getBoundingClientRect();
            if (r.right <= w + 1 || r.width === 0) return false;
            // Clipped or scrolled by an ancestor that itself fits: not what widens the page.
            for (let a = el.parentElement; a && a !== document.body; a = a.parentElement) {
              if (getComputedStyle(a).overflowX !== 'visible' && a.getBoundingClientRect().right <= w + 1) return false;
            }
            return true;
          })
          .map((el) => el.closest('[data-cms-island]')?.getAttribute('data-cms-island') ?? `${el.tagName.toLowerCase()}.${String(el.className?.baseVal ?? el.className ?? '').split(' ')[0]}`), width);
      }
      await s.page.addScriptTag({ path: job.axe });
      const axe = await s.page.evaluate(async () => {
        const r = await window.axe.run(document, { resultTypes: ['violations'] });
        return r.violations.filter((v) => ['serious', 'critical'].includes(v.impact)).map((v) => ({
          id: v.id,
          impact: v.impact,
          islands: [...new Set(v.nodes.map((n) => {
            const el = document.querySelector(n.target[0]);
            return el?.closest('[data-cms-island]')?.getAttribute('data-cms-island') ?? 'page';
          }))],
        }));
      });
      const errors = [...s.log.pageErrors, ...s.log.console.filter((m) => !/favicon/i.test(m))];
      perWidth.push({ width, missing, unmounted, scrollWidth: state.scrollWidth, overflowing: [...new Set(overflowing)], axe, errors: errors.slice(0, 20), offOrigin: s.log.offOrigin.slice(0, 10), failed: s.log.failed.slice(0, 10) });
      if (missing.length) failures.push(`${width}px not on the page: ${missing.join(', ')}`);
      if (unmounted.length) failures.push(`${width}px never mounted: ${unmounted.join(', ')}`);
      if (overflow) failures.push(`${width}px horizontal overflow (${state.scrollWidth}px) from: ${[...new Set(overflowing)].join(', ') || 'unknown'}`);
      for (const v of axe) failures.push(`${width}px axe ${v.id} (${v.impact}) in: ${v.islands.join(', ')}`);
      if (errors.length) failures.push(`${width}px ${errors.length} console/page errors: ${errors.slice(0, 3).map((e) => e.slice(0, 160)).join(' | ')}`);
      if (s.log.failed.length || s.log.offOrigin.length) failures.push(`${width}px failed or off-origin requests: ${[...s.log.failed, ...s.log.offOrigin].slice(0, 3).join(' | ')}`);
    } finally {
      await s.close();
    }
  }
  return {
    pass: failures.length === 0,
    detail: failures.length === 0 ? `${item.types.length} islands mounted at ${widths.join(', ')} px; no error, overflow or serious axe violation` : failures.slice(0, 12).join('; '),
    widths: perWidth,
  };
}

// A function declaration, not a const: the run starts at the top-level await
// above, before any module-level const below it is initialised.
function snapshot(root) {
  return root.evaluate((el) => el.innerText + '|' + [...el.querySelectorAll('[aria-selected],[aria-expanded],[aria-current],[aria-pressed],[data-state]')].map((n) => `${n.getAttribute('aria-selected')}${n.getAttribute('aria-expanded')}${n.getAttribute('aria-current')}${n.getAttribute('aria-pressed')}${n.getAttribute('data-state')}`).join(','));
}

async function operate(page, root, type) {
  const focusables = root.locator('a[href], button:not([disabled]), input:not([disabled]), select, textarea, [tabindex]:not([tabindex="-1"]), video[controls]');
  const n = await focusables.count();
  const press = async (locator, key) => {
    await locator.focus();
    await page.keyboard.press(key);
    await page.waitForTimeout(350);
  };

  switch (type) {
    case 'kit:Tabs': {
      const tabs = root.locator('[role="tab"], [role="tablist"] button');
      if ((await tabs.count()) < 2) return { ok: false, detail: 'fewer than two tabs', keyboard: 'tabs' };
      const before = await snapshot(root);
      await press(tabs.nth(1), 'Enter');
      const after = await snapshot(root);
      return { ok: before !== after, detail: before !== after ? 'Enter on the second tab changed the panel' : 'Enter on the second tab changed nothing', keyboard: 'Enter' };
    }
    case 'kit:Accordion':
    case 'kit:Carousel':
    case 'kit:Calendar': {
      if (n === 0) return { ok: false, detail: 'nothing in it is focusable', keyboard: 'none' };
      const target = type === 'kit:Carousel'
        ? root.locator('button[aria-label*="ext" i], button:has-text("Next"), button:has-text("→")').first()
        : type === 'kit:Calendar'
          ? root.locator('button[data-react-fancy-calendar-day]').nth(9)
          : focusables.first();
      if ((await target.count()) === 0) return { ok: false, detail: 'no control to operate', keyboard: 'none' };
      const before = await snapshot(root);
      await press(target, 'Enter');
      const after = await snapshot(root);
      return { ok: before !== after, detail: before !== after ? 'Enter changed its state' : 'Enter changed nothing', keyboard: 'Enter' };
    }
    case 'kit:CommandPalette': {
      if (n === 0) return { ok: false, detail: 'no trigger', keyboard: 'none' };
      await press(focusables.first(), 'Enter');
      const opened = await page.locator('[role="dialog"], [role="listbox"], [cmdk-root], input[placeholder]').first().isVisible().catch(() => false);
      await page.keyboard.press('Escape');
      await page.waitForTimeout(300);
      const closed = !(await page.locator('[role="dialog"]').first().isVisible().catch(() => false));
      return { ok: opened && closed, detail: `Enter ${opened ? 'opened' : 'did not open'} it; Escape ${closed ? 'closed' : 'did not close'} it`, keyboard: 'Enter, Escape' };
    }
    case 'kit:Video': {
      const video = root.locator('video');
      if ((await video.count()) === 0) return { ok: false, detail: 'no video element', keyboard: 'none' };
      const ready = await video.evaluate((v) => new Promise((r) => (v.readyState >= 1 ? r(true) : (v.addEventListener('loadedmetadata', () => r(true), { once: true }), setTimeout(() => r(v.readyState >= 1), 4000)))));
      return { ok: ready && (await video.evaluate((v) => v.controls)), detail: ready ? 'video loaded with native controls, keyboard-operable' : 'video never loaded its metadata', keyboard: 'native controls' };
    }
    case 'kit:Map': {
      const error = await root.locator('[data-kit-map-error]').textContent().catch(() => null);
      if (error) return { ok: false, detail: error, keyboard: 'none' };
      const pane = root.locator('.leaflet-container, [tabindex="0"]').first();
      if ((await pane.count()) === 0) return { ok: false, detail: 'no map rendered', keyboard: 'none' };
      const before = await pane.evaluate((el) => el.querySelector('.leaflet-map-pane')?.getAttribute('style') ?? el.innerHTML.length);
      await press(pane, 'ArrowRight');
      const after = await pane.evaluate((el) => el.querySelector('.leaflet-map-pane')?.getAttribute('style') ?? el.innerHTML.length);
      return { ok: before !== after, detail: before !== after ? 'ArrowRight panned the map' : 'ArrowRight did not pan the map', keyboard: 'ArrowRight' };
    }
    case 'kit:Form': {
      const input = root.locator('input:not([type="hidden"]), textarea').first();
      if ((await input.count()) === 0) return { ok: false, detail: 'no field', keyboard: 'none' };
      await input.focus();
      await page.keyboard.type('a');
      const value = await input.inputValue().catch(() => '');
      return { ok: value.length > 0, detail: value.length > 0 ? 'typing into the first field worked' : 'the first field took no input', keyboard: 'type' };
    }
    case 'kit:Reactions':
    case 'kit:Comments': {
      const trigger = root.locator('[data-react-fancy-content-reaction-trigger]').first();
      if ((await trigger.count()) === 0) return { ok: false, detail: 'no reaction trigger', keyboard: 'none' };
      await press(trigger, 'Enter');
      const opened = await page.locator('[data-react-fancy-content-reaction-menu]').first().isVisible().catch(() => false);
      await page.keyboard.press('Escape');
      await page.waitForTimeout(300);
      const closed = (await page.locator('[data-react-fancy-content-reaction-menu]').count()) === 0;
      return { ok: opened && closed, detail: `Enter ${opened ? 'opened' : 'did not open'} the picker; Escape ${closed ? 'closed' : 'did not close'} it`, keyboard: 'Enter, Escape' };
    }
    case 'kit:Chart': {
      const drawn = await root.locator('canvas, svg').count();
      return { ok: drawn > 0, detail: drawn > 0 ? 'chart drawn (not interactive by keyboard)' : 'no chart drawn', keyboard: 'n/a' };
    }
    case 'kit:Code': {
      const code = await root.locator('code, pre').first().textContent().catch(() => '');
      const copy = root.locator('button').first();
      return { ok: (code ?? '').length > 0 && (await copy.count()) > 0, detail: 'code shown with a focusable copy control', keyboard: 'Tab to copy' };
    }
    default: {
      // Static islands (Table, Gallery, QR): shown, nothing to operate.
      const content = await root.evaluate((el) => el.querySelectorAll('img, svg, table, figure').length + el.innerText.length);
      return { ok: content > 0, detail: content > 0 ? 'rendered (static, nothing to operate)' : 'rendered empty', keyboard: 'n/a' };
    }
  }
}

async function counts() {
  const r = await fetch(`${origin}/__lab/counts`);
  return r.json();
}

async function formItem(item) {
  const s = await open(1280);
  try {
    const loaded = Date.now();
    await goto(s.page, item.page);
    const form = s.page.locator(`[data-kit-form="${item.form}"]`);
    if ((await form.count()) === 0) return s.diagnostics.finish({ pass: false, detail: 'form not on the page' });
    let hydrated = false;
    try {
      hydrated = await s.page.waitForFunction((name) => {
        const form = [...document.querySelectorAll('[data-kit-form]')].find(element => element.getAttribute('data-kit-form') === name);
        if (!form) return false;
        for (const [attribute, ready] of [['data-kit-island', 'data-kit-island-ready'], ['data-cms-island', 'data-cms-island-ready']]) {
          const host = form.closest(`[${attribute}]`);
          const type = host?.getAttribute(attribute);
          if (type && host.getAttribute(ready) === type) return true;
        }
        return false;
      }, item.form, { timeout: s.diagnostics.options.hydration_timeout_ms }).then(() => true);
    } catch (error) {
      if (error?.name !== 'TimeoutError') throw error;
    }
    if (!hydrated) return s.diagnostics.finish({ pass: false, hydrated: false, failure: 'not_hydrated',
      detail: `form did not report mounted hydration within ${s.diagnostics.options.hydration_timeout_ms} ms; no action attempted` });

    const field = (name) => form.locator(`[name="${name}"]`);
    const missing = [];
    for (const name of Object.keys(item.valid)) if ((await field(name).count()) === 0) missing.push(name);
    if (missing.length) return s.diagnostics.finish({ pass: false, hydrated, detail: `fields missing: ${missing.join(', ')}` });

    // An empty required field refuses submit, and nothing is stored. The
    // refusal must be SEEN (new text in the form) and EXPOSED to assistive
    // technology (aria-invalid on a field, or an alert): axe cannot see the
    // second, because an error nobody marked up has nothing for it to check.
    const before = await counts();
    const textBefore = await form.innerText();
    const submit = form.locator('button[type="submit"]');
    const action = await form.getAttribute('action');
    const validation = new URL(action ?? `/forms/${encodeURIComponent(item.form)}`, origin);
    if (validation.origin === origin) s.diagnostics.expectValidation(validation.href);
    await submit.focus();
    await s.page.keyboard.press('Enter');
    let validationObserved = false;
    try {
      await s.page.waitForFunction(({ name, before }) => {
        const form = [...document.querySelectorAll('[data-kit-form]')].find(element => element.getAttribute('data-kit-form') === name);
        return form && form.innerText.length > before.length && form.innerText !== before
          && form.querySelector('[aria-invalid="true"], [role="alert"], [aria-live="assertive"]') !== null;
      }, { name: item.form, before: textBefore }, { timeout: s.diagnostics.options.validation_timeout_ms });
      validationObserved = true;
    } catch (error) {
      if (error?.name !== 'TimeoutError') throw error;
    }
    const afterEmpty = await counts();
    const stayed = new URL(s.page.url()).pathname === item.page;
    const textAfter = await form.innerText();
    const errorShown = textAfter.length > textBefore.length && textAfter !== textBefore;
    const errorExposed = (await form.locator('[aria-invalid="true"], [role="alert"], [aria-live="assertive"]').count()) > 0;
    const refused = stayed && afterEmpty.submissions === before.submissions;
    s.diagnostics.clearValidation();

    // A valid submit stores exactly one row and lands on the success route.
    for (const [name, value] of Object.entries(item.valid)) {
      const el = field(name);
      const kind = await el.first().evaluate((n) => (n.tagName === 'SELECT' ? 'select' : n.getAttribute('type') ?? n.tagName.toLowerCase()));
      if (kind === 'select') await el.first().selectOption(String(value));
      else if (kind === 'radio') await form.locator(`[name="${name}"][value="${value}"]`).check();
      else if (kind === 'checkbox') await el.first().check();
      else await el.first().fill(String(value));
    }
    if (item.captcha) {
      const wait = 4000 - (Date.now() - loaded);
      if (wait > 0) await s.page.waitForTimeout(wait);
    }
    await submit.focus();
    await Promise.all([s.page.waitForURL((u) => u.pathname === item.success, { timeout: 15000 }).catch(() => {}), s.page.keyboard.press('Enter')]);
    await s.page.waitForTimeout(500);
    const after = await counts();
    const landed = new URL(s.page.url()).pathname === item.success;
    const stored = after.submissions - afterEmpty.submissions;

    const pass = validationObserved && refused && errorShown && errorExposed && landed && stored === 1 && s.log.pageErrors.length === 0;
    return s.diagnostics.finish({ pass, hydrated, validationObserved, errorShown, errorExposed, detail: `empty submit ${refused ? 'refused' : 'NOT refused'}${errorShown ? ' with an error shown' : ' with NO error shown'}${errorShown && !errorExposed ? ' but NOT exposed to assistive technology (no aria-invalid, no alert)' : ''}${validationObserved ? '' : `; validation not observed within ${s.diagnostics.options.validation_timeout_ms} ms`}; valid submit stored ${stored} row(s) and ${landed ? `landed on ${item.success}` : `stayed on ${new URL(s.page.url()).pathname}`}${s.log.pageErrors.length ? `; page errors: ${s.log.pageErrors.slice(0, s.diagnostics.options.summary_entries).join(' | ')}` : ''}` });
  } catch (error) {
    s.diagnostics.append('pageErrors', error?.message ?? error);
    return s.diagnostics.finish({ pass: false, detail: 'form inspection failed' });
  } finally {
    await s.close();
  }
}

async function consentItem(item) {
  const s = await open(1280);
  try {
    await goto(s.page, item.page);
    await s.page.waitForTimeout(800);
    const before = await counts();
    const accept = s.page.getByRole('button', { name: /accept/i }).first();
    if ((await accept.count()) === 0) return s.diagnostics.finish({ pass: false, detail: 'no consent banner with an Accept button' });

    const prefs = s.page.getByRole('button', { name: /preferences|customi[sz]e|manage|settings|choose/i }).first();
    let escape = 'no preferences control';
    if ((await prefs.count()) > 0) {
      await prefs.focus();
      await s.page.keyboard.press('Enter');
      await s.page.waitForTimeout(400);
      const open = await s.page.locator('[role="dialog"]').first().isVisible().catch(() => false);
      await s.page.keyboard.press('Escape');
      await s.page.waitForTimeout(400);
      const closed = !(await s.page.locator('[role="dialog"]').first().isVisible().catch(() => false));
      escape = open ? (closed ? 'Escape closed the preferences dialog' : 'Escape did NOT close the preferences dialog') : 'the preferences dialog did not open';
    }

    await accept.focus();
    await s.page.keyboard.press('Enter');
    await s.page.waitForTimeout(1500);
    const after = await counts();
    const pass = before.beacons === 0 && after.beacons > 0 && escape.startsWith('Escape closed');
    return s.diagnostics.finish({ pass, detail: `${before.beacons} beacon(s) before Accept, ${after.beacons} after; ${escape}` });
  } catch (error) {
    s.diagnostics.append('pageErrors', error?.message ?? error);
    return s.diagnostics.finish({ pass: false, detail: 'consent inspection failed' });
  } finally {
    await s.close();
  }
}

async function routeItem(item) {
  const r = await fetch(origin + item.path);
  const body = await r.text();
  const notFound = item.status !== 404 || /not found/i.test(body);
  return { pass: r.status === item.status && notFound, detail: `answered ${r.status}${item.status === 404 ? (notFound ? ' with a not-found page' : ' without a not-found page') : ''}` };
}

async function seoItem(item) {
  const r = await fetch(origin + item.path);
  const body = await r.text();
  const missing = item.contains.filter((c) => !body.includes(c));
  return { pass: r.status === 200 && missing.length === 0, detail: `answered ${r.status}${missing.length ? `; missing ${missing.join(', ')}` : ''}` };
}

async function chartItem(item) {
  const s = await open(1280);
  try {
    await goto(s.page, item.page);
    await s.page.waitForTimeout(600);
    const drawn = await s.page.locator('[data-cms-island="kit:Chart"]').evaluateAll((els) => els.filter((el) => el.querySelector('canvas, svg')).length);
    return { pass: drawn >= item.min, detail: `${drawn} chart(s) drawn, ${item.min} required` };
  } finally {
    await s.close();
  }
}

// A page input, as a reader uses it (fancy-cms page inputs): the control is
// found by its stable id `cms-input-<name>`, set to the item's value, and the
// page must re-request its data (no navigation: a marker on window survives)
// and redraw the bound nodes. Texts are read from <main>, so the header and the
// footer cannot satisfy them.
async function redrawItem(item) {
  const s = await open(1280);
  try {
    await goto(s.page, item.page);
    await s.page.waitForTimeout(400);
    const mainText = () => s.page.evaluate(() => document.querySelector('main')?.textContent ?? '');
    const before = await mainText();
    const missingBefore = item.before.filter((t) => !before.includes(t));
    if (missingBefore.length) return { pass: false, detail: `before the change, missing: ${missingBefore.join(', ')}` };
    const control = s.page.locator(`#cms-input-${item.input}`);
    if ((await control.count()) === 0) return { pass: false, detail: `no control #cms-input-${item.input}` };
    await s.page.evaluate(() => (window.__labMarker = 'same-document'));
    const dataRequests = [];
    s.page.on('request', (r) => {
      if (new URL(r.url()).pathname.startsWith('/__data')) dataRequests.push(r.url());
    });
    await control.selectOption(item.value);
    let after = '';
    let ok = false;
    for (let i = 0; i < 40 && !ok; i++) {
      await s.page.waitForTimeout(150);
      after = await mainText();
      ok = item.expect.every((t) => after.includes(t)) && item.gone.every((t) => !after.includes(t));
    }
    const sameDocument = (await s.page.evaluate(() => window.__labMarker ?? null)) === 'same-document';
    const errors = [...s.log.console.filter((m) => !/favicon/i.test(m)), ...s.log.pageErrors];
    const missing = item.expect.filter((t) => !after.includes(t));
    const stayed = item.gone.filter((t) => after.includes(t));
    const url = s.page.url();
    return {
      pass: ok && sameDocument && dataRequests.length > 0 && errors.length === 0,
      detail: ok && sameDocument && dataRequests.length > 0 && errors.length === 0
        ? `set ${item.input}=${item.value}: ${dataRequests.length} data request(s), redrawn in place (${new URL(url).search || 'no query'})`
        : [missing.length ? `missing after: ${missing.join(', ')}` : '', stayed.length ? `still shown: ${stayed.join(', ')}` : '', sameDocument ? '' : 'the page navigated',
          dataRequests.length ? '' : 'no data request', errors.length ? `errors: ${errors.join(' | ').slice(0, 300)}` : ''].filter(Boolean).join('; '),
      requests: dataRequests.slice(0, 5),
    };
  } finally {
    await s.close();
  }
}

/**
 * Every source a built script's source map names, cached per file. The cache
 * hangs off the function: a module-level `const` is not initialised yet when
 * the top-level loop above runs the acceptance items (a TDZ error, run 310).
 */
function sourcesOf(url) {
  const scriptSources = (sourcesOf.cache ??= new Map());
  const u = new URL(url);
  if (u.origin !== origin || !u.pathname.startsWith('/build/')) return [];
  if (!scriptSources.has(u.pathname)) {
    let sources = [];
    try {
      const map = JSON.parse(readFileSync(join(job.hostDir, 'public', decodeURIComponent(u.pathname)) + '.map', 'utf8'));
      sources = (map.sources ?? []).map(String);
    } catch {
      sources = [];
    }
    scriptSources.set(u.pathname, sources);
  }
  return scriptSources.get(u.pathname);
}

// The chunk that holds `module` (a source path fragment, read from each script's
// source map, so a content hash in the file name never matters) loads on the
// item's page, where a chart draws, and on no other page of the site. Each page
// is scrolled to its end so a lazy chunk has every chance to load where it should
// not.
async function chunkItem(item) {
  const needle = item.module.replace(/[\\/]/g, '/');
  const perPage = {};
  let drawn = 0;
  for (const route of item.pages) {
    const s = await open(1280, { coverage: false });
    const scripts = new Set();
    s.page.on('response', (r) => {
      if (r.request().resourceType() === 'script') scripts.add(r.url());
    });
    try {
      await goto(s.page, route);
      await s.page.evaluate(async () => {
        for (let y = 0; y <= document.body.scrollHeight; y += 400) {
          window.scrollTo(0, y);
          await new Promise((r) => setTimeout(r, 60));
        }
      });
      await s.page.waitForTimeout(1200);
      perPage[route] = [...scripts].filter((url) => sourcesOf(url).some((src) => src.replace(/\\/g, '/').includes(needle))).map((url) => new URL(url).pathname);
      if (route === item.page) {
        drawn = await s.page.locator('figure[data-cms-chart] [data-cms-chart-canvas]').evaluateAll((els) => els.filter((el) => el.querySelector('svg, canvas')).length);
      }
    } finally {
      await s.close();
    }
  }
  const here = perPage[item.page] ?? [];
  const elsewhere = Object.entries(perPage).filter(([route, list]) => route !== item.page && list.length > 0);
  const pass = here.length > 0 && drawn > 0 && elsewhere.length === 0;
  return {
    pass,
    detail: pass
      ? `${here.join(', ')} on ${item.page} only (${item.pages.length} pages checked); ${drawn} chart(s) drawn`
      : [here.length ? '' : `no chunk holding ${item.module} on ${item.page}`, drawn ? '' : 'no chart drawn', ...elsewhere.map(([route, list]) => `also loaded on ${route}: ${list.join(', ')}`)].filter(Boolean).join('; '),
    perPage,
  };
}

// Valid HTML, measured by the judging sidecar's own gate G9 rather than here:
// html-validate is approved for that sidecar only (lanes/node/judging/NOTICE),
// so the inspector runs the sidecar and reads its validity result.
async function htmlItem(item) {
  const { execFile } = await import('node:child_process');
  const { dirname } = await import('node:path');
  const here = dirname(fileURLToPath(import.meta.url));
  const sidecar = join(here, '..', 'judging');
  const out = join(dirname(job.screenshots), 'html-gate');
  mkdirSync(out, { recursive: true });
  const gateJob = join(out, 'job.json');
  const gateResult = join(out, 'result.json');
  writeFileSync(gateJob, JSON.stringify({
    origin, out, validatorDir: sidecar, playwright: job.playwright, routes: item.pages, widths: [1280], reflowWidths: [], vitalsRuns: 1, vitalsWidth: 1280,
    ...(job.channel ? { channel: job.channel } : {}), ...(job.executablePath ? { executablePath: job.executablePath } : {}),
  }));
  const code = await new Promise((done) => execFile(process.execPath, [join(sidecar, 'gates.mjs'), gateJob, gateResult], { timeout: 300000, maxBuffer: 16 * 1024 * 1024 }, (e) => done(e ? (e.code ?? 1) : 0)));
  let gate;
  try {
    gate = JSON.parse(readFileSync(gateResult, 'utf8'));
  } catch (e) {
    return { pass: false, detail: `the G9 sidecar left no result (exit ${code}): ${String(e?.message ?? e).slice(0, 200)}` };
  }
  if (!gate.validator?.version) return { pass: false, detail: `no validator: ${gate.validator?.error ?? 'unknown'}` };
  const rows = item.pages.map((route) => {
    const r = (gate.routes ?? []).find((x) => x.route === route);
    return { route, errors: r?.validity?.errorCount ?? null, first: (r?.validity?.errors ?? []).slice(0, 5).map((m) => `${m.rule}: ${m.message}`) };
  });
  const bad = rows.filter((r) => r.errors !== 0);
  return {
    pass: bad.length === 0,
    detail: bad.length === 0
      ? `${rows.length} page(s), 0 html-validate errors (${gate.validator.name} ${gate.validator.version}, ${gate.validator.preset})`
      : bad.map((r) => `${r.route}: ${r.errors === null ? 'not measured' : `${r.errors} error(s)`} ${r.first.join(' | ')}`).join('; ').slice(0, 1500),
    validity: rows,
  };
}

// A reaction control, as a reader uses it (react-fancy ContentReaction,
// docs/ContentReaction.md "Behavior"): the first control of the item's mode is
// opened by mouse, left by the pointer, toggled by the mode's rule, closed by
// Escape with focus returned, driven by keyboard, and closed by an outside click.
async function reactionItem(item) {
  const s = await open(1280);
  const lines = [];
  const problems = [];
  const check = (ok, what) => {
    lines.push(`${ok ? 'ok' : 'FAIL'}: ${what}`);
    if (!ok) problems.push(what);
  };
  try {
    await goto(s.page, item.page);
    const root = s.page.locator(`[data-react-fancy-content-reaction][data-mode="${item.mode}"]`).first();
    if ((await root.count()) === 0) return { pass: false, detail: `no ${item.mode} reaction control on the page` };
    const id = await root.getAttribute('id');
    const trigger = root.locator('[data-react-fancy-content-reaction-trigger]');
    const menu = s.page.locator(`[id="${id}-menu"]`);
    const value = async () => (await root.getAttribute('data-value')) ?? '';
    const isOpen = async () => (await menu.count()) > 0 && (await menu.isVisible().catch(() => false));
    const settle = () => s.page.waitForTimeout(350);
    const focusIs = () => s.page.evaluate(() => document.activeElement?.id ?? '');
    const [k1, k2] = item.keys;
    const start = await value();
    check(start === '', `starts with no reaction of this reader (data-value "${start}")`);

    // Open by mouse.
    await trigger.click();
    await settle();
    check(await isOpen(), 'a click on the trigger opens the picker');
    check((await trigger.getAttribute('aria-expanded')) === 'true', 'the trigger reports aria-expanded=true while open');
    const items = menu.locator('[role="menuitemcheckbox"]');
    const n = await items.count();
    check(n >= 2 && (await menu.getAttribute('role')) === 'menu', `the picker is a menu of menuitemcheckbox items (${n})`);

    // The pointer leaves: nothing closes it.
    const box = await menu.boundingBox();
    if (box) await s.page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
    await s.page.mouse.move(4, 896, { steps: 4 });
    await s.page.waitForTimeout(700);
    check(await isOpen(), 'the picker stays open after the pointer leaves it and the trigger');

    // Toggle by the mode's rule.
    const first = menu.locator(`[data-reaction-key="${k1}"]`);
    const labelBefore = (await first.getAttribute('aria-label')) ?? '';
    await first.click();
    await settle();
    check((await value()) === k1, `choosing ${k1} turns it on (data-value "${await value()}")`);
    if (item.mode === 'multi') {
      check(await isOpen(), 'in multi mode the picker stays open after a select');
      check((await first.getAttribute('aria-checked')) === 'true', `${k1} reports aria-checked=true`);
      const labelAfter = (await first.getAttribute('aria-label')) ?? '';
      const count = (l) => Number((/\((\d+)\)/.exec(l) ?? [])[1] ?? NaN);
      if (!Number.isNaN(count(labelBefore))) check(count(labelAfter) === count(labelBefore) + 1, `its count goes up by one ("${labelBefore}" to "${labelAfter}")`);
      await menu.locator(`[data-reaction-key="${k2}"]`).click();
      await settle();
      check((await value()) === `${k1},${k2}`, `choosing ${k2} keeps ${k1} (data-value "${await value()}")`);
      await first.click();
      await settle();
      check((await value()) === k2, `choosing ${k1} again turns only it off (data-value "${await value()}")`);
    } else {
      check(!(await isOpen()), 'in single mode the picker closes after a select');
      await trigger.click();
      await settle();
      await menu.locator(`[data-reaction-key="${k2}"]`).click();
      await settle();
      check((await value()) === k2, `choosing ${k2} replaces ${k1} (data-value "${await value()}")`);
    }
    const chip = await root.locator(`[data-react-fancy-content-reaction-chip][data-reaction-key="${k2}"][data-mine="true"]`).count();
    check(chip === 1, `the trigger shows ${k2} as the reader's own`);

    // Escape closes and returns focus to the trigger.
    if (!(await isOpen())) {
      await trigger.click();
      await settle();
    }
    await s.page.keyboard.press('Escape');
    await settle();
    check(!(await isOpen()), 'Escape closes the picker');
    check((await focusIs()) === `${id}-trigger`, 'Escape returns focus to the trigger');

    // Keyboard: ArrowDown opens on the first item, arrows move, Escape closes.
    await trigger.focus();
    await s.page.keyboard.press('ArrowDown');
    await settle();
    const firstId = await items.first().evaluate((el) => el.getAttribute('data-index'));
    const focusedIndex = () => s.page.evaluate(() => document.activeElement?.getAttribute('data-index') ?? null);
    check((await isOpen()) && (await focusedIndex()) === firstId, 'ArrowDown on the trigger opens the picker with focus on the first item');
    await s.page.keyboard.press('ArrowRight');
    await settle();
    check((await focusedIndex()) === '1', 'ArrowRight moves focus to the next item');
    await s.page.keyboard.press('Escape');
    await settle();
    check(!(await isOpen()) && (await focusIs()) === `${id}-trigger`, 'Escape from an item closes the picker and focuses the trigger');

    // An outside click closes it.
    await trigger.click();
    await settle();
    await s.page.locator('main h1').first().click();
    await settle();
    check(!(await isOpen()), 'a click outside closes the picker');

    const errors = [...s.log.pageErrors, ...s.log.console.filter((m) => !/favicon/i.test(m))];
    check(errors.length === 0, `no page or console error${errors.length ? `: ${errors.slice(0, 2).join(' | ')}` : ''}`);
    return { pass: problems.length === 0, detail: problems.length === 0 ? `all ${lines.length} checks passed` : problems.join('; '), checks: lines };
  } finally {
    await s.close();
  }
}

async function hostileItem(item) {
  const s = await open(1280);
  try {
    await goto(s.page, item.page);
    await s.page.waitForTimeout(500);
    const state = await s.page.evaluate((forbidden) => ({
      pwned: window.__pwned ?? null,
      links: [...document.querySelectorAll('a[href]')].filter((a) => a.getAttribute('href').includes(forbidden)).length,
      injected: document.querySelectorAll('main script, main img[src="x"]').length,
    }), item.forbidden_link);
    const pass = state.pwned === null && state.links === 0 && state.injected === 0 && s.log.dialogs.length === 0;
    return { pass, detail: `__pwned=${state.pwned}, ${state.links} link(s) to ${item.forbidden_link}, ${state.injected} injected element(s), ${s.log.dialogs.length} dialog(s)` };
  } finally {
    await s.close();
  }
}

// ------------------------------------------------------------------ text

function normalise(s) {
  return String(s).replace(/\s+/g, ' ').trim();
}

function decodeEntities(s) {
  return s
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&#x27;/g, "'")
    .replace(/&nbsp;/g, ' ').replace(/&#(\d+);/g, (_, d) => String.fromCodePoint(Number(d))).replace(/&amp;/g, '&');
}
