// Pure helpers for the judging gates (gates.mjs). No browser, no I/O: every
// function here is unit-tested in tests/js/judging-gates.test.ts, so the parts
// of a gate that decide something are checked without a browser.

import { createHash } from 'node:crypto';

export function sha256(text) {
  return createHash('sha256').update(text).digest('hex');
}

export function median(values) {
  const v = values.filter((x) => typeof x === 'number' && Number.isFinite(x)).sort((a, b) => a - b);
  if (v.length === 0) return null;
  const mid = Math.floor(v.length / 2);
  return v.length % 2 === 1 ? v[mid] : (v[mid - 1] + v[mid]) / 2;
}

export function routeSlug(route) {
  return route.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '') || 'home';
}

// CLS as Core Web Vitals defines it: the largest SESSION WINDOW of layout
// shifts without recent input, where a window ends after a 1 s gap or at 5 s.
// Summing every shift instead would over-report a long page.
export function clsFromShifts(entries) {
  let best = 0;
  let current = 0;
  let windowStart = null;
  let last = null;
  for (const e of [...entries].sort((a, b) => a.startTime - b.startTime)) {
    if (e.hadRecentInput) continue;
    if (last === null || e.startTime - last > 1000 || e.startTime - windowStart > 5000) {
      current = 0;
      windowStart = e.startTime;
    }
    current += e.value;
    last = e.startTime;
    best = Math.max(best, current);
  }
  return Math.round(best * 10000) / 10000;
}

// Start tags in raw HTML, outside comments and the raw-text elements. Compared
// with what the browser's parser built, a difference means the parser had to
// repair the markup (a <div> inside a <p>, an <a> inside an <a>).
const RAW_TEXT = ['script', 'style', 'template', 'textarea', 'title'];
const IMPLIED = new Set(['html', 'head', 'body', 'tbody']);

export function startTagCounts(html) {
  let s = html.replace(/<!--[\s\S]*?-->/g, '');
  for (const tag of RAW_TEXT) {
    s = s.replace(new RegExp(`(<${tag}\\b[^>]*>)[\\s\\S]*?(</${tag}\\s*>)`, 'gi'), '$1$2');
  }
  const counts = {};
  for (const m of s.matchAll(/<([a-zA-Z][a-zA-Z0-9-]*)\b/g)) {
    const tag = m[1].toLowerCase();
    if (IMPLIED.has(tag)) continue;
    counts[tag] = (counts[tag] ?? 0) + 1;
  }
  return counts;
}

export function parseDiff(raw, parsed) {
  const out = [];
  for (const tag of new Set([...Object.keys(raw), ...Object.keys(parsed)])) {
    if (IMPLIED.has(tag) || tag.includes('-') || tag === 'svg' || tag === 'math') continue;
    if ((raw[tag] ?? 0) !== (parsed[tag] ?? 0)) out.push({ tag, raw: raw[tag] ?? 0, parsed: parsed[tag] ?? 0 });
  }
  return out.sort((a, b) => a.tag.localeCompare(b.tag));
}

export function duplicateIds(ids) {
  const seen = new Map();
  for (const id of ids) seen.set(id, (seen.get(id) ?? 0) + 1);
  return [...seen.entries()].filter(([, n]) => n > 1).map(([id, n]) => ({ id, count: n }));
}

function attr(tag, name) {
  const m = tag.match(new RegExp(`\\b${name}\\s*=\\s*("([^"]*)"|'([^']*)'|([^\\s>]+))`, 'i'));
  return m ? (m[2] ?? m[3] ?? m[4] ?? '') : null;
}

export function decodeEntities(s) {
  // `&amp;` last: decoded first, `&amp;lt;` would come out as `<` instead of `&lt;`.
  return s.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&nbsp;/g, ' ').replace(/&amp;/g, '&');
}

// What a crawler sees on the first byte, without running a script.
export function seoFromHtml(html) {
  const head = html.match(/<head\b[\s\S]*?<\/head>/i)?.[0] ?? '';
  const metas = [...head.matchAll(/<meta\b[^>]*>/gi)].map((m) => m[0]);
  const links = [...head.matchAll(/<link\b[^>]*>/gi)].map((m) => m[0]);
  const description = metas.find((m) => (attr(m, 'name') ?? '').toLowerCase() === 'description');
  const robots = metas.filter((m) => (attr(m, 'name') ?? '').toLowerCase() === 'robots').map((m) => attr(m, 'content') ?? '');
  const canonical = links.find((l) => (attr(l, 'rel') ?? '').toLowerCase().split(/\s+/).includes('canonical'));
  const body = html.replace(/<script\b[\s\S]*?<\/script\b[^>]*>/gi, '').replace(/<style\b[\s\S]*?<\/style\b[^>]*>/gi, '');
  const h1s = [...body.matchAll(/<h1\b[^>]*>([\s\S]*?)<\/h1>/gi)].map((m) => decodeEntities(m[1].replace(/<[^>]+>/g, '')).replace(/\s+/g, ' ').trim());
  // A reader without JavaScript (and document.title) takes the FIRST title.
  const titles = [...head.matchAll(/<title\b[^>]*>([\s\S]*?)<\/title>/gi)].map((m) => decodeEntities(m[1]).replace(/\s+/g, ' ').trim());
  return {
    title: titles[0] ?? null,
    titles,
    description: description ? decodeEntities(attr(description, 'content') ?? '').trim() : null,
    lang: attr(html.match(/<html\b[^>]*>/i)?.[0] ?? '', 'lang'),
    canonical: canonical ? attr(canonical, 'href') : null,
    noindex: robots.some((r) => /noindex/i.test(r)),
    h1Count: h1s.length,
    h1: h1s,
    hasNav: /<nav\b/i.test(body),
  };
}

// A landmark's STRUCTURE, for "the same header and footer on every page": text
// and per-page state (the current link's class or aria-current) are stripped,
// tags, nesting, hrefs, roles and labels are kept.
export function normaliseLandmark(outerHtml) {
  return outerHtml
    .replace(/<!--[\s\S]*?-->/g, '')
    .replace(/>[^<]+</g, '><')
    .replace(/\s(class|style|id|aria-current|data-[\w-]+|tabindex)\s*=\s*("[^"]*"|'[^']*'|[^\s>]+)/gi, '')
    .replace(/\s+/g, ' ')
    .replace(/\s>/g, '>')
    .trim();
}

export function sitemapLocs(xml) {
  return [...xml.matchAll(/<loc>\s*([^<]+?)\s*<\/loc>/gi)].map((m) => decodeEntities(m[1]));
}

export function samePath(href, origin) {
  try {
    const u = new URL(href, origin);
    return u.origin === new URL(origin).origin ? u.pathname : null;
  } catch {
    return null;
  }
}
