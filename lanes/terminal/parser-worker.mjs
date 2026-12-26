import assert from 'node:assert/strict';
import childProcess from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { syncBuiltinESMExports } from 'node:module';
import { pathToFileURL } from 'node:url';
import { measureParser } from './parser-growth.mjs';

const buffers = [];
for await (const buffer of process.stdin) buffers.push(buffer);
const job = JSON.parse(Buffer.concat(buffers).toString('utf8'));
const hasPermission = process.permission?.has.bind(process.permission);
assert.equal(typeof hasPermission, 'function', 'The parser requires Node permissions.');
assert.equal(hasPermission('child'), false, 'The parser must not have child-process permission.');
assert.equal(fs.existsSync(job.helper), false, 'The parser override must be a nonexistent private helper.');
const cpu = process.cpuUsage.bind(process);
let canary;
let unexpected;
try { unexpected = childProcess.spawn(process.execPath, ['--version']); }
catch (error) { canary = error; }
if (unexpected) unexpected.kill('SIGKILL');
assert.equal(canary?.code, 'ERR_ACCESS_DENIED', 'The real Node spawn canary must be denied before a process starts.');
assert.equal(canary?.permission, 'ChildProcess', 'The canary must exercise the child-process restriction.');
let attempts = 0;
for (const name of ['spawn', 'spawnSync', 'exec', 'execSync', 'execFile', 'execFileSync', 'fork']) {
    const original = childProcess[name];
    childProcess[name] = (...args) => { attempts++; return original(...args); };
}
syncBuiltinESMExports();
const imported = await import(pathToFileURL(path.resolve(job.entry)).href);
const api = imported.default ?? imported;
const result = measureParser(api.open, job.helper, job.limits, cpu);
assert.equal(fs.existsSync(job.helper), false);
result.no_spawn = { permission_enabled: true, child_allowed: hasPermission('child'),
    canary_denied: true, canary_code: canary.code, canary_permission: canary.permission, attempts };
process.stdout.write(JSON.stringify(result));
