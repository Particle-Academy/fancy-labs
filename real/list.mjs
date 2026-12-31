// Lists the candidate pages on English Wikisource with their checked text. Runs on the runner only.
// One request at a time, with a pause, and only the address of the public repository as contact.
import fs from 'node:fs';
if (process.env.GITHUB_ACTIONS !== 'true') { console.error('runner only'); process.exit(1); }
const UA = 'ocr-trial/1.0 (https://github.com/Particle-Academy/fancy-labs)';
const out = process.argv[2] ?? 'out/list';
fs.mkdirSync(out, { recursive: true });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function api(host, q) {
  const url = `https://${host}/w/api.php?` + new URLSearchParams({ format: 'json', formatversion: '2', maxlag: '5', ...q });
  for (let i = 0; i < 12; i++) {
    await sleep(1000 + i * 8000);
    const r = await fetch(url, { headers: { 'User-Agent': UA } });
    const t = await r.text();
    if (!r.ok) { console.log('retry', r.status, t.slice(0, 120)); continue; }
    const j = JSON.parse(t);
    if (j.error) { console.log('retry', j.error.code); continue; }
    return j;
  }
  throw new Error('no answer for ' + url);
}
async function search(q) {
  const v = [];
  let more = {};
  do {
    const j = await api('en.wikisource.org', { action: 'query', list: 'search', srnamespace: '104', srlimit: '250', srinfo: 'totalhits', srprop: '', srsort: 'create_timestamp_asc', srsearch: q, ...more });
    v.push(...j.query.search.map((s) => s.title));
    console.log(q, j.query.searchinfo.totalhits, v.length);
    more = j.continue;
  } while (more);
  return [...new Set(v)];
}
const chunks = (v, n) => Array.from({ length: Math.ceil(v.length / n) }, (_, i) => v.slice(i * n, i * n + n));
const pages = [];
for (const [source, q] of [['ford', 'incategory:"Validated" intitle:"Gerald Ford Library"'], ['nara', 'incategory:"Validated" intitle:"NARA"']]) {
  for (const c of chunks(await search(q), 25)) {
    const j = await api('en.wikisource.org', { action: 'query', prop: 'revisions', rvprop: 'content|ids|timestamp', rvslots: 'main', titles: c.join('|') });
    for (const p of j.query.pages) {
      const r = p.revisions[0];
      // The names of the volunteers are not needed here; the page address leads to them for credit.
      const text = r.slots.main.content.replace(/user="[^"]*"/g, '');
      pages.push({ source, title: p.title, pageid: p.pageid, revid: r.revid, time: r.timestamp, text });
    }
  }
}
const files = {};
const fileOf = (t) => 'File:' + t.replace(/^Page:/, '').replace(/[/][0-9]+$/, '');
for (const c of chunks([...new Set(pages.map((p) => fileOf(p.title)))], 25)) {
  const j = await api('commons.wikimedia.org', { action: 'query', prop: 'imageinfo', iiprop: 'url|size|mime|sha1|extmetadata', iiextmetadatafilter: 'LicenseShortName|UsageTerms|DateTimeOriginal|Artist|ImageDescription', titles: c.join('|') });
  const back = Object.fromEntries((j.query.normalized ?? []).map((n) => [n.to, n.from]));
  for (const p of j.query.pages) {
    const i = p.imageinfo?.[0];
    files[back[p.title] ?? p.title] = i ? { url: i.url, width: i.width, height: i.height, bytes: i.size, pages: i.pagecount, mime: i.mime, sha1: i.sha1, meta: Object.fromEntries(Object.entries(i.extmetadata ?? {}).map(([k, v]) => [k, String(v.value).replace(/<[^>]*>/g, ' ').slice(0, 400)])) } : null;
  }
}
for (const p of pages) p.file = fileOf(p.title);
fs.writeFileSync(`${out}/list.json`, JSON.stringify({ pages, files }, null, 1));
console.log(pages.length, 'pages,', Object.keys(files).length, 'files,', Object.values(files).filter((f) => !f).length, 'not on Commons');
