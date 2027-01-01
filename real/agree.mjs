// Places where two engines read the same thing and the reference says something else: candidates for a mistake in the reference.
// node real/agree.mjs <reference dir> <part> <engine dir> <engine dir>
import fs from 'node:fs'; import { page, mistakes } from './score.mjs';
const [ref, part, a, b] = process.argv.slice(2);
const pages = fs.readFileSync('real/split.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')).filter((r) => r[1] === part).map((r) => r[0]);
let n = 0, chars = 0;
for (const p of pages) {
  const get = (d) => page(fs.readFileSync(`${ref}/${p}.txt`, 'utf8'), fs.readFileSync(`${d}/${p}-300.txt`, 'utf8'));
  const x = get(a), y = get(b), k = new Set(mistakes(y).map((m) => m.join('|')));
  for (const m of mistakes(x)) if (k.has(m.join('|'))) {
    const c = x.r.c, near = c.slice(Math.max(0, m[2] - 25), m[2]).join('') + '>>' + c.slice(m[2], m[2] + m[0].length).join('') + '<<' + c.slice(m[2] + m[0].length, m[2] + m[0].length + 20).join('');
    console.log(`${p}\t${JSON.stringify(m[0])}\t${JSON.stringify(m[1])}\t${near}`); n++; chars += Math.max([...m[0]].length, [...m[1]].length);
  }
}
console.log(n, 'places,', chars, 'characters');
