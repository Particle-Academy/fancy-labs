import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const target = new URL('../../lanes/terminal/provenance.mjs', import.meta.url);

function remove(root) {
    assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
    fs.rmSync(root, { recursive: true, force: true });
}

test('coverage over its byte limit refuses before malformed JSON is decoded', async () => {
    const { readCoverage } = await import(target);
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-coverage-'));
    try {
        fs.writeFileSync(path.join(root, 'large.json'), 'x'.repeat(129));
        assert.throws(() => readCoverage(root, { maxFiles: 4, maxBytes: 128 }), /byte limit/);
    } finally { remove(root); }
});

test('the byte cap counts every file and accepts the exact boundary', async () => {
    const { readCoverage } = await import(target);
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-coverage-'));
    try {
        const value = JSON.stringify({ result: [] });
        fs.writeFileSync(path.join(root, 'one.json'), value);
        fs.writeFileSync(path.join(root, 'two.json'), value);
        const size = Buffer.byteLength(value) * 2;
        assert.throws(() => readCoverage(root, { maxFiles: 4, maxBytes: size - 1 }), /byte limit/);
        assert.deepEqual(readCoverage(root, { maxFiles: 4, maxBytes: size }), [{ result: [] }, { result: [] }]);
        assert.throws(() => readCoverage(root, { maxFiles: 1, maxBytes: size }), /file limit/);
        assert.throws(() => readCoverage(root, { maxFiles: 4, maxBytes: NaN }), /limits/);
    } finally { remove(root); }
});
