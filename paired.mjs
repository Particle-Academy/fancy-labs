// Paired by page: how often is ours better, and a bootstrap interval for the difference.
import fs from 'node:fs';
const [f, a, b, filter] = process.argv.slice(2); const m = {};
for (const l of fs.readFileSync(f, 'utf8').split('\n')) { const q = l.match(/^page (\S+) (\S+) (\d+)\/(\d+)/); if (q && q[2].includes(filter)) (m[q[1].replace(/^out\//, '').replace(/\/$/, '')] ??= {})[q[2]] = [+q[3], +q[4]]; }
const k = Object.keys(m[a]); let w = 0, l = 0; for (const p of k) { if (m[a][p][0] < m[b][p][0]) w++; if (m[a][p][0] > m[b][p][0]) l++; }
const S = (e, s) => { let x = 0, n = 0; for (const p of s) { x += m[e][p][0]; n += m[e][p][1]; } return 100 * x / n; };
const d = []; for (let i = 0; i < 20000; i++) { const s = k.map(() => k[Math.floor(Math.random() * k.length)]); d.push(S(a, s) - S(b, s)); } d.sort((x, y) => x - y);
console.log(filter, a, S(a, k).toFixed(3), b, S(b, k).toFixed(3), `better on ${w}, worse on ${l} of ${k.length}`, 'difference 95%:', d[500].toFixed(2), d[19500].toFixed(2));
