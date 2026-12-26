// Runs one family's job through its npm package, as a consumer would:
//
//   node harness.mjs <job.json>
//
// The family's drive.mjs default-exports (load, job) => ({ ops, error }), the
// same contract as harness.php. `load(specifier)` imports from the consumer
// project, through the package's own export map.
import { readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

const job = JSON.parse(readFileSync(process.argv[2], 'utf8'));
const { load } = await import(pathToFileURL(join(job.project, 'consumer.mjs')).href);
const { default: driver } = await import(pathToFileURL(job.driver).href);
const { ops, error } = await driver(load, job);

const answers = [];
for (const { id, op, args } of JSON.parse(readFileSync(job.input, 'utf8')).cases) {
  try {
    if (!ops[op]) throw new Error(`no op ${op}`);
    const ok = await ops[op](args);
    if (ok === undefined) throw new Error('the op answered undefined');
    answers.push({ id, ok });
  } catch (e) {
    answers.push({ id, error: error(e) ?? `unexpected: ${e?.name}: ${e?.message}` });
  }
}
// JSON has no NaN or Infinity: say so instead of letting them become null.
const finite = (_, value) => (typeof value === 'number' && !Number.isFinite(value) ? `not finite: ${value}` : value);
writeFileSync(job.out, JSON.stringify({ runtime: `node ${process.version}`, answers }, finite, 1));
