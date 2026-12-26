// Which first-party npm packages the Node sidecar EXECUTED, from the directory
// its NODE_V8_COVERAGE wrote on exit.
//
//   node coverage.mjs <coverage-dir> <result.json>
//
// The sidecar script itself (lanes/sidecar) is the lab's fixture, not a
// package, and is filtered out; what is left loaded straight from
// node_modules counts by its path (lanes/node/kit-site/loaded.mjs).
import { readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { loadedPackages, packageOfSource } from '../../node/kit-site/loaded.mjs';

const [, , dir, out, expectedBase] = process.argv;
const entries = [];
let files = 0;
for (const name of readdirSync(dir)) {
  if (!name.endsWith('.json')) continue;
  files++;
  entries.push(...(JSON.parse(readFileSync(join(dir, name), 'utf8')).result ?? []));
}
if (expectedBase) {
  const root = resolve(expectedBase, 'node_modules').toLowerCase() + sep;
  for (const entry of entries) {
    if (!String(entry.url ?? '').startsWith('file:')) continue;
    const file = resolve(fileURLToPath(entry.url));
    if (packageOfSource(file) && !file.toLowerCase().startsWith(root)) {
      throw new Error('A first-party package loaded outside the selected fixture environment');
    }
  }
}
const fixture = entries.filter((e) => !/lanes[\\/]sidecar[\\/]|lanes[\\/]node[\\/]fixture-(?:entry|loader)\.mjs/.test(String(e.url ?? '')));

writeFileSync(out, JSON.stringify({ files, ...loadedPackages(fixture, { resolveScript: () => null }) }, null, 1));
