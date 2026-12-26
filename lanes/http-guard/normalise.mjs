// The `http-guard` benchmark's normaliser leg: @particle-academy/fancy-http-errors,
// imported as a consumer imports it, run in Node over the responses the Laravel
// and FastAPI hosts REALLY sent (status, headers and body as captured).
//
//   node lanes/http-guard/normalise.mjs <in.json> <out.json>
//
// in:  {"responses": [{"host", "id", "status", "headers": {name: value}, "body"}]}
// out: {"package", "version", "outputs": {host: {id: normalise(...) | null}}, "errors": []}
//
// Run with NODE_V8_COVERAGE by the runner, so what LOADED is measured, not assumed.
import { readFileSync, writeFileSync } from 'node:fs';

const [, , inFile, outFile] = process.argv;
const out = { package: '@particle-academy/fancy-http-errors', version: null, outputs: {}, errors: [] };

try {
    const { normalise } = await import('@particle-academy/fancy-http-errors');
    out.version = (await import('@particle-academy/fancy-http-errors/package.json', {with: {type: 'json'}})).default.version ?? null;
    const input = JSON.parse(readFileSync(inFile, 'utf8'));
    for (const r of input.responses) {
        out.outputs[r.host] ??= {};
        try {
            out.outputs[r.host][r.id] = normalise({ status: r.status, headers: r.headers, body: r.body });
        } catch (e) {
            out.errors.push(`${r.host} ${r.id}: ${e?.constructor?.name ?? 'Error'}`);
        }
    }
} catch (e) {
    out.errors.push(`the normaliser did not load: ${e?.constructor?.name ?? 'Error'}: ${e?.message ?? ''}`);
}

writeFileSync(outFile, JSON.stringify(out, null, 1));
