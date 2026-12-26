import { parserLimits } from './terminal-parser-fixture.mjs';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { capture } from '../../lanes/terminal/capture.mjs';

function job(root) {
    return { schema: 'terminal-job-v1', focus: 'pty', tag: 'private-unit383',
        run_dir: path.join(root, 'run'), project_dir: path.join(root, 'project'),
        selected: { pty: { name: '@particle-academy/fancy-pty', commit: 'a'.repeat(40) } },
        limits: { timeout_ms: 20000, poll_ms: 10, max_bytes: 65536, max_resize_probes: 10,
            max_command_bytes: 128, max_requests: 20, max_coverage_files: 64,
            max_coverage_bytes: 16777216, max_functions: 200000, max_startup_files: 64, parser: parserLimits() } };
}

test('a mismatched owned marker refuses before preparing a host or loading a package', async () => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-preflight-'));
    const input = job(root);
    try {
        fs.mkdirSync(input.run_dir); fs.mkdirSync(input.project_dir);
        fs.writeFileSync(path.join(input.run_dir, '.terminal-run.json'), JSON.stringify({ tag: 'foreign', project_dir: input.project_dir }));
        await assert.rejects(capture(input), /owned run marker/);
        assert.deepEqual(fs.readdirSync(input.project_dir), []);
        assert.deepEqual(fs.readdirSync(input.run_dir), ['.terminal-run.json']);
    } finally {
        assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
        fs.rmSync(root, { recursive: true, force: true });
    }
});

test('an incomplete job refuses before looking at any filesystem path', async () => {
    await assert.rejects(capture({ schema: 'terminal-job-v1' }), /explicit package selection/);
    await assert.rejects(capture({ ...job('never-created'), focus: 'unknown' }), /explicit package selection/);
});
