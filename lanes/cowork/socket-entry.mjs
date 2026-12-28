// Request-window instrumentation. It is not an OS sandbox for hostile code.
import {Session} from 'node:inspector/promises';
import {createInterface} from 'node:readline';
import {existsSync, renameSync, writeFileSync} from 'node:fs';
import {pathToFileURL} from 'node:url';
import {compactFlowCoverage} from '../node/flow-coverage.mjs';

const [base, entry, output, marker, ...args] = process.argv.slice(2);
if (!base || !entry || !output || !marker || existsSync(output) || existsSync(marker)) throw new Error('Fresh socket evidence paths are required');
delete process.env.NODE_V8_COVERAGE;
const session = new Session();
session.connect();
await session.post('Profiler.enable');
await session.post('Profiler.startPreciseCoverage', {callCount: true, detailed: true});
let began = false;
let finished = false;
let commands = Promise.resolve();
const save = (file, value) => {
  if (existsSync(file)) throw new Error('Existing socket evidence is preserved');
  writeFileSync(file + '.tmp', JSON.stringify(value));
  renameSync(file + '.tmp', file);
};
createInterface({input: process.stdin}).on('line', line => {
  commands = commands.then(async () => {
    if (line === 'begin' && !began && !finished) {
      // Discard import/startup counts before the consumer sends requests.
      await session.post('Profiler.takePreciseCoverage');
      began = true;
      save(marker, {phase: 'requests', ready: true});
    } else if (line === 'finish' && began && !finished) {
      finished = true;
      const profile = await session.post('Profiler.takePreciseCoverage');
      save(output, {...compactFlowCoverage(profile, base), phase: 'sockets'});
      await session.post('Profiler.stopPreciseCoverage');
      session.disconnect();
    } else {
      throw new Error('Invalid socket measurement phase');
    }
  }).catch(error => {
    if (!existsSync(output)) save(output, {error: String(error?.message ?? error)});
    process.stderr.write('Socket execution measurement failed\n');
  });
});
process.argv = [process.execPath, entry, ...args];
await import(pathToFileURL(entry).href);
