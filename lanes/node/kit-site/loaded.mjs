// Which first-party npm packages EXECUTED, from V8 coverage
// (.ai/plans/lab-full-kit-site-benchmark.md, section 3).
//
// A package counts when one of its functions ran (count > 0), not when its
// module was merely evaluated: a bundle flattens every module body into the
// script's top level, so "the script ran" would credit every package in it.
// That is why the whole-script entry (offset 0 covering the script) is skipped.
//
// Browser scripts are bundles: each executed function's start is mapped
// through the build's source map to a `node_modules/@particle-academy/<pkg>/`
// path. SSR scripts that Vite left external are loaded straight from
// node_modules and count by their own path.

import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { lookup, offsetToPosition } from './sourcemap.mjs';

const PACKAGE = /node_modules[\\/](@particle-academy)[\\/]([a-z0-9._-]+)[\\/]/gi;

/** The first-party package a source path is inside (innermost node_modules), or null. */
export function packageOfSource(path) {
  let last = null;
  for (const match of String(path).matchAll(PACKAGE)) last = `${match[1].toLowerCase()}/${match[2].toLowerCase()}`;
  return last;
}

/**
 * @param {Array<{url:string, functions:Array<{functionName:string, ranges:Array<{startOffset:number,endOffset:number,count:number}>}>}>} entries
 * @param {{resolveScript:(url:string)=>string|null}} options  maps a served URL to the built file on disk
 * @returns {{packages:string[], scripts:number, unmapped:string[]}}
 */
export function loadedPackages(entries, { resolveScript }) {
  const packages = new Set();
  const unmapped = new Set();
  let scripts = 0;

  for (const entry of entries ?? []) {
    const url = String(entry.url ?? '');
    if (url === '' || url.startsWith('node:') || url.startsWith('internal')) continue;

    const ran = (entry.functions ?? []).filter((fn) => {
      const first = fn.ranges?.[0];
      // V8 reports the script's top level as an unnamed function at offset 0.
      return first && first.count > 0 && !(first.startOffset === 0 && (fn.functionName ?? '') === '');
    });
    if (ran.length === 0) continue;
    scripts++;

    // Loaded straight from node_modules (SSR externals): the path is the answer.
    const direct = url.startsWith('file:') ? packageOfSource(fileURLToPath(url)) : null;
    if (direct !== null) {
      packages.add(direct);
      continue;
    }
    // Any other file loaded from node_modules is third-party: not a kit
    // package, and not something a source map is owed for.
    if (url.startsWith('file:') && /[\\/]node_modules[\\/]/.test(fileURLToPath(url))) continue;

    const file = url.startsWith('file:') ? fileURLToPath(url) : resolveScript(url);
    const script = file === null ? null : readScript(file);
    if (script === null) {
      unmapped.add(url);
      continue;
    }

    for (const fn of ran) {
      const { line, column } = offsetToPosition(script.text, fn.ranges[0].startOffset);
      const original = lookup(script.map, line, column);
      const pkg = original === null ? null : packageOfSource(original.source);
      if (pkg !== null) packages.add(pkg);
    }
  }

  return { packages: [...packages].sort(), scripts, unmapped: [...unmapped].sort() };
}

const cache = new Map();

function readScript(file) {
  if (cache.has(file)) return cache.get(file);
  let result = null;
  try {
    const text = readFileSync(file, 'utf8');
    const named = /\/\/# sourceMappingURL=([^\s]+)\s*$/.exec(text)?.[1];
    const candidates = [named && !named.startsWith('data:') ? join(dirname(file), named) : null, `${file}.map`].filter(Boolean);
    const mapFile = candidates.find((c) => existsSync(c));
    if (mapFile) result = { text, map: JSON.parse(readFileSync(mapFile, 'utf8')) };
  } catch {
    result = null;
  }
  if (cache.size > 256) cache.clear();
  cache.set(file, result);
  return result;
}
