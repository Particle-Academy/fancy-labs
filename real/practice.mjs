// Within the tuning part only: a quarter of its documents is kept out of practice, to check a trained model on. Writes real/practice.csv.
import fs from 'node:fs'; import { createHash } from 'node:crypto';
const rows = fs.readFileSync('real/split.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')).filter((r) => r[1] === 'tuning');
const out = ['page,use'];
for (const s of ['ford', 'fdr']) {
  const mine = rows.filter((r) => r[0].startsWith(s)), docs = [...new Set(mine.map((r) => r[2]))].sort((a, b) => (createHash('sha256').update('practice' + a).digest('hex') < createHash('sha256').update('practice' + b).digest('hex') ? -1 : 1));
  const held = new Set(); let n = 0; for (const d of docs) { if (n >= mine.length / 4) break; held.add(d); n += mine.filter((r) => r[2] === d).length; }
  for (const r of mine) out.push(`${r[0]},${held.has(r[2]) ? 'check' : 'practice'}`);
}
fs.writeFileSync('real/practice.csv', out.join('\n') + '\n'); console.log(out.filter((l) => l.endsWith('check')).join(' '));
