// The kit site inspector's focus, hidden-island and Tab-walk probes
// (lanes/node/kit-site/focus.mjs), driven in a real headless browser against
// fixtures. Every must-pass case has a must-still-fail twin, so the rules
// cannot be passed vacuously. Run by KitInspectorFocusBrowserTest in
// `composer test`; also `npm run test:kit-inspector-browser`.
//
// One headless browser, no window, no network: every fixture is setContent.

import assert from 'node:assert/strict';
import { existsSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { hiddenIsland, installProbe, keyboardFocus, tabWalk } from '../../lanes/node/kit-site/focus.mjs';

const root = fileURLToPath(new URL('../../', import.meta.url));
const pw = `${root}vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs`;
if (!existsSync(pw)) {
  console.log(`SKIP no Playwright at ${pw}`);
  process.exit(3);
}
const { chromium } = await import(pathToFileURL(pw).href);

const ring = 'box-shadow: 0 0 0 2px rgb(37, 99, 235)';
const fixtures = {
  self: `<button id="t">Go</button><style>#t{outline:none}#t:focus-visible{outline:2px solid rgb(37,99,235)}</style>`,
  parent: `<span class="w"><input id="t" style="outline:none"></span><style>.w:focus-within{${ring}}</style>`,
  parentNone: `<span class="w"><input id="t" style="outline:none"></span>`,
  parentAlways: `<span class="w" style="${ring}"><input id="t" style="outline:none"></span>`,
  grandparentTransition: `<div class="g"><div><input id="t" style="outline:none"></div></div><style>.g{transition:box-shadow .3s ease;box-shadow:0 0 0 0 rgba(37,99,235,0)}.g:has(input:focus-visible){box-shadow:0 0 0 2px rgba(37,99,235,.4)}</style>`,
  greatGrandparent: `<div class="g"><div><div><input id="t" style="outline:none"></div></div></div><style>.g:focus-within{${ring}}</style>`,
  swatch: `<span class="s" style="display:inline-block;width:24px;height:24px;box-shadow:0 0 0 1px rgb(113,113,122)"><input id="t" type="color" style="opacity:0;outline:none;width:24px;height:24px"></span><style>.s:focus-within{box-shadow:0 0 0 2px #fff, 0 0 0 4px rgb(37,99,235)!important}</style>`,
  childRow: `<div id="t" role="treeitem" tabindex="0" style="outline:none"><div class="row">reports</div></div><style>#t:focus-visible>.row{box-shadow:inset 0 0 0 2px rgba(37,99,235,.4)}</style>`,
  childRowAlways: `<div id="t" role="treeitem" tabindex="0" style="outline:none"><div class="row" style="box-shadow:inset 0 0 0 2px rgba(37,99,235,.4)">reports</div></div>`,

  skipOk: `<div id="isl"><a href="#main" class="sk">Skip to content</a></div><main id="main">x</main><style>.sk{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);outline:none}.sk:focus{position:static;width:auto;height:auto;clip-path:none}.sk:focus-visible{outline:2px solid rgb(37,99,235)}</style>`,
  skipNoBox: `<div id="isl"><a href="#main" class="sk">Skip to content</a></div><main id="main">x</main><style>.sk{position:absolute;width:0;height:0;overflow:hidden;outline:none}</style>`,
  skipNoRing: `<div id="isl"><a href="#main" class="sk">Skip to content</a></div><main id="main">x</main><style>.sk{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);outline:none}.sk:focus{position:static;width:auto;height:auto;clip-path:none}</style>`,
  captchaOk: `<div id="isl"><div data-fancy-captcha-mode="builtin"><div aria-hidden="true" inert style="position:absolute;left:-10000px;width:1px;height:1px;overflow:hidden"><label>Leave empty<input name="hp" type="text"></label></div><input type="hidden" name="started" value="1"><input type="hidden" name="pow" value="x"></div></div>`,
  captchaWidgetMode: `<div id="isl"><div data-fancy-captcha-mode="turnstile"><input type="hidden" name="token"></div></div>`,
  captchaVisibleField: `<div id="isl"><div data-fancy-captcha-mode="builtin"><input type="text" name="answer"><input type="hidden" name="started"></div></div>`,

  walk: `${Array.from({ length: 6 }, (_, i) => `<input type="date" aria-label="d${i}">`).join('')}<audio controls></audio><audio controls></audio>${Array.from({ length: 8 }, (_, i) => `<button>b${i}</button>`).join('')}<style>*:focus-visible{outline:2px solid blue}</style>`,
  trap: `<button>a</button><button id="b">b</button><button id="c">c</button><button>d</button><script>document.getElementById('c').addEventListener('keydown',e=>{if(e.key==='Tab'&&!e.shiftKey){e.preventDefault();document.getElementById('b').focus();}});</script><style>*:focus-visible{outline:2px solid blue}</style>`,
};

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ viewport: { width: 1000, height: 700 }, reducedMotion: 'reduce' });
const page = await context.newPage();
const errors = [];
page.on('pageerror', (e) => errors.push(e.message));
let failed = 0;
const caseOf = async (name, fn) => {
  try {
    await fn();
    console.log(`ok   ${name}`);
  } catch (e) {
    failed++;
    console.log(`FAIL ${name}: ${e.message.slice(0, 700)}`);
  }
};

const load = async (key) => {
  await page.setContent(`<!doctype html><html><body>${fixtures[key]}</body></html>`);
  await installProbe(page);
};
const focusOf = async (key) => {
  await load(key);
  const el = await page.$('#t');
  assert.ok(await keyboardFocus(page, el), 'the fixture element took keyboard focus');
  return page.evaluate((e) => window.__labFocus.indicator(e), el);
};
const islandOf = async (key, rule, requires = []) => {
  await load(key);
  return hiddenIsland(page, await page.$('#isl'), rule, requires);
};
const builtin = [{ attribute: 'data-fancy-captcha-mode', values: ['builtin'] }];

try {
  await caseOf('focus: the element\'s own ring passes', async () => assert.deepEqual(await focusOf('self'), { visible: true, via: 'self' }));
  await caseOf('focus: a parent ring that appears on focus passes (Pillbox wrapper)', async () => assert.equal((await focusOf('parent')).via, 'ancestor:1'));
  await caseOf('focus: TWIN no ring anywhere still fails', async () => assert.equal((await focusOf('parentNone')).visible, false));
  await caseOf('focus: TWIN a parent ring present even when blurred still fails', async () => assert.equal((await focusOf('parentAlways')).visible, false));
  await caseOf('focus: a grandparent ring that transitions in is measured after the transition', async () => assert.equal((await focusOf('grandparentTransition')).via, 'ancestor:2'));
  await caseOf('focus: TWIN a ring three levels up is too far and still fails', async () => assert.equal((await focusOf('greatGrandparent')).visible, false));
  await caseOf('focus: a swatch whose border ring gains a focus ring passes (ColorPicker)', async () => assert.equal((await focusOf('swatch')).via, 'ancestor:1'));
  await caseOf('focus: a child row ring that appears on focus passes (FileBrowser treeitem)', async () => assert.equal((await focusOf('childRow')).via, 'child'));
  await caseOf('focus: TWIN a child row ring present even when blurred still fails', async () => assert.equal((await focusOf('childRowAlways')).visible, false));
  await caseOf('focus: the element is focused again after the comparison', async () => {
    await focusOf('parent');
    assert.equal(await page.evaluate(() => document.activeElement?.id), 't');
  });

  await caseOf('hidden island: a SkipLink with a box and ring when focused passes', async () => assert.equal((await islandOf('skipOk', 'visible-on-focus')).ok, true));
  await caseOf('hidden island: TWIN a skip link with no box when focused still fails', async () => {
    const r = await islandOf('skipNoBox', 'visible-on-focus');
    assert.equal(r.ok, false);
    assert.match(r.detail, /no box/);
  });
  await caseOf('hidden island: TWIN a skip link with a box but no focus ring still fails', async () => {
    const r = await islandOf('skipNoRing', 'visible-on-focus');
    assert.equal(r.ok, false);
    assert.match(r.detail, /no visible focus indicator/);
  });
  await caseOf('hidden island: a builtin Captcha of hidden fields and an inert honeypot passes', async () => assert.equal((await islandOf('captchaOk', 'hidden-fields-only', builtin)).ok, true));
  await caseOf('hidden island: TWIN a Captcha in a widget mode still fails', async () => {
    const r = await islandOf('captchaWidgetMode', 'hidden-fields-only', builtin);
    assert.equal(r.ok, false);
    assert.match(r.detail, /turnstile/);
  });
  await caseOf('hidden island: TWIN a Captcha rendering a visible field still fails', async () => assert.equal((await islandOf('captchaVisibleField', 'hidden-fields-only', builtin)).ok, false));

  await caseOf('walk: native date fields and media controls do not exhaust the walk', async () => {
    await load('walk');
    const k = await tabWalk(page);
    assert.equal(k.exhausted, false, `exhausted after ${k.steps} of ${k.limit} steps`);
    assert.deepEqual(k.unreached, []);
  });
  await caseOf('walk: TWIN a focus trap is reported as exhausted, not as unreached', async () => {
    await load('trap');
    const k = await tabWalk(page);
    assert.equal(k.exhausted, true);
    assert.equal(k.steps, k.limit);
  });
  await caseOf('walk: starts at the top even when focus was last mid-page (after a SkipLink check)', async () => {
    await load('walk');
    await page.focus('button:nth-of-type(5)');
    const k = await tabWalk(page);
    assert.deepEqual(k.unreached, []);
    assert.equal(k.exhausted, false);
  });
  await caseOf('no page errors in the fixtures', async () => assert.deepEqual(errors, []));
} finally {
  await browser.close();
}

console.log(failed === 0 ? 'all passed' : `${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
