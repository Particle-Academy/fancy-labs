// The checked references must have paired marks and be there for every page.
import fs from 'node:fs';
let bad = 0;
for (const p of fs.readFileSync('real/split.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')[0])) {
  const t = fs.readFileSync(`real/checked/${p}.txt`, 'utf8');
  let d = 0;
  for (const c of t) { if (c === '⟦') d++; if (c === '⟧') d--; if (d < 0 || d > 1) break; }
  if (d || t.length < 60 || /illegible|redacted text/i.test(t)) { console.log(p, d, t.length); bad++; }
}
console.log(bad, 'to look at');
