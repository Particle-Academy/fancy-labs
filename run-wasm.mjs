// Reads every page with the WebAssembly build and writes the text and the time per page.
import fs from 'node:fs';
import path from 'node:path';
const [wasm, model, dir, out] = process.argv.slice(2);
const { instance } = await WebAssembly.instantiate(fs.readFileSync(wasm), {});
const x = instance.exports;
const give = (bytes) => { const p = x.reserve(bytes.length); new Uint8Array(x.memory.buffer, p, bytes.length).set(bytes); return p; };
const m = fs.readFileSync(model);
if (!x.model(give(m), m.length)) throw new Error('the model did not load');
fs.mkdirSync(out, { recursive: true });
let times = '';
process.on('exit', () => console.log(`${path.basename(out)}: ${(x.memory.buffer.byteLength / 1048576).toFixed(0)} MB of memory at most`));
for (const f of fs.readdirSync(dir).filter((f) => f.endsWith('.pgm')).sort()) {
  const d = fs.readFileSync(path.join(dir, f));
  const [w, h] = d.subarray(3, 20).toString('latin1').split(/[^0-9]/).map(Number);
  const px = d.subarray(d.length - w * h);
  const t = performance.now();
  const n = x.read(give(px), w, h);
  times += `${f.slice(0, -4)} ${Math.round(performance.now() - t)}\n`;
  fs.writeFileSync(path.join(out, f.slice(0, -4) + '.txt'), new Uint8Array(x.memory.buffer, x.text(), n));
}
fs.writeFileSync(path.join(out, 'times.log'), times);
