// node pages-of.mjs log textdir out.tsv : puts the page on every line of a certainty log, and proves it against the stored readings
import fs from 'node:fs';
const [log, dir, out] = process.argv.slice(2);
const all = fs.readFileSync(log, 'utf8').split('\n').map((l) => /^(\d\.\d{3}) (\d+)x(\d+) ?(.*)$/.exec(l)).filter(Boolean).map((m) => ({ c: +m[1], x: +m[2], y: +m[3], t: m[4] }));
const kept = (s) => s.t !== '' && !(s.c < 0.7 || ([...s.t].length < 5 && s.c < 0.85));
const names = fs.readdirSync(dir).filter((f) => f.endsWith('-300.txt')).sort(); const rows = []; let at = 0, soft = 0;
for (const [n, f] of names.entries()) {
  const want = fs.readFileSync(`${dir}/${f}`, 'utf8').replace(/\s+/g, ''); let got = '', end = at;
  while (got.length < want.length) { const s = all[end++]; if (!s) throw f; if (kept(s)) got += s.t.replace(/\s+/g, ''); }
  if (got !== want) { let i = 0; while (got[i] === want[i]) i++; throw new Error(f + ' differs at ' + i + ' ' + got.slice(i, i + 40) + ' / ' + want.slice(i, i + 40)); }
  // Dropped lines after the last kept one: the page ends where the height jumps back.
  if (n === names.length - 1) end = all.length; else { let k = end, best = 0, cut = end; while (k < all.length) { const d = all[k - 1].y - all[k].y; if (d > best) { best = d; cut = k; } if (kept(all[k])) break; k++; } end = cut; if (best < 300) { soft++; console.log('unsure page end', f, best); } }
  for (; at < end; at++) rows.push([f.replace('-300.txt', ''), all[at].y, all[at].x, all[at].c.toFixed(3), kept(all[at]) ? 'kept' : 'dropped', all[at].t].join('\t'));
}
fs.writeFileSync(out, 'page\ttop\tleft\tcertainty\tuse\ttext\n' + rows.join('\n') + '\n'); console.log(names.length, 'pages', rows.length, 'lines', rows.filter((r) => r.includes('\tdropped\t')).length, 'dropped;', soft, 'unsure');
