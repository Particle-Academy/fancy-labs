import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';
import { pathToFileURL } from 'node:url';

const target = new URL('../../lanes/terminal/provenance.mjs', import.meta.url);
const hash = bytes => crypto.createHash('sha256').update(bytes).digest('hex');

function fixture() {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-identity-'));
    const name = '@particle-academy/fancy-pty';
    const dir = path.join(root, 'node_modules', name);
    fs.mkdirSync(dir, { recursive: true });
    const source = 'exports.open = function open() { return "executed"; };\n';
    const manifest = JSON.stringify({ name, version: '0.5.1', main: 'index.cjs' });
    fs.writeFileSync(path.join(dir, 'package.json'), manifest);
    fs.writeFileSync(path.join(dir, 'index.cjs'), source);
    fs.writeFileSync(path.join(root, 'package.json'), JSON.stringify({ private: true }));
    const integrity = 'sha512-' + Buffer.alloc(64, 3).toString('base64');
    const lock = { packages: { ['node_modules/' + name]: { version: '0.5.1', integrity } } };
    for (const file of ['package-lock.json', 'node_modules/.package-lock.json']) {
        fs.writeFileSync(path.join(root, file), JSON.stringify(lock));
    }
    const selected = { pty: { name, commit: 'b'.repeat(40), integrity,
        files: { 'package.json': hash(manifest), 'index.cjs': hash(source) } } };
    const coverage = { result: [{ url: pathToFileURL(path.join(dir, 'index.cjs')).href,
        functions: [{ functionName: '', ranges: [{ startOffset: 0, endOffset: source.length, count: 1 }] },
            { functionName: 'open', ranges: [{ startOffset: 15, endOffset: source.length - 2, count: 1 }] }] }] };
    return { root, dir, selected, coverage };
}

function remove(root) {
    assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
    fs.rmSync(root, { recursive: true, force: true });
}

test('the installed selected root matches both locks, all packed bytes and the resolved public entry', async () => {
    const { verifyInstalled } = await import(target);
    const f = fixture();
    try {
        const proof = verifyInstalled(f.root, f.selected);
        assert.equal(proof.pty.commit, f.selected.pty.commit);
        assert.equal(proof.pty.name, f.selected.pty.name);
        assert.equal(proof.pty.entry, path.join(f.dir, 'index.cjs'));
        assert.deepEqual(proof.pty.files, f.selected.pty.files);
    } finally { remove(f.root); }
});

test('changed bytes, unexpected code, missing files or a different installed integrity refuse', async () => {
    const { verifyInstalled } = await import(target);
    for (const mutate of [
        f => fs.appendFileSync(path.join(f.dir, 'index.cjs'), '// changed'),
        f => fs.writeFileSync(path.join(f.dir, 'extra.cjs'), 'not in packed artifact'),
        f => fs.unlinkSync(path.join(f.dir, 'index.cjs')),
        f => fs.writeFileSync(path.join(f.root, 'node_modules/.package-lock.json'), JSON.stringify({ packages: {} })),
        f => { f.selected.pty.commit = 'not-a-commit'; },
        f => { f.selected.pty.files['../outside.cjs'] = 'a'.repeat(64); },
        f => { f.selected.pty.name = '@particle-academy/another-package'; },
    ]) {
        const f = fixture();
        try { mutate(f); assert.throws(() => verifyInstalled(f.root, f.selected)); }
        finally { remove(f.root); }
    }
});

test('execution evidence credits only own named functions in the verified selected artifact', async () => {
    const { verifyInstalled, ownExecution } = await import(target);
    const f = fixture();
    try {
        const proof = verifyInstalled(f.root, f.selected);
        assert.deepEqual(ownExecution([f.coverage], proof), { pty: [{ name: 'open', file: 'index.cjs',
            sha256: f.selected.pty.files['index.cjs'], count: 1, start: 15,
            end: fs.readFileSync(path.join(f.dir, 'index.cjs'), 'utf8').length - 2 }] });
        const loaded = structuredClone(f.coverage);
        loaded.result[0].functions[1].ranges[0].count = 0;
        assert.deepEqual(ownExecution([loaded], proof), { pty: [] });
        const foreign = structuredClone(f.coverage);
        foreign.result[0].url = pathToFileURL(path.join(f.root, 'node_modules/sibling/index.cjs')).href;
        assert.deepEqual(ownExecution([foreign], proof), { pty: [] });
        const probe = structuredClone(f.coverage);
        probe.result[0].functions[1].functionName = 'version';
        assert.deepEqual(ownExecution([probe], proof), { pty: [] });
        fs.appendFileSync(path.join(f.dir, 'index.cjs'), '// changed after import');
        assert.throws(() => ownExecution([f.coverage], proof));
    } finally { remove(f.root); }
});

test('malformed or oversized coverage cannot become a successful execution proof', async () => {
    const { verifyInstalled, ownExecution } = await import(target);
    const f = fixture();
    try {
        const proof = verifyInstalled(f.root, f.selected);
        assert.throws(() => ownExecution([{}], proof));
        assert.throws(() => ownExecution([f.coverage], proof, { maxFunctions: 1 }));
        const invalid = structuredClone(f.coverage);
        invalid.result[0].functions[1].ranges[0].count = -1;
        assert.throws(() => ownExecution([invalid], proof));
        const outside = structuredClone(f.coverage);
        outside.result[0].functions[1].ranges[0].endOffset = 999999;
        assert.throws(() => ownExecution([outside], proof));
        const moduleOnly = structuredClone(f.coverage);
        moduleOnly.result[0].functions = [{ functionName: 'open', ranges: [{ startOffset: 0,
            endOffset: fs.readFileSync(path.join(f.dir, 'index.cjs'), 'utf8').length, count: 1 }] }];
        assert.deepEqual(ownExecution([moduleOnly], proof), { pty: [] });
    } finally { remove(f.root); }
});

test('a selected CommonJS public entry is loaded through its real export object', async () => {
    const { verifyInstalled, loadSelected } = await import(target);
    const f = fixture();
    try {
        const proof = verifyInstalled(f.root, f.selected);
        const api = await loadSelected(proof.pty);
        assert.equal(api.open(), 'executed');
        fs.appendFileSync(path.join(f.dir, 'index.cjs'), '// changed after verification');
        await assert.rejects(loadSelected(proof.pty));
    } finally { remove(f.root); }
});

test('host execution names shell and private-dir source through the selected packed source map', async () => {
    const { verifyInstalled, ownExecution } = await import(target);
    const f = fixture();
    try {
        const name = '@particle-academy/fancy-term-host';
        const dir = path.join(f.root, 'node_modules', name);
        fs.mkdirSync(dir, { recursive: true });
        const lines = ['exports.cwdHookSpawn = function cwdHookSpawn() { return 1; };',
            'exports.privateTempDir = function privateTempDir() { return 2; };',
            'exports.writeShim = function writeShim() { return 3; };'];
        const source = lines.join('\n');
        const values = { 'index.cjs': source, 'package.json': JSON.stringify({ name, version: '0.13.1', main: 'index.cjs' }),
            'index.cjs.map': JSON.stringify({ version: 3, file: 'index.cjs',
                sources: ['../src/shells.ts', '../src/private-dir.ts'], names: [], mappings: 'AAAA;ACAA;ADAA' }) };
        for (const [file, value] of Object.entries(values)) fs.writeFileSync(path.join(dir, file), value);
        const host = { name, commit: 'a'.repeat(40), integrity: f.selected.pty.integrity,
            files: Object.fromEntries(Object.entries(values).map(([file, value]) => [file, hash(value)])) };
        const lock = { packages: { ['node_modules/' + name]: { version: '0.13.1', integrity: host.integrity } } };
        for (const file of ['package-lock.json', 'node_modules/.package-lock.json']) fs.writeFileSync(path.join(f.root, file), JSON.stringify(lock));
        const proof = verifyInstalled(f.root, { host });
        let offset = 0;
        const functions = lines.map((line, i) => {
            const value = { functionName: ['cwdHookSpawn', 'privateTempDir', 'writeShim'][i],
                ranges: [{ startOffset: offset + line.indexOf('function'), endOffset: offset + line.length - 1, count: 1 }] };
            offset += line.length + 1;
            return value;
        });
        const measured = ownExecution([{ result: [{ url: pathToFileURL(path.join(dir, 'index.cjs')).href, functions }] }], proof);
        assert.equal(measured.host.length, 3);
        assert.equal(measured.host.find(row => row.name === 'cwdHookSpawn').source, '../src/shells.ts');
        assert.equal(measured.host.find(row => row.name === 'privateTempDir').source, '../src/private-dir.ts');
        assert.equal(measured.host.find(row => row.name === 'writeShim').source, '../src/shells.ts');
    } finally { remove(f.root); }
});
