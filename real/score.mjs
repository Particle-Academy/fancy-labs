// Scores engine folders against a reference folder, page by page.
// node score.mjs <reference dir> <part> <out.json> <engine dir>...
// Line breaks never count. In the reference, text between the marks ⟦ and ⟧ is something that is not plain typing
// (a stamp, handwriting, a word struck out, the library's own line): an engine may read it or leave it.
import fs from 'node:fs';

const FOLD = { '‘': "'", '’': "'", '‚': "'", '`': "'", '´': "'", '“': '"', '”': '"', '„': '"', '″': '"', '–': '-', '—': '-', '−': '-', '…': '...', '•': '.', '·': '.', '½': '1/2', '\u00a0': ' ' };
export function plain(s) {
  s = s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/./gsu, (c) => FOLD[c] ?? c);
  s = s.replace(/_+/g, ' ');
  // A typed dash is two or three hyphens, with or without blanks.
  s = s.replace(/ *-( *-)+ */g, ' - ');
  // A row of full stops counts as three, however many there are and however they are spaced.
  s = s.replace(/ *[.]( ?[.]){2,}/g, '...');
  return s;
}
// A word split at the end of a line becomes whole again; the reference already has it whole.
export const joinLines = (s) => s.replace(/([A-Za-z])[-‐] *\n+ *([a-z])/g, '$1$2').replace(/\s+/g, ' ').trim();
export const reading = (s) => plain(joinLines(s)).replace(/ +/g, ' ').trim();
export function reference(s) {
  const o = { c: [], free: [] };
  let free = false, last = ' ';
  for (const ch of plain(joinLines(s))) {
    if (ch === '⟦') { free = true; continue; }
    if (ch === '⟧') { free = false; continue; }
    if (ch === ' ' && last === ' ') continue;
    o.c.push(ch); o.free.push(free); last = ch;
  }
  return o;
}
// Cheapest way from the reference to the reading; free reference items cost nothing to leave out.
// kinds: '=' equal, 's' changed, 'd' missing, 'f' free and missing, 'i' extra.
export function align(a, free, b) {
  const n = a.length, m = b.length, W = m + 1, D = new Uint16Array((n + 1) * W);
  for (let j = 1; j < W; j++) D[j] = j;
  for (let i = 1; i <= n; i++) {
    const f = free[i - 1] ? 0 : 1;
    D[i * W] = D[(i - 1) * W] + f;
    for (let j = 1; j < W; j++) {
      const up = D[(i - 1) * W + j] + f, left = D[i * W + j - 1] + 1, dg = D[(i - 1) * W + j - 1] + (a[i - 1] === b[j - 1] ? 0 : 1);
      D[i * W + j] = Math.min(up, left, dg);
    }
  }
  const ops = [];
  let i = n, j = m;
  while (i || j) {
    const v = D[i * W + j], f = i && free[i - 1] ? 0 : 1;
    if (i && j && a[i - 1] === b[j - 1] && v === D[(i - 1) * W + j - 1]) { ops.push(['=', --i, --j]); }
    else if (i && j && v === D[(i - 1) * W + j - 1] + 1) { ops.push([free[i - 1] ? 'x' : 's', --i, --j]); }
    else if (i && v === D[(i - 1) * W + j] + f) { ops.push([f ? 'd' : 'f', --i, j]); }
    else { ops.push(['i', i, --j]); }
  }
  return ops.reverse();
}
export function words(ref) {
  const w = [], free = [];
  let cur = '', fr = false;
  const end = () => { if (cur) { w.push(cur); free.push(fr); } cur = ''; fr = false; };
  ref.c.forEach((c, k) => { if (c === ' ') return end(); cur += c; fr ||= ref.free[k]; });
  end();
  return { c: w, free };
}
export function page(refText, text) {
  const r = reference(refText), t = reading(text), b = [...t];
  const ops = align(r.c, r.free, b);
  const wr = words(r), wt = t.split(' ').filter(Boolean), wo = align(wr.c, wr.free, wt);
  const count = (o, k) => o.filter((q) => k.includes(q[0])).length;
  // Words that turn up nowhere on the page, whatever the order.
  const bag = {}; for (const w of wt) bag[w] = (bag[w] ?? 0) + 1;
  let lost = 0; wr.c.forEach((w, k) => { if (wr.free[k]) return; if (bag[w] > 0) bag[w]--; else lost++; });
  return {
    chars: r.free.filter((f) => !f).length, wrong: count(ops, 's'), missing: count(ops, 'd'), extra: count(ops, 'ix'),
    words: wr.free.filter((f) => !f).length, wwrong: count(wo, 'sd'), wextra: count(wo, 'ix'), lost, ops, r, b,
  };
}
export function mistakes(q) {
  const out = [];
  let x = '', y = '', at = 0;
  const flush = () => { if (x || y) out.push([x, y, at]); x = y = ''; };
  for (const [k, i, j] of q.ops) {
    if (k === '=' || k === 'f') { flush(); continue; }
    if (!x && !y) at = i;
    if (k !== 'i') x += q.r.c[i];
    if (k !== 'd') y += q.b[j];
  }
  flush();
  return out;
}
export const sum = (v, k) => v.reduce((a, q) => a + q[k], 0);
export const pc = (a, b) => (100 * a / b).toFixed(2) + '%';
if (process.argv[1].endsWith('score.mjs')) {
  const [ref, part, out, ...engines] = process.argv.slice(2);
  const pages = fs.readFileSync('real/split.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')).filter((r) => r[1] === part).map((r) => r[0]);
  const res = {};
  console.log(`\n${part}, reference ${ref}\n`);
  console.log('| Engine | Pages | Characters misread or missed | Extra characters | Words wrong | Words lost, any order | Ford: chars / words | Roosevelt: chars / words | Median page | Worst page |');
  console.log('|---|---|---|---|---|---|---|---|---|---|');
  for (const e of engines) {
    const v = pages.map((p) => {
      const f = `${e}/${p}-300.txt`;
      if (!fs.existsSync(f)) console.log('MISSING ' + f);
      const q = page(fs.readFileSync(`${ref}/${p}.txt`, 'utf8'), fs.existsSync(f) ? fs.readFileSync(f, 'utf8') : '');
      const m = mistakes(q); delete q.ops; delete q.r; delete q.b;
      return { page: p, ...q, m };
    });
    res[e] = v;
    const bad = (u) => sum(u, 'wrong') + sum(u, 'missing');
    const F = v.filter((q) => q.page.startsWith('ford')), R = v.filter((q) => q.page.startsWith('fdr'));
    const rate = v.map((q) => (q.wrong + q.missing) / q.chars).sort((a, b) => a - b);
    const two = (u) => `${pc(bad(u), sum(u, 'chars'))} / ${pc(sum(u, 'wwrong'), sum(u, 'words'))}`;
    console.log(`| ${e.split('/').pop()} | ${v.length} | ${pc(bad(v), sum(v, 'chars'))} | ${pc(sum(v, 'extra'), sum(v, 'chars'))} | ${pc(sum(v, 'wwrong'), sum(v, 'words'))} | ${pc(sum(v, 'lost'), sum(v, 'words'))} | ${two(F)} | ${two(R)} | ${pc((rate[(rate.length - 1) >> 1] + rate[rate.length >> 1]) / 2, 1)} | ${pc(rate.at(-1), 1)} |`);
  }
  fs.writeFileSync(out, JSON.stringify(res));
}
