// The `connector-forward` benchmark's TypeScript twin driver: the Node Inbox
// host (the fixture's inbox.mjs, which imports
// @particle-academy/fancy-connector-core by its bare name, as a consumer's
// code does) driven through every scenario. The PHP twin (drive.php) runs the
// same scenarios through the PHP Inbox host.
//
//   node lanes/connector-forward/drive.mjs <job.json>
//
// job: {"scenarios", "corpus", "fixture", "database", "out"}
//
// Per scenario it records what the host STORED (read back from its SQLite
// file), the parse the host acted on, and how long receive() took. A value
// larger than 4 KB (the hostile inputs) is recorded by its canonical JSON's
// sha256 and length only, so captures stay small; every value is also
// digested, which is what cross-twin parity compares.
import { createHash } from 'node:crypto';
import { readFileSync, writeFileSync, rmSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
import { performance } from 'node:perf_hooks';

const [, , jobFile] = process.argv;
const job = JSON.parse(readFileSync(jobFile, 'utf8'));
const doc = JSON.parse(readFileSync(job.scenarios, 'utf8'));
const NAME = '@particle-academy/fancy-connector-core';
const LIMIT = 4096;
const out = { twin: 'js', versions: {}, results: {}, errors: [] };

/** Keys sorted at every level; strings as JSON.stringify writes them. */
function canonical(value) {
  if (Array.isArray(value)) return `[${value.map(canonical).join(',')}]`;
  if (value && typeof value === 'object') {
    return `{${Object.keys(value).sort().map((k) => `${JSON.stringify(k)}:${canonical(value[k])}`).join(',')}}`;
  }
  return JSON.stringify(value ?? null);
}

function digest(value) {
  const json = canonical(value);
  const bytes = Buffer.byteLength(json, 'utf8');
  return { sha256: createHash('sha256').update(json, 'utf8').digest('hex'), bytes, value: bytes > LIMIT ? undefined : JSON.parse(json) };
}

/** null | string | [part...] (one line) | {lines, eol, times}; a part is a string or {repeat, count}. */
function text(spec) {
  if (spec === null || spec === undefined) return spec ?? null;
  if (typeof spec === 'string') return spec;
  if (Array.isArray(spec)) return spec.map((p) => (typeof p === 'string' ? p : p.repeat.repeat(p.count))).join('');
  const eol = spec.eol === 'crlf' ? '\r\n' : '\n';
  const block = spec.lines.map((line) => text(line)).join(eol);
  return spec.times ? (block + eol).repeat(spec.times) : block;
}

function inbound(s) {
  const i = s.inbound;
  const base = { key: s.id, from: i.from, subject: i.subject ?? null, date: i.date ?? null };
  if (i.eml !== undefined) return { ...base, raw: readFileSync(join(job.corpus, i.eml, 'message.eml')) };
  return { ...base, text: text(i.text), html: text(i.html) };
}

try {
  const manifest = JSON.parse(readFileSync(join(job.fixture, 'node_modules', ...NAME.split('/'), 'package.json'), 'utf8'));
  out.versions[NAME] = manifest.version ?? null;
  const { Inbox } = await import(pathToFileURL(join(job.fixture, 'inbox.mjs')).href);
  rmSync(job.database, { force: true });
  const inbox = new Inbox(job.database, doc.known_users);

  for (const s of doc.scenarios) {
    let message;
    try {
      message = inbound(s);
    } catch (e) {
      out.errors.push(`${s.id}: the inbound message could not be built: ${e?.message ?? e}`);
      continue;
    }
    const t0 = performance.now();
    try {
      const { record, forward } = inbox.receive(message);
      const ms = Math.round(performance.now() - t0);
      const r = digest(record);
      const f = digest(forward);
      out.results[s.id] = { outcome: 'ok', ms, record: r.value, record_sha256: r.sha256, record_bytes: r.bytes, forward: f.value, forward_sha256: f.sha256, forward_bytes: f.bytes };
    } catch (e) {
      out.results[s.id] = { outcome: 'error', ms: Math.round(performance.now() - t0), error: { class: e?.constructor?.name ?? typeof e, message: String(e?.message ?? e).slice(0, 300) } };
    }
  }
  inbox.close();
} catch (e) {
  out.errors.push(`the driver failed: ${e?.constructor?.name ?? 'Error'}: ${e?.message ?? ''}`);
}

writeFileSync(job.out, JSON.stringify(out, null, 1));
process.exitCode = out.errors.length === 0 ? 0 : 1;
