import test from 'node:test';
import assert from 'node:assert/strict';
import {inspectTrackedNames} from '../../tools/check-public-source.mjs';
import {mkdtempSync, mkdirSync, copyFileSync, writeFileSync, rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import path from 'node:path';
import {fileURLToPath} from 'node:url';
import {execFileSync, spawnSync} from 'node:child_process';

test('generated learnings and real local settings are refused without printing their names', () => {
  const findings = inspectTrackedNames(['.ai/learnings/private-title-canary.md', 'local/lab.json']);
  assert.equal(findings.length, 2);
  assert.equal(JSON.stringify(findings).includes('private-title-canary'), false);
});

test('the public example and ordinary source remain allowed', () => {
  assert.deepEqual(inspectTrackedNames(['local/lab.example.json', 'docs/local-deployment.md', 'app/Example.php']), []);
});

test('the real CLI rejects a force-tracked operating note without exposing its title', () => {
  const parent = path.resolve(tmpdir());
  const root = mkdtempSync(path.join(parent, 'public-source-policy-'));
  try {
    mkdirSync(path.join(root, 'tools'));
    mkdirSync(path.join(root, '.ai', 'learnings'), {recursive: true});
    copyFileSync(fileURLToPath(new URL('../../tools/check-public-source.mjs', import.meta.url)), path.join(root, 'tools', 'check-public-source.mjs'));
    writeFileSync(path.join(root, '.gitignore'), '/.ai/learnings/\n');
    writeFileSync(path.join(root, '.ai', 'learnings', 'private-title-canary.md'), 'synthetic note');
    execFileSync('git', ['-C', root, 'init', '--quiet']);
    execFileSync('git', ['-C', root, 'add', '--force', '.ai/learnings/private-title-canary.md']);
    const result = spawnSync(process.execPath, [path.join(root, 'tools', 'check-public-source.mjs')],
      {encoding: 'utf8', env: {...process.env, GIT_INDEX_FILE: path.join(root, 'foreign-index')}});
    assert.equal(result.status, 1);
    assert.match(result.stderr, /generated operating note/);
    assert.equal((result.stdout + result.stderr).includes('private-title-canary'), false);
  } finally {
    if (!root.startsWith(parent + path.sep) || !path.basename(root).startsWith('public-source-policy-')) throw new Error('Refused cleanup outside the owned fixture root.');
    rmSync(root, {recursive: true, force: true});
  }
});
