// Run-window V8 evidence. Never consume files a candidate can plant in
// NODE_V8_COVERAGE. This is instrumentation, not an OS sandbox for hostile code.
import {createHash} from 'node:crypto';
import {readFileSync, realpathSync, statSync} from 'node:fs';
import {dirname, join, relative, isAbsolute} from 'node:path';
import {fileURLToPath} from 'node:url';
import {Session} from 'node:inspector/promises';

function contained(root, path) {
  const rel = relative(root, path);
  return rel !== '..' && !rel.startsWith('../') && !rel.startsWith('..\\') && !isAbsolute(rel);
}

function ownerOf(source, root) {
  let directory = dirname(source);
  while (contained(root, directory) && directory !== root) {
    try {
      const manifest = JSON.parse(readFileSync(join(directory, 'package.json'), 'utf8'));
      return typeof manifest.name === 'string' && manifest.name.startsWith('@particle-academy/')
        ? {name: manifest.name, root: directory} : null;
    } catch (error) {
      if (error.code !== 'ENOENT') throw error;
    }
    directory = dirname(directory);
  }
  return null;
}

export function compactFlowCoverage(profile, base) {
  if (!Array.isArray(profile.result)) throw new Error('Invalid V8 Flow profile');
  const root = realpathSync(join(base, 'node_modules'));
  const packages = new Set();
  const sources = [];
  const excluded = [];
  for (const entry of profile.result) {
    if (typeof entry.url !== 'string' || !entry.url.startsWith('file:')) continue;
    const path = realpathSync(fileURLToPath(entry.url));
    const packagePath = path.replaceAll('\\', '/').includes('/node_modules/@particle-academy/');
    if (!contained(root, path)) {
      if (packagePath) throw new Error('A measured first-party Flow source escaped the retained environment');
      continue;
    }
    const owner = ownerOf(path, root);
    if (owner === null) continue;
    if (!statSync(path).isFile()) throw new Error('A measured Flow source is not a file');
    const functions = Array.isArray(entry.functions) ? entry.functions : [];
    // A file first evaluated during the window mixes initialization with
    // subsequent calls. Refuse credit for that file rather than guessing.
    if (functions.some(fn => (fn.functionName ?? '') === '' && fn.ranges?.[0]?.startOffset === 0 && fn.ranges[0].count > 0)) {
      excluded.push({package: owner.name, path, reason: 'module-evaluated-during-run'});
      continue;
    }
    const executed = functions.flatMap(fn => {
      const range = fn.ranges?.[0];
      return range && range.count > 0 ? [{name: fn.functionName ?? '', start: range.startOffset, end: range.endOffset, count: range.count}] : [];
    });
    if (executed.length === 0) continue;
    packages.add(owner.name);
    sources.push({package: owner.name, package_root: owner.root, path,
      sha256: createHash('sha256').update(readFileSync(path)).digest('hex'), functions: executed});
  }
  sources.sort((a, b) => a.path.localeCompare(b.path));
  return {schema: 'v8-functions-v2', phase: 'graph', files: sources.length, packages: [...packages].sort(), sources, excluded};
}

export async function measureFlowExecution(operation, base) {
  const session = new Session();
  session.connect();
  try {
    await session.post('Profiler.enable');
    await session.post('Profiler.startPreciseCoverage', {callCount: true, detailed: true});
    const value = await operation();
    try {
      const profile = await session.post('Profiler.takePreciseCoverage');
      return {value, measurement: compactFlowCoverage(profile, base)};
    } catch (error) {
      return {value, measurement_error: String(error?.message ?? error)};
    }
  } finally {
    try { await session.post('Profiler.stopPreciseCoverage'); } catch {}
    try { await session.post('Profiler.disable'); } catch {}
    session.disconnect();
  }
}
