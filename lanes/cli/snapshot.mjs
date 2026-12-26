// Writes the `cli` benchmark's registry snapshot (lanes/cli/registry), the
// files the driver serves over loopback in place of https://ui.particle.academy.
//
//   node lanes/cli/snapshot.mjs <registry.json> <source-label> <node.json>... -- <item>...
//
// <registry.json> is the showcase's resources/registry/registry.json (the
// artifact /r/{slug}.json serves item for item); <node.json> is a node as
// /r/nodes/<slug>.json serves it. Each named item is copied with its whole
// registryDependencies closure, so every `add` the driver makes resolves here
// and nowhere else. Served bytes are the source's bytes: nothing is rewritten.
//
// The snapshot is committed. Regenerating it is a change to what the benchmark
// measures, and is reviewed as one.
import { mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const out = join(here, 'registry');
const args = process.argv.slice(2);
const split = args.indexOf('--');
if (split < 2) {
  console.error('usage: snapshot.mjs <registry.json> <source-label> <node.json>... -- <item>...');
  process.exit(2);
}
const [registryPath, source, ...nodePaths] = args.slice(0, split);
const wanted = args.slice(split + 1);

const all = new Map(JSON.parse(readFileSync(registryPath, 'utf8')).items.map((i) => [i.name, i]));
const closure = new Map();
const visit = (name) => {
  if (closure.has(name)) return;
  const item = all.get(name);
  if (!item) throw new Error(`${name} is not in ${registryPath}`);
  closure.set(name, item);
  for (const dep of item.registryDependencies ?? []) visit(dep);
};
wanted.forEach(visit);

rmSync(out, { recursive: true, force: true });
mkdirSync(join(out, 'r', 'nodes'), { recursive: true });
const write = (rel, body) => {
  mkdirSync(dirname(join(out, rel)), { recursive: true });
  writeFileSync(join(out, rel), JSON.stringify(body));
};

const items = [...closure.values()].sort((a, b) => a.name.localeCompare(b.name));
for (const item of items) write(`r/${item.name}.json`, item);
write('r/index.json', {
  $schema: 'https://ui.particle.academy/schema/registry.json',
  name: 'fancy-ui',
  homepage: 'https://ui.particle.academy',
  items: items.map((i) => ({ name: i.name, type: i.type, title: i.title, description: i.description, package: i.package, files: i.files.length, url: `/r/${i.name}.json` })),
});

const nodes = nodePaths.map((p) => JSON.parse(readFileSync(p, 'utf8')));
for (const node of nodes) write(`r/nodes/${node.kind.replace('@', '').replace('/', '__')}.json`, node);
write('r/nodes/index.json', {
  $schema: 'https://ui.particle.academy/schema/node-registry.json',
  name: 'Fancy Flow node marketplace',
  homepage: 'https://ui.particle.academy',
  items: nodes.map((n) => ({ kind: n.kind, title: n.title, description: n.description, category: n.category, runtimes: Object.keys(n.runtimes ?? {}), verified: n.verified === true,
    url: `/r/nodes/${n.kind.replace('@', '').replace('/', '__')}.json` })),
});

writeFileSync(join(out, 'SOURCE.json'), JSON.stringify({ source, requested: wanted, items: items.map((i) => i.name), nodes: nodes.map((n) => n.kind) }, null, 1) + '\n');
console.log(`${items.length} items, ${nodes.length} node(s) -> ${out}`);
