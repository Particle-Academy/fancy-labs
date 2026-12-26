// Resolve the fixture's bare imports from its retained environment while keeping
// the real fixture script, arguments and ESM import conditions.
import * as nodeModule from 'node:module';
import {resolve} from 'node:path';
import {pathToFileURL} from 'node:url';

const [, , root, script] = process.argv;
if (!root || !script) throw new Error('A fixture environment and script are required');
const target = pathToFileURL(resolve(script)).href;
const parent = pathToFileURL(resolve(root, 'package.json')).href;
if (process.argv.includes('--flabs-strict-npm')) {
  if (typeof nodeModule.registerHooks !== 'function') throw new Error('Retained Node candidates require Node 22.15 or later with synchronous module hooks');
  const {strictFixtureResolve} = await import('./fixture-strict.mjs');
  nodeModule.registerHooks({resolve: strictFixtureResolve({root: resolve(root, 'node_modules'), parent, target})});
} else {
  nodeModule.register(new URL('./fixture-loader.mjs', import.meta.url), {data: {parent, target}});
}
process.argv.splice(1, 2);
await import(target);
