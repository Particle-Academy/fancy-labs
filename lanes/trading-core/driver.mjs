import {createHash} from 'node:crypto';
import {readFileSync, writeFileSync, realpathSync, existsSync} from 'node:fs';
import {dirname, join} from 'node:path';
import {fileURLToPath, pathToFileURL} from 'node:url';
import {blockNetwork} from './no-network.mjs';
import {exercise} from './scenarios.mjs';
import {measureFlowExecution} from '../node/flow-coverage.mjs';

const [jobFile, resultFile] = process.argv.slice(2);
if (!jobFile || !resultFile || existsSync(resultFile)) throw new Error('Fresh trading job and result paths required');
const bytes = readFileSync(jobFile);
const job = JSON.parse(bytes);
const networkLog = join(dirname(resultFile), 'trading-core-network.log');
const result = {schema: 'flabs.trading-core.v1', complete: false, errors: [], network_attempts: [],
  job_sha256: createHash('sha256').update(bytes).digest('hex')};
try {
  blockNetwork(networkLog);
  const api = await import(pathToFileURL(join(job.fixture.dir, 'consumer.mjs')).href);
  result.loaded_path = realpathSync(fileURLToPath(api.loadedModule));
  result.loaded_sha256 = createHash('sha256').update(readFileSync(result.loaded_path)).digest('hex');
  const measured = await measureFlowExecution(() => exercise(api), job.fixture.dir);
  Object.assign(result, measured.value);
  if (measured.measurement_error) throw new Error(measured.measurement_error);
  result.measurement = {...measured.measurement, phase: 'trading-core'};
  result.complete = true;
} catch (error) {
  result.errors.push(String(error?.message ?? error).slice(0, job.bounds.max_error_chars));
  process.exitCode = 1;
} finally {
  result.network_attempts = existsSync(networkLog) ? readFileSync(networkLog, 'utf8').split('\n').filter(Boolean) : ['network guard did not start'];
  const serialized = JSON.stringify(result);
  if (Buffer.byteLength(serialized) > job.bounds.max_result_bytes) throw new Error('Trading result exceeds its configured bound');
  writeFileSync(resultFile, serialized+'\n', {flag: 'wx'});
}
