// Which first-party packages the SSR process EXECUTED, from the directory its
// NODE_V8_COVERAGE wrote on exit.
//
//   node ssr-coverage.mjs <coverage-dir> <result.json>
//
// Vite leaves dependencies external in an SSR build, so most kit code runs
// straight from node_modules and counts by its path; anything bundled into
// bootstrap/ssr/*.js is mapped through that file's source map.
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { loadedPackages } from './loaded.mjs';

const [, , dir, out] = process.argv;
const entries = [];
let files = 0;
for (const name of readdirSync(dir)) {
  if (!name.endsWith('.json')) continue;
  files++;
  entries.push(...(JSON.parse(readFileSync(join(dir, name), 'utf8')).result ?? []));
}
// The lab's own loopback preload ran in the process; it is the instrument, not the host.
const host = entries.filter((e) => !/lanes[\\/]node[\\/]kit-site[\\/]/.test(String(e.url ?? '')));

writeFileSync(out, JSON.stringify({ files, ...loadedPackages(host, { resolveScript: () => null }) }, null, 1));
