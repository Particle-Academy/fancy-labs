// Which first-party npm packages the Node host EXECUTED, from the directory its
// NODE_V8_COVERAGE wrote on exit.
//
//   node node-coverage.mjs <coverage-dir> <result.json>
//
// The host script itself (node-host.mjs, the fixture's app code) is not a
// package and is filtered out; what is left loaded straight from
// node_modules counts by its path (lanes/node/kit-site/loaded.mjs).
import { existsSync, readdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , dir, out] = process.argv;
const entries = [];
let files = 0;
for (const name of existsSync(dir) ? readdirSync(dir) : []) {
  if (!name.endsWith('.json')) continue;
  files++;
  entries.push(...(JSON.parse(readFileSync(join(dir, name), 'utf8')).result ?? []));
}
const packages = entries.filter((e) => !/[\\/]node-host\.mjs$/.test(String(e.url ?? '')));

writeFileSync(out, JSON.stringify({ files, ...loadedPackages(packages, { resolveScript: () => null }) }, null, 1));
