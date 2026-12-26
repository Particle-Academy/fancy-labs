// The lab's one menu, in a real (headless) browser, on the built pages.
//
//   npm run build && npm run test:lab-menu-browser
//
// Owner, 2026-11-13: "please unify the flabs menu. it's different on every
// page" and "stop building pages without updating the menu". So:
//
//   1. from / to Owner passkeys, by clicking the menu
//   2. every top-level item, visited by clicking from every other one; the
//      clicked item is the one marked current
//   3. the menu's markup is identical on every page apart from which item is
//      current (that item's class and aria-current, normalised away)
//   4. every section's sub-page tabs, clicked
//   5. no console error and no page error anywhere along the way
//
// A throwaway SQLite database and a single finite `php -S` process.
// Uses the prism-browser sidecar's Playwright; never downloads a browser.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
const out = `${root}storage/framework/testing/lab-menu`;
const { chromium } = await import(pathToFileURL(`${root}vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs`).href);
assert.ok(existsSync(`${root}public/build/manifest.json`), 'Run `npm run build` first: the test drives the built pages.');
assert.ok(!existsSync(`${root}public/hot`), 'A Vite dev server is running (public/hot): stop it, the test drives the built pages.');

const port = await new Promise((resolve) => { const s = createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => resolve(p)); }); });
const origin = `http://localhost:${port}`;
rmSync(out, { recursive: true, force: true });
mkdirSync(out, { recursive: true });
writeFileSync(`${out}/lab.sqlite`, '');

const env = {
  ...process.env,
  APP_ENV: 'testing', APP_DEBUG: 'true', APP_URL: origin,
  DB_CONNECTION: 'sqlite', DB_DATABASE: `${out}/lab.sqlite`, DB_URL: '', FLABS_DB_DATABASE: `${out}/lab.sqlite`,
  CACHE_STORE: 'database', SESSION_DRIVER: 'database', QUEUE_CONNECTION: 'sync', BROADCAST_CONNECTION: 'null',
  COUNCIL_OWNERS: 'owner@example.test', COUNCIL_NOTIFY_GENIE: 'false', FLABS_SITE_LIVE_ENABLED: 'false',
  PASSKEYS_RP_ID: 'localhost', PASSKEYS_ORIGINS: origin, LOG_CHANNEL: 'single',
};
const migrate = spawnSync('php', ['artisan', 'migrate', '--force', '--no-interaction'], { cwd: root, env, encoding: 'utf8', windowsHide: true });
assert.equal(migrate.status, 0, `migrate failed: ${migrate.stderr || migrate.stdout}`);

const server = spawn('php', ['-S', `127.0.0.1:${port}`, '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], { cwd: `${root}public`, env, stdio: 'ignore', windowsHide: true });
const browser = await chromium.launch({ headless: true });
const results = [];
const step = (name, detail = {}) => { results.push({ name, ...detail }); console.log(`ok  ${name}`); };

try {
  for (let i = 0; i < 100; i++) {
    const up = await fetch(`http://127.0.0.1:${port}/`).then(async (r) => { await r.text(); return r.status; }).catch(() => 0);
    if (up === 200) break;
    await new Promise((r) => setTimeout(r, 200));
  }
  const context = await browser.newContext({ viewport: { width: 1280, height: 800 } });
  const page = await context.newPage();
  page.setDefaultTimeout(20_000);
  const errors = [];
  page.on('pageerror', (e) => errors.push(`pageerror on ${page.url()}: ${e.message}`));
  page.on('console', (m) => { if (m.type() === 'error') errors.push(`console on ${page.url()}: ${m.text()}`); });

  const path = () => new URL(page.url()).pathname;
  const settle = async (href) => {
    await page.waitForURL((u) => new URL(u).pathname === href);
    await page.waitForSelector(`[data-testid="lab-menu"] a[aria-current="page"][href="${href}"]`);
    // The page crossfade briefly holds the outgoing page, menu and all; wait
    // until only the incoming one is left before reading anything.
    await page.waitForFunction(() => document.querySelectorAll('[data-testid="lab-menu"]').length === 1);
  };
  // The menu as markup, with the current item's class and aria-current replaced
  // by a non-current item's: whatever is left must be the same on every page.
  const menuMarkup = () => page.evaluate(() => {
    const menu = document.querySelector('[data-testid="lab-menu"]').cloneNode(true);
    const items = [...menu.querySelectorAll('a')];
    const current = items.filter((a) => a.getAttribute('aria-current') === 'page');
    const plain = items.find((a) => a.getAttribute('aria-current') !== 'page');
    for (const a of current) { a.removeAttribute('aria-current'); a.className = plain.className; }
    return { html: menu.outerHTML, current: current.map((a) => a.getAttribute('href')) };
  });

  // 1. From / to Owner passkeys, by clicking.
  await page.goto(`${origin}/`);
  await settle('/');
  await page.click('[data-testid="lab-nav-owner-passkeys"]');
  await settle('/owner/passkeys');
  await page.screenshot({ path: `${out}/owner-passkeys-from-home.png` });
  step('/ -> Owner passkeys by clicking the menu', { url: page.url() });

  const items = await page.$$eval('[data-testid="lab-menu"] a', (as) => as.map((a) => ({ key: a.dataset.testid.replace('lab-nav-', ''), href: a.getAttribute('href'), label: a.textContent.trim() })));
  assert.deepEqual(items.map((i) => i.key), ['flow', 'docs', 'sites', 'records', 'judging', 'spend', 'owner-passkeys'], 'the menu order');

  // 2 + 3. Every item from every other; the markup compared on each page.
  const markups = new Map();
  for (const from of items) {
    for (const to of items) {
      if (to.key === from.key) continue;
      await page.goto(`${origin}${from.href}`);
      await settle(from.href);
      await page.click(`[data-testid="lab-nav-${to.key}"]`);
      await settle(to.href);
      const { html, current } = await menuMarkup();
      assert.deepEqual(current, [to.href], `on ${to.href} exactly that item is current`);
      markups.set(to.href, html);
    }
    step(`from ${from.label}: every other item clicked`);
  }
  assert.equal(markups.size, items.length);
  assert.equal(new Set(markups.values()).size, 1, `the menu markup differs between pages:\n${[...markups].map(([k, v]) => `${k}\n${v}`).join('\n')}`);
  step('the menu markup is identical on every page apart from the current item', { pages: [...markups.keys()] });

  // 4. Each section's sub-page tabs, and a screenshot of every top-level page.
  for (const item of items) {
    await page.goto(`${origin}${item.href}`);
    await settle(item.href);
    await page.screenshot({ path: `${out}/${item.key}.png` });
    const tabs = await page.$$eval('[data-testid="lab-sections"] a', (as) => as.map((a) => ({ key: a.dataset.testid, href: a.getAttribute('href') })));
    for (const tab of tabs) {
      await page.click(`[data-testid="${tab.key}"]`);
      await page.waitForURL((u) => new URL(u).pathname === tab.href);
      await page.waitForSelector(`[data-testid="${tab.key}"][aria-current="page"]`);
      assert.equal(path(), tab.href);
      const { current } = await menuMarkup();
      assert.deepEqual(current, [item.href], `${tab.href} keeps ${item.label} current`);
    }
    step(`${item.label}: ${tabs.length} section tab(s) clicked`, { tabs: tabs.map((t) => t.href) });
  }

  // 5. Nothing went wrong in the console along the way.
  assert.deepEqual(errors, [], 'console or page errors');
  step('no console errors and no page errors');
} finally {
  await browser.close();
  server.kill();
  writeFileSync(`${out}/results.json`, JSON.stringify(results, null, 2));
}
console.log(`screenshots + results: ${out}`);
