// A second, independent test: pages laid out and drawn by the runner's own Chrome, not by our code,
// with kinds of damage that are written separately from src/degrade.rs.
import fs from 'node:fs';
import path from 'node:path';
import zlib from 'node:zlib';
import { execFileSync } from 'node:child_process';
const [chrome, out] = process.argv.slice(2);
fs.mkdirSync(out, { recursive: true });
let seed = 20260;
const rnd = () => { seed = (seed * 1103515245 + 12345) % 2147483648; return seed / 2147483648; };
const pick = (a) => a[Math.floor(rnd() * a.length)];
const lines = (n) => fs.readFileSync(`text/test-${n}.txt`, 'utf8').split('\n').filter(Boolean);
const T = Object.fromEntries(['prose', 'small', 'heads', 'items', 'names', 'streets', 'towns'].map((n) => [n, lines(n)]));
const esc = (s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;');
const fonts = [['Lato', 11], ['DejaVu Serif', 9.5], ['DejaVu Sans', 9.5], ['Liberation Serif', 11.5]];

function decodePng(b) {
  let p = 8, w, h, type; const idat = [];
  while (p < b.length) {
    const n = b.readUInt32BE(p), t = b.toString('latin1', p + 4, p + 8), d = b.subarray(p + 8, p + 8 + n);
    if (t === 'IHDR') { w = d.readUInt32BE(0); h = d.readUInt32BE(4); type = d[9]; if (d[8] !== 8 || d[12]) throw new Error('unexpected PNG'); }
    if (t === 'IDAT') idat.push(d);
    p += 12 + n;
  }
  const ch = { 0: 1, 2: 3, 6: 4 }[type], raw = zlib.inflateSync(Buffer.concat(idat)), row = w * ch;
  const px = new Uint8Array(row * h), g = new Float32Array(w * h);
  for (let y = 0; y < h; y++) {
    const f = raw[y * (row + 1)];
    for (let i = 0; i < row; i++) {
      const a = i >= ch ? px[y * row + i - ch] : 0, u = y ? px[(y - 1) * row + i] : 0, c = i >= ch && y ? px[(y - 1) * row + i - ch] : 0;
      const q = a + u - c, pa = Math.abs(q - a), pb = Math.abs(q - u), pc = Math.abs(q - c);
      px[y * row + i] = raw[y * (row + 1) + 1 + i] + [0, a, u, (a + u) >> 1, pa <= pb && pa <= pc ? a : pb <= pc ? u : c][f];
    }
    for (let x = 0; x < w; x++) { const i = y * row + x * ch; g[y * w + x] = ch === 1 ? px[i] : 0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]; }
  }
  return { w, h, g };
}
const pgm = (f, { w, h, g }) => fs.writeFileSync(f, Buffer.concat([Buffer.from(`P5\n${w} ${h}\n255\n`), Buffer.from(Uint8ClampedArray.from(g).buffer)]));

/** Pure black and white, as many office scanners store it. */
function bilevel({ w, h, g }) { return { w, h, g: g.map((v) => (v + (rnd() - 0.5) * 60 > 150 ? 255 : 0)) }; }
/** A photocopy of a slightly curled page: swollen ink, a wave in the lines, a tilt, pepper and salt, a dark edge. */
function photocopy({ w, h, g }) {
  const o = new Float32Array(w * h), deg = (rnd() * 3 - 1.5) * Math.PI / 180, amp = 1 + rnd() * 2, ph = rnd() * 6;
  const at = (x, y) => (x < 0 || y < 0 || x >= w || y >= h ? 255 : g[y * w + x]);
  for (let y = 0; y < h; y++) for (let x = 0; x < w; x++) {
    const sx = x - (y - h / 2) * deg, sy = y + (x - w / 2) * deg + amp * Math.sin(x / w * 5 + ph);
    const ix = Math.floor(sx), iy = Math.floor(sy), fx = sx - ix, fy = sy - iy;
    const s = (at(ix, iy) * (1 - fx) + at(ix + 1, iy) * fx) * (1 - fy) + (at(ix, iy + 1) * (1 - fx) + at(ix + 1, iy + 1) * fx) * fy;
    const near = Math.min(s, 0.5 * s + 0.5 * at(ix + 1, iy), 0.5 * s + 0.5 * at(ix, iy + 1));
    let v = 40 + near * 0.78 - 45 * Math.exp(-x / (w * 0.03));
    const r = rnd();
    if (r < 0.0015) v = 60; else if (r > 0.9985) v = 240;
    o[y * w + x] = v + (rnd() + rnd() - 1) * 14;
  }
  return { w, h, g: o };
}

for (let i = 0; i < 8; i++) {
  const [font, size] = fonts[i % 4], used = [], invoice = i % 2 === 1;
  const say = (s) => { used.push(s); return esc(s); };
  const prose = [...T.prose];
  const take = () => prose.splice(Math.floor(rnd() * prose.length), 1)[0];
  let b = `<h1>${say(pick(T.heads))}</h1>`;
  for (const l of ['names', 'streets', 'towns']) b += `<div>${say(pick(T[l]))}</div>`;
  for (let k = 0; k < (invoice ? 1 : 4); k++) b += `<p>${say(take())}</p>`;
  if (invoice) {
    b += '<table><tr>' + ['Item', 'Qty', 'Price', 'Amount'].map((s) => `<th>${say(s)}</th>`).join('') + '</tr>';
    for (let k = 0; k < 9; k++) {
      const q = 1 + Math.floor(rnd() * 30), c = 95 + Math.floor(rnd() * 20000), m = (v) => (v / 100).toLocaleString('en-GB', { minimumFractionDigits: 2 });
      b += '<tr>' + [T.items[(k * 7 + i) % T.items.length], String(q), '£' + m(c), '£' + m(q * c)].map((s) => `<td>${say(s)}</td>`).join('') + '</tr>';
    }
    b += '</table>';
  }
  b += `<h2>${say(pick(T.heads))}</h2><p style="text-align:justify">${say(take())}</p><p><i>${say(take())}</i></p><small>${say(pick(T.small))}</small>`;
  const css = `body{margin:20mm;width:170mm;font:${size}pt/1.4 '${font}';color:#111;font-kerning:normal;font-variant-ligatures:common-ligatures;-webkit-font-smoothing:antialiased}
    h1{font-size:1.9em}h2{font-size:1.3em}table{width:100%;border-spacing:0 .35em}td+td,th+th{text-align:right}th:first-child{text-align:left}small{font-size:.78em;display:block}`;
  const html = path.resolve(out, 'page.html');
  fs.writeFileSync(html, `<!doctype html><meta charset="utf-8"><style>${css}</style>${b}`);
  for (const [kind, dpi, hurt] of [['plain', 300, (x) => x], ['bilevel', 200, bilevel], ['copy', 200, photocopy]]) {
    const png = path.resolve(out, 'page.png');
    execFileSync(chrome, ['--headless=new', '--no-sandbox', '--disable-gpu', '--disable-lcd-text', '--hide-scrollbars', `--force-device-scale-factor=${dpi / 96}`, '--window-size=794,1123', `--screenshot=${png}`, 'file://' + html], { stdio: 'ignore' });
    const n = `browser-${kind}-${String(i).padStart(2, '0')}-${font.replaceAll(' ', '')}-${invoice ? 'invoice' : 'letter'}-${dpi}`;
    pgm(path.join(out, n + '.pgm'), hurt(decodePng(fs.readFileSync(png))));
    fs.writeFileSync(path.join(out, n + '.txt'), used.join('\n') + '\n');
  }
}
fs.rmSync(path.join(out, 'page.html')); fs.rmSync(path.join(out, 'page.png'));
