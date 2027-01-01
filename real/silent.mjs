// How many mistakes come without a warning? Uses readings that were already made, with the certainty of every line.
// node real/silent.mjs <part> [check]   (check: only the 17 tuning pages that were not practice lines)
//
// A line is marked when its certainty is under the limit. Two ways to treat the lines the engine drops (under 0.7, or under
// 0.85 when shorter than 5 characters): `today` they vanish without a mark; `told` they are passed on as marked lines.
import fs from 'node:fs'; import { align, plain, reference, words } from './score.mjs';
const [part, only] = process.argv.slice(2);
const csv = (f, s = ',') => fs.readFileSync(f, 'utf8').trim().split('\n').slice(1).map((l) => l.split(s));
const use = Object.fromEntries(csv('real/practice.csv'));
const pages = csv('real/split.csv').filter((r) => r[1] === part && (!only || use[r[0]] === only)).map((r) => r[0]);
const log = {}; for (const r of csv(`real/result-certainty-${part}.tsv`, '\t')) (log[r[0]] ??= []).push({ top: +r[1], c: +r[3], kept: r[4] === 'kept', t: r.slice(5).join(' ') });
const digit = /[0-9]/;

// The words of a page, each with the lines it came from; a word split at the end of a line is joined as in scoring.
function tokens(segs) {
  const out = []; let last = null;
  segs.forEach((s, k) => {
    const w = plain(s.t).split(/\s+/).filter(Boolean), prev = out.at(-1);
    if (prev && last !== null && last !== s.top && /[A-Za-z]-$/.test(prev.w) && /^[a-z]/.test(w[0] ?? '')) { prev.w = prev.w.slice(0, -1) + w.shift(); prev.s.push(k); }
    for (const x of w) out.push({ w: x, s: [k] });
    if (s.t) last = s.top;
  });
  return out;
}
function study(p, told) {
  const segs = log[p].filter((s) => s.t !== '' && (told || s.kept)), tk = tokens(segs);
  const ref = reference(fs.readFileSync(`real/checked/${p}.txt`, 'utf8')), rw = words(ref);
  const ops = align(rw.c, rw.free, tk.map((t) => t.w));
  const conf = (ks) => Math.min(...ks.map((k) => (segs[k].kept ? segs[k].c : 0)));
  for (const s of segs) Object.assign(s, { ok: 0, bad: 0, junk: 0, free: 0, edge: 0 });
  // Every typed word: right or not, and the certainty of the line it stands in (null: in no line at all).
  const W = []; let run = [];
  const close = (j) => {
    if (!run.length) return;
    const a = tk[j - 1]?.s.at(-1), b = tk[j]?.s[0], inside = a !== undefined && a === b;
    for (const i of run) W.push({ w: rw.c[i], i, ok: false, lost: true, c: inside ? conf([a]) : null, near: Math.min(a === undefined ? 1 : conf([a]), b === undefined ? 1 : conf([b])) });
    if (inside) segs[a].bad += run.length; else if (run.length <= 3) for (const k of [a, b]) if (k !== undefined) segs[k].edge++;
    run = [];
  };
  let j = 0;
  for (const [k, i, jj] of ops) {
    if (k === 'd') { run.push(i); continue; }
    if (k === 'f') continue;
    close(j); j = jj + 1;
    const ks = tk[jj].s;
    if (k === '=' || k === 's') {
      if (rw.free[i]) { for (const q of ks) segs[q].free++; continue; }
      W.push({ w: rw.c[i], i, ok: k === '=', lost: false, c: conf(ks), got: tk[jj].w }); for (const q of ks) segs[q][k === '=' ? 'ok' : 'bad']++;
    } else for (const q of ks) segs[q][k === 'x' ? 'free' : 'junk']++;
  }
  close(j);
  W.sort((a, b) => a.i - b.i);
  // Digits and decimal points: compared letter by letter over the whole page, so that a blank inside a number is not a wrong digit.
  const at = []; let from = 0;
  for (let k = 0; k <= ref.c.length; k++) if (k === ref.c.length || ref.c[k] === ' ') { if (k > from) at.push(from); from = k + 1; }
  const wrong = new Set(), added = {};
  const co = align(ref.c, ref.free, [...tk.map((t) => t.w).join(' ')]), text = tk.map((t) => t.w).join(' ');
  for (const [k, i, jj] of co) { if (k === 's' || k === 'd') wrong.add(i); if (k === 'i' && digit.test([...text][jj])) added[i] = (added[i] ?? 0) + 1; }
  for (const x of W) {
    const a = [...x.w], isNum = a.map((c, k) => digit.test(c) || ('.,'.includes(c) && digit.test(a[k - 1] ?? '') && digit.test(a[k + 1] ?? ''))), bad = a.map((c, k) => wrong.has(at[x.i] + k));
    const n = (f) => a.filter((c, k) => f(c, k)).length;
    x.num = a.some((c) => digit.test(c)); x.nums = n((c, k) => isNum[k]); x.points = n((c, k) => isNum[k] && !digit.test(c));
    x.numBad = n((c, k) => isNum[k] && bad[k]); x.pointBad = n((c, k) => isNum[k] && bad[k] && !digit.test(c));
    x.blank = !x.ok && !bad.some(Boolean) && !x.lost; x.numExtra = x.num ? a.slice(1).reduce((q, c, k) => q + (added[at[x.i] + k + 1] ?? 0), 0) : 0;
  }
  return { p, W, segs: segs.map((s) => ({ ...s, typed: s.ok + s.bad > 0 && s.ok + s.bad >= s.junk + s.free, right: s.ok > 0 && !s.bad && !s.junk && !s.edge && !s.free })) };
}
const pc = (a, b) => (b ? (100 * a / b).toFixed(2) + '%' : '-'), LIM = [0.7, 0.8, 0.85, 0.9, 0.92, 0.94, 0.95, 0.96, 0.97, 0.98, 0.99];
for (const told of [false, true]) {
  const all = pages.map((p) => study(p, told));
  for (const [name, f] of [['Ford', 'ford'], ['Roosevelt', 'fdr'], ['all', '']]) {
    const v = all.filter((q) => q.p.startsWith(f)), W = v.flatMap((q) => q.W), N = W.filter((x) => x.num), S = v.flatMap((q) => q.segs), L = S.filter((s) => s.typed), R = L.filter((s) => s.right), sum = (a, k) => a.reduce((n, x) => n + (x[k] ?? 0), 0);
    console.log(`\n### ${part}${only ? ' ' + only : ''}, ${name}, dropped lines ${told ? 'told' : 'today'}: ${v.length} pages, ${W.length} words (${W.filter((x) => !x.ok).length} wrong, ${W.filter((x) => x.c === null).length} of them in no line), ${N.length} words with a digit (${N.filter((x) => !x.ok).length} wrong), ${sum(W, 'nums')} digit characters (${sum(W, 'numBad')} wrong; decimal points and thousands commas ${sum(W, 'points')}, wrong ${sum(W, 'pointBad')}; digits added ${sum(W, 'numExtra')}), ${L.length} typed lines (${R.length} right), ${S.length - L.length} other lines\n`);
    console.log('| Limit | silent wrong words | of these in no line | of these only a blank wrong | silent wrong digit words | silent wrong digit characters | right lines marked | typed lines marked | other lines marked |\n|---|---|---|---|---|---|---|---|---|');
    for (const t of LIM) {
      const silent = (x) => !x.ok && (x.c === null || x.c >= t), m = (a) => a.filter((s) => !s.kept || s.c < t).length, O = S.filter((s) => !s.typed);
      const w = W.filter(silent), n = N.filter(silent);
      console.log(`| ${t} | ${pc(w.length, W.length)} (${w.length}) | ${w.filter((x) => x.c === null).length} | ${w.filter((x) => x.blank).length} | ${pc(n.length, N.length)} (${n.length}) | ${pc(sum(n, 'numBad'), sum(W, 'nums'))} (${sum(n, 'numBad')}) | ${pc(m(R), R.length)} (${m(R)}) | ${pc(m(L), L.length)} | ${m(O)} of ${O.length} |`);
    }
    if (told) {
      console.log('\n| Certainty | typed lines | fully right | words wrong in them | other lines |\n|---|---|---|---|---|');
      const E = [0, 0.5, 0.7, 0.85, 0.9, 0.93, 0.95, 0.97, 0.98, 0.99, 1.01];
      for (let k = 0; k + 1 < E.length; k++) { const b = L.filter((s) => s.c >= E[k] && s.c < E[k + 1]), r = b.filter((s) => s.right).length, o = S.filter((s) => !s.typed && s.c >= E[k] && s.c < E[k + 1]).length; console.log(`| ${E[k]} to ${E[k + 1] > 1 ? 1 : E[k + 1]} | ${b.length} | ${pc(r, b.length)} | ${pc(sum(b, 'bad'), sum(b, 'bad') + sum(b, 'ok'))} | ${o} |`); }
    }
  }
  if (told && process.env.LIST) for (const q of all) for (const x of q.W) if (x.num && !x.ok) console.log(q.p, x.w, '>', x.got ?? 'LOST', x.c, x.blank ? 'blank' : '', x.numBad);
  if (told && process.env.SURE) for (const q of all) for (const x of q.W) if (!x.ok && (x.c === null || x.c >= +process.env.SURE)) console.log(q.p, x.w, '>', x.got ?? 'LOST', x.c, x.blank ? 'blank' : '');
}
