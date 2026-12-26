// The `git-adapter` benchmark's TypeScript twin driver: the candidate adapter,
// imported from the benchmark's own fixture project as a consumer's code
// imports it, driven through every scenario of one provider against the lab's
// fake provider server. The PHP twin (drive.php) runs the same scenarios.
//
//   node --max-http-header-size=262144 lanes/git-adapter/drive.mjs <job.json>
//
// job: {"scenarios", "provider", "fixture", "control", "out"}
//
// The header-size flag lets a 100 KB Link header REACH the adapter: with
// Node's default 16 KB, fetch refuses it before the adapter's own parser is
// ever exercised, which would test Node rather than the package.
//
// Per scenario it records the outcome (a value, or an error with its fancy-git
// code), how long the call took, and nothing it inferred. A value is written
// canonically: JSON, with null and absent members dropped (an optional field
// is the same fact either way), member order irrelevant.
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { performance } from 'node:perf_hooks';

const [, , jobFile] = process.argv;
const job = JSON.parse(readFileSync(jobFile, 'utf8'));
const doc = JSON.parse(readFileSync(job.scenarios, 'utf8'));
const spec = doc.providers[job.provider];
const CODES = new Set(['auth', 'conflict', 'dirty_worktree', 'not_found', 'non_fast_forward', 'rate_limited', 'cancelled', 'unsupported', 'invalid_argument', 'unknown']);
const PACKAGES = {
  github: { name: '@particle-academy/fancy-git-github', export: 'GitHubProvider' },
  gitlab: { name: '@particle-academy/fancy-git-gitlab', export: 'GitLabProvider' },
  bitbucket: { name: '@particle-academy/fancy-git-bitbucket', export: 'BitbucketProvider' },
};
const CORE = '@particle-academy/fancy-git';
const out = { twin: 'js', provider: job.provider, versions: {}, results: {}, errors: [] };

function manifest(name) {
  return JSON.parse(readFileSync(join(job.fixture, 'node_modules', ...name.split('/'), 'package.json'), 'utf8'));
}

/** The package's ESM entry, as `import` resolves it from the fixture. */
async function load(name) {
  const m = manifest(name);
  const entry = m.exports?.['.']?.import?.default ?? m.exports?.['.']?.import ?? m.module ?? m.main;
  return import(pathToFileURL(join(job.fixture, 'node_modules', ...name.split('/'), entry)).href);
}

function canonical(value) {
  if (Array.isArray(value)) return value.map(canonical);
  if (value && typeof value === 'object') {
    const o = {};
    for (const k of Object.keys(value).sort()) {
      if (value[k] !== null && value[k] !== undefined) o[k] = canonical(value[k]);
    }
    return o;
  }
  return value;
}

function text(value, vars) {
  if (Array.isArray(value)) return value.map((part) => text(part, vars)).join('');
  if (value && typeof value === 'object' && typeof value.repeat === 'string') return value.repeat.repeat(value.count);
  return String(value).replaceAll('{origin}', vars.origin).replaceAll('{base}', vars.base).replaceAll('{api}', vars.api);
}

function fill(value, vars) {
  if (Array.isArray(value)) return value.map((v) => fill(v, vars));
  if (value && typeof value === 'object') return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, fill(v, vars)]));
  return typeof value === 'string' ? text(value, vars) : value;
}

function failure(e) {
  const code = typeof e?.code === 'string' && CODES.has(e.code) ? e.code : null;
  const status = Number.isInteger(e?.status) ? e.status : Number.isInteger(e?.exitCode) ? e.exitCode : null;
  return { code, status, class: e?.constructor?.name ?? typeof e, message: String(e?.message ?? e).slice(0, 300) };
}

async function begin(id) {
  const r = await fetch(`http://127.0.0.1:${job.control}/scenario`, { method: 'POST', body: JSON.stringify({ twin: 'js', provider: job.provider, id }) });
  if (!r.ok) throw new Error(`the fake provider does not know ${job.provider} ${id}`);
  return r.json();
}

async function walk(provider, method, ref, limit) {
  const pages = [];
  const items = [];
  let cursor;
  for (let i = 0; i < doc.max_walk_pages; i++) {
    const page = await provider[method](ref, { limit, ...(cursor === undefined ? {} : { cursor }) });
    pages.push({ count: page.items.length, nextCursor: page.nextCursor ?? null });
    items.push(...page.items);
    if (page.nextCursor === undefined || page.nextCursor === null || page.nextCursor === '') break;
    cursor = page.nextCursor;
  }
  return { pages, items };
}

async function run(provider, s, ref) {
  const a = s.args ?? {};
  switch (s.op) {
    case 'identify': return provider.identify(a.remote);
    case 'repository': return provider.repository(ref);
    case 'getReview': return provider.getReview(ref, a.number);
    case 'createReview': return provider.createReview(ref, a.input);
    case 'compare': return provider.compare(ref, a.base, a.head);
    case 'checks': return provider.checks(ref, a.revision);
    case 'getIssue': return provider.getIssue(ref, a.number);
    case 'createIssue': return provider.createIssue(ref, a.input);
    case 'walkReviews': return walk(provider, 'listReviews', ref, a.limit);
    case 'walkIssues': return walk(provider, 'listIssues', ref, a.limit);
    default: throw new Error(`unknown op ${s.op}`);
  }
}

try {
  const pkg = PACKAGES[job.provider];
  const mod = await load(pkg.name);
  out.versions[pkg.name] = manifest(pkg.name).version ?? null;
  try {
    out.versions[CORE] = manifest(CORE).version ?? null;
  } catch {
    out.versions[CORE] = null;
  }
  const Provider = mod[pkg.export];

  for (const s of spec.scenarios) {
    let vars;
    try {
      vars = await begin(s.id);
    } catch (e) {
      out.errors.push(`${s.id}: ${e.message}`);
      continue;
    }
    const baseUrl = s.base === undefined ? vars.base : text(s.base, vars);
    const ref = fill(spec.ref, vars);
    const t0 = performance.now();
    try {
      const provider = new Provider({ token: doc.token, baseUrl });
      const value = await run(provider, s, ref);
      out.results[s.id] = { outcome: 'ok', value: canonical(JSON.parse(JSON.stringify(value ?? null))), ms: Math.round(performance.now() - t0) };
    } catch (e) {
      out.results[s.id] = { outcome: 'error', error: failure(e), ms: Math.round(performance.now() - t0) };
    }
  }
} catch (e) {
  out.errors.push(`the driver failed: ${e?.constructor?.name ?? 'Error'}: ${e?.message ?? ''}`);
}

writeFileSync(job.out, JSON.stringify(out, null, 1));
