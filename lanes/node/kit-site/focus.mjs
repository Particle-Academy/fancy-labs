// Focus and hidden-island probes for the kit site inspector (inspect.mjs), run
// inside the page. Kept in their own module so tests/browser/kit-inspector-focus.mjs
// can drive the very same code against fixtures, each must-pass case beside a
// must-still-fail twin.
//
// installProbe(page) defines window.__labFocus with:
//
//  indicator(el)  Is focus on `el` visible? Yes when `el` itself paints an
//      outline or a box-shadow (the original rule), or when a NEAR element
//      paints a ring BECAUSE `el` is focused: an ancestor up to 2 levels (a
//      ColorPicker swatch around its hidden input, a Pillbox wrapper) or a
//      direct child (a FileBrowser treeitem's row). "Because" is measured: the
//      near element's rings are read with `el` focused, then with it blurred,
//      and only a ring present focused and absent blurred counts, so an
//      always-on border or ring cannot pass the check. Each read waits for CSS
//      transitions to finish first (a ring fading in reads as 0.07 px at 1 %).
//      Focus is put back on `el` afterwards, so a Tab walk carries on from it.
//
//  hiddenIsland(root, rule)  An island DECLARED intentionally invisible
//      (resources/kit-site/hidden-islands.json) still has to prove it:
//        'visible-on-focus'    it holds a focusable element that, focused from
//                              the keyboard, gets a box and a visible focus
//                              indicator (a visually-hidden SkipLink);
//        'hidden-fields-only'  everything it renders is hidden form fields:
//                              at least one input, every input type=hidden or
//                              shut away (inert and aria-hidden: a honeypot),
//                              nothing else focusable and nothing else with a
//                              box; and, when the declaration names them
//                              (`requires`), the configured mode attribute is
//                              one of the declared values (a builtin Captcha).

export async function installProbe(page) {
  await page.evaluate(probe);
}

/** Focus `el` from the keyboard so :focus-visible applies: focus, then Shift+Tab and Tab back. */
export async function keyboardFocus(page, handle) {
  await handle.focus();
  await page.keyboard.press('Shift+Tab');
  await page.keyboard.press('Tab');
  return page.evaluate((el) => document.activeElement === el, handle);
}

/**
 * Check 5: a Tab walk reaches every interactive element, in DOM order, with
 * visible focus (indicator() above) and no trap.
 *
 * The step limit is generous: a native date or time input takes a Tab per
 * field (day, month, year, ...) and an <audio>/<video controls> a Tab per
 * built-in button, none of which is a separate element. A walk that uses every
 * step without leaving the page is reported as EXHAUSTED (`exhausted: true`,
 * with how far it got), never folded into "unreached": the two mean different
 * things (a trap, or more stops than the limit, against controls Tab skips).
 */
export async function tabWalk(page) {
  await installProbe(page);
  const tabbables = await page.evaluate(() => {
    const selector = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"], audio[controls], video[controls]';
    const visible = [...document.querySelectorAll(selector)].filter((el) => {
      if (el.closest('[inert], [aria-hidden="true"]')) return false;
      const r = el.getBoundingClientRect();
      const st = getComputedStyle(el);
      return r.width > 0 && r.height > 0 && st.visibility !== 'hidden' && st.display !== 'none' && el.tabIndex >= 0;
    });
    // A radio group is ONE Tab stop (arrow keys move within it): the checked
    // radio if there is one, else the first. Counting every radio would report
    // correct keyboard behaviour as unreachable controls.
    const groups = new Map();
    for (const el of visible) {
      if (el.type === 'radio' && el.name) {
        const key = `${el.form ? [...document.forms].indexOf(el.form) : -1}:${el.name}`;
        const current = groups.get(key);
        if (!current || (!current.checked && el.checked)) groups.set(key, el);
      }
    }
    const keep = new Set(groups.values());
    const els = visible.filter((el) => !(el.type === 'radio' && el.name) || keep.has(el));
    els.forEach((el, i) => el.setAttribute('data-lab-tab', String(i)));
    // Tab stops INSIDE one element: native date/time fields and media controls.
    const inner = (el) => (el.tagName === 'INPUT' && ['date', 'time', 'datetime-local', 'month', 'week'].includes(el.type) ? 6 : 0)
      + (['AUDIO', 'VIDEO'].includes(el.tagName) ? 12 : 0);
    return els.map((el, i) => ({ i, tag: el.tagName.toLowerCase(), name: (el.getAttribute('aria-label') || el.textContent || el.getAttribute('name') || '').trim().slice(0, 60), positive: el.tabIndex > 0, inner: inner(el) }));
  });

  // Start the walk at the TOP of the page. Blurring is not enough: the browser
  // keeps its focus navigation starting point where focus last was (a
  // hidden-island check may have focused a SkipLink mid-page), and Tab would
  // continue from there. A throwaway focus target at the start of <body> moves
  // the starting point; it is removed after the first Tab.
  await page.evaluate(() => {
    document.activeElement?.blur?.();
    const start = document.createElement('span');
    start.tabIndex = -1;
    start.setAttribute('data-lab-walk-start', '');
    document.body.prepend(start);
    start.focus({ preventScroll: true });
    window.scrollTo(0, 0);
  });
  const seen = [];
  const invisible = [];
  const via = {};
  let escaped = false;
  let last = null;
  const limit = 2 * tabbables.reduce((n, t) => n + 1 + t.inner, 0) + 24;
  let steps = 0;
  for (; steps < limit; steps++) {
    await page.keyboard.press('Tab');
    if (steps === 0) await page.evaluate(() => document.querySelector('[data-lab-walk-start]')?.remove());
    // Each element is measured once, on arrival: measuring blurs and refocuses
    // it, which would put a date input or media control back on its FIRST
    // inner stop every time and walk it forever.
    const at = await page.evaluate(async (measured) => {
      const el = document.activeElement;
      if (!el || el === document.body) return { body: true };
      const raw = el.getAttribute('data-lab-tab') ?? el.closest('[data-lab-tab]')?.getAttribute('data-lab-tab');
      const k = raw === null || raw === undefined ? null : Number(raw);
      const name = (el.getAttribute('aria-label') || el.textContent || '').trim().slice(0, 60);
      if (k !== null && measured.includes(k)) return { k, again: true, tag: el.tagName.toLowerCase(), name };
      const shown = await window.__labFocus.indicator(el);
      return { k, visible: shown.visible, via: shown.via, tag: el.tagName.toLowerCase(), name };
    }, seen);
    if (at.body) {
      if (seen.length > 0) {
        escaped = true;
        steps++;
        break;
      }
      continue;
    }
    // Wrapped round: the walk left the page and came back to the first stop.
    // Only when focus ARRIVES there from elsewhere: a date input's day, month
    // and year are Tab stops of one element, and staying on it is not a wrap.
    if (at.k !== null && seen.length > 1 && at.k === seen[0] && last !== seen[0]) {
      escaped = true;
      steps++;
      break;
    }
    last = at.k;
    if (at.again) continue;
    if (at.k !== null && !seen.includes(at.k)) seen.push(at.k);
    if (!at.visible) invisible.push(`${at.tag} ${at.name}`);
    else if (at.via !== 'self') via[`${at.tag} ${at.name}`] = at.via;
  }

  const unreached = tabbables.filter((t) => !seen.includes(t.i)).map((t) => `${t.tag} ${t.name}`);
  let outOfOrder = 0;
  for (let i = 1; i < seen.length; i++) if (seen[i] < seen[i - 1] && !tabbables[seen[i]]?.positive) outOfOrder++;
  const exhausted = !escaped;

  return {
    tabbable: tabbables.length,
    reached: seen.length,
    unreached,
    outOfOrder,
    exhausted,
    steps,
    limit,
    // A trap is only claimed when the walk could see the page out and did not.
    trapped: false,
    focusInvisible: [...new Set(invisible)],
    focusVia: via,
  };
}

/**
 * Check an island declared intentionally invisible against its rule.
 * Needs installProbe(page) first. Leaves nothing focused.
 *
 * @returns {Promise<{ok: boolean, detail: string}>}
 */
export async function hiddenIsland(page, root, rule, requires = []) {
  if (rule === 'hidden-fields-only') {
    return page.evaluate(([r, req]) => window.__labFocus.hiddenFieldsOnly(r, req), [root, requires]);
  }
  if (rule === 'visible-on-focus') {
    const target = (await root.evaluateHandle((r) => r.querySelector(window.__labFocus.focusableSelector))).asElement();
    if (!target) return { ok: false, detail: 'holds nothing focusable, so nothing can make it visible' };
    if (!(await keyboardFocus(page, target))) return { ok: false, detail: 'could not be focused from the keyboard' };
    const seen = await page.evaluate(async (el) => {
      const ind = await window.__labFocus.indicator(el);
      const box = window.__labFocus.hasBox(el);
      el.blur();
      return { box, ind };
    }, target);
    if (!seen.box) return { ok: false, detail: 'gets no box even when focused' };
    if (!seen.ind.visible) return { ok: false, detail: 'gets a box when focused but no visible focus indicator' };
    return { ok: true, detail: `focused, it has a box and a focus ring (${seen.ind.via})` };
  }
  return { ok: false, detail: `unknown hidden-island rule "${rule}"` };
}

function probe() {
  if (window.__labFocus) return;
  const canvas = document.createElement('canvas');
  canvas.width = 1;
  canvas.height = 1;
  const ctx = canvas.getContext('2d', { willReadFrequently: true });

  // Any CSS colour (oklch, oklab, color-mix results, rgb) as one rgba key, by painting it.
  const rgba = (color) => {
    ctx.clearRect(0, 0, 1, 1);
    ctx.fillStyle = 'rgba(0, 0, 0, 0)';
    ctx.fillStyle = color;
    ctx.fillRect(0, 0, 1, 1);
    const [r, g, b, a] = ctx.getImageData(0, 0, 1, 1).data;
    return { key: `${r},${g},${b},${a}`, alpha: a };
  };

  const splitTop = (s) => {
    const out = [];
    let depth = 0;
    let cur = '';
    for (const ch of s) {
      if (ch === '(') depth++;
      if (ch === ')') depth--;
      if (ch === ',' && depth === 0) {
        out.push(cur.trim());
        cur = '';
      } else cur += ch;
    }
    if (cur.trim()) out.push(cur.trim());
    return out;
  };

  // The rings a node paints: visible outline and visible box-shadow layers, as keys.
  const rings = (node) => {
    const st = getComputedStyle(node);
    const out = [];
    const ow = parseFloat(st.outlineWidth) || 0;
    if (st.outlineStyle !== 'none' && ow >= 1) {
      const c = rgba(st.outlineColor);
      if (c.alpha > 0) out.push(`outline:${Math.round(ow)}:${c.key}`);
    }
    if (st.boxShadow && st.boxShadow !== 'none') {
      for (const layer of splitTop(st.boxShadow)) {
        const color = layer.match(/(rgba?|hsla?|oklch|oklab|lab|lch|color)\([^)]*\)|#[0-9a-f]{3,8}\b/i)?.[0];
        if (!color) continue;
        const c = rgba(color);
        if (c.alpha === 0) continue;
        const nums = layer.replace(color, ' ').replace('inset', ' ').match(/-?[\d.]+px/g)?.map((n) => parseFloat(n)) ?? [];
        const [x = 0, y = 0, blur = 0, spread = 0] = nums;
        if (Math.abs(x) < 0.5 && Math.abs(y) < 0.5 && blur < 0.5 && spread < 0.5) continue;
        out.push(`shadow:${/\binset\b/.test(layer) ? 'inset' : 'out'}:${Math.round(x)},${Math.round(y)},${Math.round(blur)},${Math.round(spread)}:${c.key}`);
      }
    }
    return out;
  };

  // The original rule, for the focused element itself.
  const ownVisible = (el) => {
    const st = getComputedStyle(el);
    const outline = st.outlineStyle !== 'none' && parseFloat(st.outlineWidth) > 0;
    const shadow = st.boxShadow && st.boxShadow !== 'none';
    return Boolean(outline || shadow);
  };

  const frame = () => new Promise((r) => requestAnimationFrame(() => requestAnimationFrame(r)));
  const settle = async (nodes) => {
    await frame();
    const running = nodes.flatMap((n) => n.getAnimations ? n.getAnimations().filter((a) => typeof CSSTransition !== 'undefined' && a instanceof CSSTransition) : []);
    if (running.length) {
      await Promise.race([Promise.allSettled(running.map((a) => a.finished)), new Promise((r) => setTimeout(r, 1500))]);
      await frame();
    }
  };

  const near = (el) => {
    const out = [];
    let a = el.parentElement;
    for (let i = 1; i <= 2 && a && a !== document.body; i++, a = a.parentElement) out.push({ via: `ancestor:${i}`, node: a });
    for (const child of el.children) out.push({ via: 'child', node: child });
    return out;
  };

  const indicator = async (el) => {
    if (!el || el === document.body) return { visible: false, via: null };
    const around = near(el);
    await settle([el, ...around.map((n) => n.node)]);
    if (ownVisible(el)) return { visible: true, via: 'self' };
    const focused = around.map((n) => rings(n.node));
    el.blur();
    await settle([el, ...around.map((n) => n.node)]);
    const blurred = around.map((n) => rings(n.node));
    try {
      el.focus({ focusVisible: true, preventScroll: true });
    } catch {
      el.focus();
    }
    await settle([el, ...around.map((n) => n.node)]);
    for (let i = 0; i < around.length; i++) {
      const added = focused[i].filter((r) => !blurred[i].includes(r));
      if (added.length > 0) return { visible: true, via: around[i].via, ring: added[0] };
    }
    return { visible: false, via: null };
  };

  const focusableSelector = 'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"]), [contenteditable="true"]';
  const hasBox = (n) => {
    const r = n.getBoundingClientRect();
    return r.width > 0 && r.height > 0;
  };

  // Hidden from everyone: inside an inert, aria-hidden container (a honeypot
  // field: no keyboard, no assistive technology, off-screen by design).
  const shut = (n) => Boolean(n.closest('[inert]') && n.closest('[aria-hidden="true"]'));
  const hiddenFieldsOnly = (root, requires = []) => {
    for (const { attribute, values } of requires) {
      const holder = root.querySelector(`[${attribute}]`);
      const value = holder?.getAttribute(attribute) ?? null;
      if (!values.includes(value)) return { ok: false, detail: `${attribute} is ${value === null ? 'absent' : `"${value}"`}, not a mode declared to render only hidden fields (${values.join(', ')})` };
    }
    const inputs = [...root.querySelectorAll('input')];
    if (inputs.length === 0) return { ok: false, detail: 'renders no form field at all' };
    const shown = inputs.filter((i) => i.type !== 'hidden' && !shut(i));
    if (shown.length) return { ok: false, detail: `renders ${shown.length} field(s) that are not hidden` };
    const reachable = [...root.querySelectorAll(focusableSelector)].filter((n) => !shut(n));
    if (reachable.length) return { ok: false, detail: `holds ${reachable.length} focusable element(s)` };
    const boxed = [...root.querySelectorAll('*')].filter((n) => !shut(n) && hasBox(n));
    if (boxed.length) return { ok: false, detail: `${boxed.length} element(s) inside it have a box` };
    return { ok: true, detail: `${inputs.length} hidden field(s) and nothing else` };
  };

  window.__labFocus = { indicator, rings, hiddenFieldsOnly, focusableSelector, hasBox };
}
