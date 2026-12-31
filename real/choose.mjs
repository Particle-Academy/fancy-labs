// Chooses the 180 pages and splits them by document, before any engine has read one.
// The order comes from a checksum of the document number, so nobody picks; the exclusions were made by looking at small pictures.
import fs from 'node:fs';
import crypto from 'node:crypto';
const all = fs.readFileSync('real/candidates.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')[0]);
const out = new Map(fs.readFileSync('real/left-out.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')));
for (const k of out.keys()) if (!all.includes(k)) throw new Error('unknown page ' + k);
// Drafts and copies of one letter, and the four folders of one journey, stay on one side.
const same = ['194785 194787', '194791 194792', '194802 194803', '194804 194805', '194861 195020', '194862 194863', '194871 194872', '194884 194885', '194891 194892', '194897 194898', '194905 194906', '194793 194806', '1553934 1553935 1553936 1553937'];
const group = {};
for (const s of same) for (const n of s.split(' ')) group[n] = s.split(' ')[0];
const key = (s) => crypto.createHash('sha256').update('real-2026-12-31 ' + s).digest('hex');
const rows = [];
for (const [src, tune, frozen, cap] of [['ford', 40, 80, 3], ['fdr', 20, 40, 1]]) {
  const docs = {};
  for (const p of all) if (p.startsWith(src + '-') && !out.has(p)) (docs[p.split('-')[1]] ??= []).push(p);
  const sets = {};
  for (const [d, v] of Object.entries(docs)) (sets[group[d] ?? d] ??= []).push(...v.sort((a, b) => key(a) < key(b) ? -1 : 1).slice(0, cap).sort());
  const order = Object.keys(sets).sort((a, b) => key(a) < key(b) ? -1 : 1);
  let n = 0, t = 0;
  for (const g of order) for (const p of sets[g]) {
    // A document begun on the tuning side ends there: its surplus pages are dropped, not moved.
    const side = n < tune ? 'tuning' : t < frozen ? 'frozen' : null;
    if (side === 'frozen' && rows.some((r) => r[1] === 'tuning' && r[2] === g)) { out.set(p, 'not needed'); continue; }
    if (!side) { out.set(p, 'not needed'); continue; }
    side === 'tuning' ? n++ : t++;
    rows.push([p, side, g]);
  }
  console.log(src, 'documents', Object.keys(docs).length, 'eligible', Object.values(docs).flat().length, 'after the cap', Object.values(sets).flat().length, 'tuning', n, 'frozen', t);
}
fs.writeFileSync('real/split.csv', 'page,part,document\n' + rows.sort().map((r) => r.join(',')).join('\n') + '\n');
