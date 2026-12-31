// First draft of the checked references: the published text with struck-out words and known stamps marked ⟦ ⟧.
import fs from 'node:fs';
import { toText } from './totext.mjs';
const raw = process.argv[2];
fs.mkdirSync('real/checked', { recursive: true });
const stamp = /^(File scanned|Scanned from|Digitized from|DECLASSIFIED|DECLAS|REGRADED|UNCLASSIFIED$|E[.] ?O[.]|MR ?\d|NSC |BY |By .*NARA|CLASSIFIED BY|EXEMPT|SCHEDULE OF|AUTOMATICALLY|WITH PORTIONS|.*NARA,? DATE|.*(XGDS|GDS) ?[(]\d[)]|State (Dept|Review)|.*GERALD R[.]? FORD LIBRARY)/i;
for (const p of fs.readFileSync('real/split.csv', 'utf8').trim().split('\n').slice(1).map((l) => l.split(',')[0])) {
  let h = fs.readFileSync(`${raw}/html/${p}.html`, 'utf8').replace(/<s>/g, '⟦').replace(/<[/]s>/g, '⟧');
  h = h.replace(/<ol.*?<[/]ol>/gs, (o) => { let n = 0; return o.replace(/<li>/g, () => `<li>${++n}. `); });
  const t = toText(h).trim().split('\n').map((l) => stamp.test(l.replace(/[⟦⟧]/g, '')) ? `⟦${l.replace(/[⟦⟧]/g, '')}⟧` : l).join('\n').replace(/⟦⟧/g, '');
  fs.writeFileSync(`real/checked/${p}.txt`, t + '\n');
}
