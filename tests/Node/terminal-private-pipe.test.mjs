import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const preload = fileURLToPath(new URL('../../lanes/terminal/private-pipe.cjs', import.meta.url));
const timeout = Number(process.env.FLABS_TERMINAL_UNIT_TIMEOUT_MS ?? 5000);

function profile() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-'));
    assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
    return root;
}

function remove(root) {
    assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
    fs.rmSync(root, { recursive: true, force: true });
}

function probe(root, tag) {
    const env = { PATH: process.env.PATH, SystemRoot: process.env.SystemRoot, GENIE_USERDATA: root };
    if (tag !== null) env.FLABS_TERMINAL_TAG = tag;
    return JSON.parse(execFileSync(process.execPath, ['--require', preload, '--eval',
        'process.stdout.write(JSON.stringify({pid:process.pid,hostname:require("node:os").hostname()}))'],
    { env, windowsHide: true, timeout, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }));
}

test('the host preload changes only its own hostname and proves the owned pid and tag', () => {
    const root = profile();
    const original = os.hostname();
    try {
        const result = probe(root, 'private-tag-383');
        assert.equal(result.hostname, 'flabs-terminal-private-tag-383');
        assert.notEqual(result.pid, process.pid);
        const saved = JSON.parse(fs.readFileSync(path.join(root, '.flabs-terminal-probe.json'), 'utf8'));
        assert.deepEqual(saved, { pid: result.pid, tag: 'private-tag-383' });
        assert.equal(os.hostname(), original);
    } finally { remove(root); }
});

test('missing or invalid private tags refuse before a host can start', () => {
    for (const tag of [null, '', '../default-host']) {
        const root = profile();
        try {
            assert.throws(() => probe(root, tag));
            assert.equal(fs.existsSync(path.join(root, '.flabs-terminal-probe.json')), false);
        } finally { remove(root); }
    }
});

test('a stale profile refuses instead of overwriting another host proof', () => {
    const root = profile();
    try {
        fs.writeFileSync(path.join(root, '.flabs-terminal-probe.json'), 'kept', { flag: 'wx' });
        assert.throws(() => probe(root, 'private-tag-383'));
        assert.equal(fs.readFileSync(path.join(root, '.flabs-terminal-probe.json'), 'utf8'), 'kept');
    } finally { remove(root); }
});
