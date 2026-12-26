// The judging gates' browser measurements and the judges' artifact pack
// (.ai/knowledge/website-quality-benchmarks.md 7.2, 7.6).
//
//   node gates.mjs <job.json> <result.json>
//
// Measures what the kit-site inspector (lanes/node/kit-site/inspect.mjs) does
// NOT: first-byte SEO facts, landmark structure, link crawl, sitemap, reflow at
// 320 and 375, CLS and LCP from PerformanceObserver (median of 3 fresh loads),
// HTML validity (html-validate, approved for this sidecar), duplicate ids and
// parser repairs, plus the captures and rendered HTML the judges see. The
// inspector's own result is read by the lab; nothing it measures is repeated.
//
// ONE headless browser, one context per measurement. Off-origin requests are
// aborted, as in the inspector. The result is evidence only; the lab decides.

import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { clsFromShifts, duplicateIds, median, normaliseLandmark, parseDiff, routeSlug, samePath, seoFromHtml, sitemapLocs, startTagCounts } from './gates-lib.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const origin = new URL(job.origin).origin;
const started = Date.now();
const result = { origin, routes: [], site: {}, validator: null, errors: [], timing: {} };

mkdirSync(join(job.out, 'captures'), { recursive: true });
mkdirSync(join(job.out, 'html'), { recursive: true });

let validator = null;
try {
  const { HtmlValidate } = await import(pathToFileURL(join(job.validatorDir, 'node_modules', 'html-validate', 'dist', 'esm', 'index.js')).href);
  validator = new HtmlValidate({ extends: ['html-validate:standard'] });
  const pkg = JSON.parse(readFileSync(join(job.validatorDir, 'node_modules', 'html-validate', 'package.json'), 'utf8'));
  result.validator = { name: 'html-validate', version: pkg.version, preset: 'html-validate:standard' };
} catch (e) {
  result.validator = { name: 'html-validate', version: null, error: String(e?.message ?? e).slice(0, 300) };
}

// A crash anywhere still leaves a result naming it: an empty result file reads
// as "nothing measured", which the lab can tell apart from a pass.
const writePartial = (error) => {
  result.errors.push(`crashed: ${String(error?.stack ?? error).slice(0, 1500)}`);
  try {
    writeFileSync(resultPath, JSON.stringify(result, null, 1));
  } catch {}
  process.exit(1);
};
process.on('uncaughtException', writePartial);
process.on('unhandledRejection', writePartial);

const { chromium, request } = await import(pathToFileURL(job.playwright).href);
// No-JS requests (first byte, crawl, sitemap) go through Playwright's own HTTP
// client, not Node's fetch: on 2026-11-12 undici died on an internal assertion
// ("assert(!this.paused)") when the PHP dev server closed a socket, and took the
// whole measurement with it.
const api = await request.newContext({ baseURL: origin, ignoreHTTPSErrors: true });
const get = async (path, { follow = true } = {}) => {
  try {
    const r = await api.get(path, { maxRedirects: follow ? 20 : 0, timeout: 30000 });
    return { status: r.status(), body: await r.text() };
  } catch (e) {
    return { status: 0, body: '', error: String(e?.message ?? e).slice(0, 300) };
  }
};
const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});

const VITALS_INIT = () => {
  window.__labShifts = [];
  window.__labLcp = null;
  try {
    new PerformanceObserver((list) => {
      for (const e of list.getEntries()) window.__labShifts.push({ value: e.value, startTime: e.startTime, hadRecentInput: e.hadRecentInput });
    }).observe({ type: 'layout-shift', buffered: true });
    new PerformanceObserver((list) => {
      const entries = list.getEntries();
      if (entries.length) window.__labLcp = entries[entries.length - 1].startTime;
    }).observe({ type: 'largest-contentful-paint', buffered: true });
  } catch (e) {
    window.__labVitalsError = String(e);
  }
};

try {
  for (const route of job.routes) {
    result.routes.push(await measureRoute(route));
  }
  result.site = await measureSite();
} catch (e) {
  result.errors.push(String(e?.stack ?? e));
} finally {
  await browser.close();
  await api.dispose();
}
result.timing.total_ms = Date.now() - started;
writeFileSync(resultPath, JSON.stringify(result, null, 1));

async function open(width) {
  const context = await browser.newContext({ viewport: { width, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
  await context.route('**/*', (r) => {
    const url = r.request().url();
    if (url.startsWith('data:') || url.startsWith('blob:') || new URL(url).origin === origin) return r.continue();
    return r.abort('blockedbyclient');
  });
  const page = await context.newPage();
  return { context, page };
}

async function load(page, route) {
  const response = await page.goto(origin + route, { waitUntil: 'load', timeout: 30000 });
  await page.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
  return response;
}

async function measureRoute(route) {
  const slug = routeSlug(route);
  const out = { route, slug, captures: {}, interaction: {} };

  // First byte, no script: status, SEO facts, validity.
  const first = await get(route);
  const ssr = { status: first.status, html: first.body, error: first.error };
  writeFileSync(join(job.out, 'html', `${slug}.ssr.html`), ssr.html);
  out.ssr = { status: ssr.status, file: `html/${slug}.ssr.html`, seo: seoFromHtml(ssr.html) };
  if (validator && ssr.html) {
    try {
      const report = await validator.validateString(ssr.html);
      const messages = (report.results[0]?.messages ?? []).map((m) => ({ rule: m.ruleId, severity: m.severity === 2 ? 'error' : 'warning', message: String(m.message).slice(0, 300), line: m.line, column: m.column }));
      out.validity = { errors: messages.filter((m) => m.severity === 'error').slice(0, 50), warnings: messages.filter((m) => m.severity === 'warning').length, errorCount: messages.filter((m) => m.severity === 'error').length };
    } catch (e) {
      out.validity = { error: String(e?.message ?? e).slice(0, 300) };
    }
  }

  // Hydrated, at each capture width.
  for (const width of job.widths) {
    const s = await open(width);
    try {
      await load(s.page, route);
      await s.page.waitForTimeout(250);
      const file = `captures/${slug}-${width}.png`;
      await s.page.screenshot({ path: join(job.out, file), fullPage: true });
      out.captures[width] = file;
      if (width === Math.max(...job.widths)) {
        const html = await s.page.content();
        writeFileSync(join(job.out, 'html', `${slug}.html`), html);
        out.rendered = { file: `html/${slug}.html` };
        Object.assign(out, await domFacts(s.page, ssr.html));
        out.interaction = await interactionCaptures(s.page, slug);
      }
    } catch (e) {
      out.error = String(e?.message ?? e).slice(0, 400);
    } finally {
      await s.context.close();
    }
  }

  // Reflow: WCAG 1.4.10 at 320, and the 375 test viewport.
  out.reflow = {};
  for (const width of job.reflowWidths) {
    const s = await open(width);
    try {
      await load(s.page, route);
      out.reflow[width] = await s.page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth }));
    } catch (e) {
      out.reflow[width] = { error: String(e?.message ?? e).slice(0, 200) };
    } finally {
      await s.context.close();
    }
  }

  // Vitals: three fresh loads, median.
  const runs = [];
  for (let i = 0; i < job.vitalsRuns; i++) {
    const s = await open(job.vitalsWidth);
    try {
      await s.page.addInitScript(VITALS_INIT);
      await load(s.page, route);
      await s.page.waitForTimeout(1000);
      const v = await s.page.evaluate(() => ({ shifts: window.__labShifts ?? [], lcp: window.__labLcp, error: window.__labVitalsError ?? null }));
      runs.push({ cls: clsFromShifts(v.shifts), lcp_ms: v.lcp === null ? null : Math.round(v.lcp), error: v.error });
    } catch (e) {
      runs.push({ cls: null, lcp_ms: null, error: String(e?.message ?? e).slice(0, 200) });
    } finally {
      await s.context.close();
    }
  }
  out.vitals = { width: job.vitalsWidth, runs, cls: median(runs.map((r) => r.cls)), lcp_ms: median(runs.map((r) => r.lcp_ms)) };

  return out;
}

async function domFacts(page, ssrHtml) {
  const facts = await page.evaluate((raw) => {
    const ids = [...document.querySelectorAll('[id]')].map((el) => el.id).filter(Boolean);
    const parsed = {};
    const doc = new DOMParser().parseFromString(raw, 'text/html');
    for (const el of doc.querySelectorAll('*')) {
      if (el.closest('svg, math')) continue;
      const tag = el.tagName.toLowerCase();
      parsed[tag] = (parsed[tag] ?? 0) + 1;
    }
    const landmark = (sel) => document.querySelector(sel)?.outerHTML ?? null;
    const style = (sel) => {
      const el = document.querySelector(sel);
      if (!el) return null;
      const s = getComputedStyle(el);
      return { fontSize: s.fontSize, fontFamily: s.fontFamily, fontWeight: s.fontWeight, color: s.color, background: s.backgroundColor };
    };
    return {
      ids,
      parsed,
      header: landmark('header'),
      nav: landmark('nav'),
      footer: landmark('footer'),
      links: [...document.querySelectorAll('a[href]')].map((a) => ({ href: a.getAttribute('href'), inNav: !!a.closest('nav') })),
      images: [...document.querySelectorAll('img')].map((img) => ({ src: img.getAttribute('src'), alt: img.getAttribute('alt') })),
      tokens: { h1: style('h1'), h2: style('h2'), body: style('body'), button: style('button, [role="button"]'), link: style('main a, a') },
      headings: [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')].map((h) => Number(h.tagName[1])),
    };
  }, ssrHtml);
  return {
    duplicate_ids: duplicateIds(facts.ids),
    parse_repairs: parseDiff(startTagCounts(ssrHtml), facts.parsed),
    landmarks: {
      header: facts.header === null ? null : normaliseLandmark(facts.header),
      nav: facts.nav === null ? null : normaliseLandmark(facts.nav),
      footer: facts.footer === null ? null : normaliseLandmark(facts.footer),
    },
    links: facts.links.map((l) => ({ ...l, path: samePath(l.href, origin) })),
    images: facts.images,
    tokens: facts.tokens,
    headings: facts.headings,
  };
}

// Before/during captures for interaction feedback (C8): the first interactive
// element in the page's main content, at rest, hovered and focused.
async function interactionCaptures(page, slug) {
  const target = page.locator('main a[href], main button, a[href], button').first();
  if ((await target.count()) === 0) return {};
  const box = await target.boundingBox();
  if (!box) return {};
  const clip = { x: Math.max(0, box.x - 24), y: Math.max(0, box.y - 24), width: Math.min(box.width + 48, 1200), height: Math.min(box.height + 48, 600) };
  const out = { target: (await target.textContent())?.trim().slice(0, 60) ?? '' };
  await target.scrollIntoViewIfNeeded();
  const shot = async (name) => {
    const b = await target.boundingBox();
    const c = b ? { x: Math.max(0, b.x - 24), y: Math.max(0, b.y - 24), width: clip.width, height: clip.height } : clip;
    const file = `captures/${slug}-${name}.png`;
    await page.screenshot({ path: join(job.out, file), clip: c });
    out[name] = file;
  };
  await page.mouse.move(0, 0);
  await shot('rest');
  await target.hover();
  await page.waitForTimeout(150);
  await shot('hover');
  await page.mouse.move(0, 0);
  await target.focus();
  await page.waitForTimeout(150);
  await shot('focus');
  return out;
}

async function measureSite() {
  const paths = new Set();
  for (const r of result.routes) for (const l of r.links ?? []) if (l.path !== null) paths.add(l.path);
  const links = [];
  for (const path of [...paths].sort()) {
    const { status } = await get(path, { follow: false });
    links.push({ path, status });
  }
  const sitemap = await get('/sitemap.xml');
  const robotsAnswer = await get('/robots.txt');
  const robots = { status: robotsAnswer.status, body: robotsAnswer.body.slice(0, 4000) };
  return {
    links,
    sitemap: { status: sitemap.status, paths: sitemap.status === 200 ? sitemapLocs(sitemap.body).map((l) => samePath(l, origin) ?? l) : [] },
    robots,
  };
}
