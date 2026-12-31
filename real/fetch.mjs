// Fetches the scans and the published text of the candidate pages, one request at a time. Runs on the runner only.
import fs from 'node:fs';
import crypto from 'node:crypto';
if (process.env.GITHUB_ACTIONS !== 'true') { console.error('runner only'); process.exit(1); }
const UA = 'ocr-trial/1.0 (https://github.com/Particle-Academy/fancy-labs)';
const out = process.argv[2] ?? 'out/raw';
fs.mkdirSync(`${out}/html`, { recursive: true });
fs.mkdirSync(`${out}/scan`, { recursive: true });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
async function get(url) {
  for (let i = 0; i < 10; i++) {
    await sleep(1000 + i * 15000);
    const r = await fetch(url, { headers: { 'User-Agent': UA } });
    if (r.ok) return Buffer.from(await r.arrayBuffer());
    console.log('retry', r.status, url);
  }
  throw new Error('no answer for ' + url);
}
const api = async (host, q) => JSON.parse(await get(`https://${host}/w/api.php?` + new URLSearchParams({ format: 'json', formatversion: '2', ...q })));
const pages = fs.readFileSync('real/candidates.csv', 'utf8').trim().split('\n').slice(1).map((l) => { const [id, pageid, revid] = l.split(','); return { id, pageid, revid }; });
const files = {};
for (const p of pages) {
  const j = await api('en.wikisource.org', { action: 'parse', oldid: p.revid, prop: 'text', disablelimitreport: '1', disableeditsection: '1' });
  fs.writeFileSync(`${out}/html/${p.id}.html`, j.parse.text);
  p.file = 'File:' + j.parse.title.replace(/^Page:/, '').replace(/[/][0-9]+$/, '');
  files[p.file] = p.id.replace(/-p[0-9]+$/, '');
}
const log = [];
for (const [title, id] of Object.entries(files)) {
  const j = await api('commons.wikimedia.org', { action: 'query', prop: 'imageinfo', iiprop: 'url|size|sha1|extmetadata', iiextmetadatafilter: 'LicenseShortName', titles: title });
  const i = j.query.pages[0].imageinfo[0];
  const d = await get(i.url);
  const sha1 = crypto.createHash('sha1').update(d).digest('hex');
  if (sha1 !== i.sha1) throw new Error('wrong checksum: ' + id);
  if (i.extmetadata.LicenseShortName.value !== 'Public domain') throw new Error('not public domain: ' + id);
  fs.writeFileSync(`${out}/scan/${id}.${new URL(i.url).pathname.split('.').pop().toLowerCase()}`, d);
  log.push(`${id},${j.query.pages[0].pageid},${sha1},${d.length}`);
}
fs.writeFileSync(`${out}/files.csv`, 'document,commons_page_id,sha1,bytes\n' + log.join('\n') + '\n');
console.log(pages.length, 'pages from', log.length, 'files');
