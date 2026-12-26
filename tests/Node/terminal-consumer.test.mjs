import { parserLimits, parserReceipt } from './terminal-parser-fixture.mjs';
import assert from 'node:assert/strict';
import test from 'node:test';
import path from 'node:path';

const modulePath = new URL('../../lanes/terminal/consumer-contract.mjs', import.meta.url);

test('a private host is verified before any connection is attempted', async () => {
    const { assertPrivateHost } = await import(modulePath);
    const context = { pid: 1234, tag: 'private-tag-383', expectedSocket: 'private-pipe', defaultSocket: 'real-host-pipe', platform: 'win32', protocol: 4 };
    const pidfile = { pid: 1234, socketPath: 'private-pipe', protocolVersion: 4 };
    const probe = { pid: 1234, tag: 'private-tag-383' };
    assert.doesNotThrow(() => assertPrivateHost(pidfile, probe, context));
    for (const [row, checkedProbe] of [
        [{ ...pidfile, pid: 9999 }, probe],
        [{ ...pidfile, socketPath: 'real-host-pipe' }, probe],
        [{ ...pidfile, socketPath: 'another-private-pipe' }, probe],
        [pidfile, { ...probe, tag: 'someone-else' }],
        [{ ...pidfile, protocolVersion: 99 }, probe],
    ]) {
        let connects = 0;
        assert.throws(() => { assertPrivateHost(row, checkedProbe, context); connects++; });
        assert.equal(connects, 0);
    }
});

test('host environment carries only the owned runtime and ordinary OS paths', async () => {
    const { hostEnvironment } = await import(modulePath);
    const source = { PATH: '/toolchain', SystemRoot: 'C:/fixture/Windows', NODE_OPTIONS: '--require=/foreign.js',
        ANTHROPIC_API_KEY: 'not-a-real-key', DB_PASSWORD: 'not-a-real-password', GENIE_USERDATA: '/foreign-profile' };
    const actual = hostEnvironment(source, { userData: '/owned', tag: 'private-tag-383', coverage: '/owned/coverage' });
    assert.equal(actual.GENIE_USERDATA, path.resolve('/owned'));
    assert.equal(actual.FLABS_TERMINAL_TAG, 'private-tag-383');
    assert.equal(actual.NODE_V8_COVERAGE, path.resolve('/owned/coverage'));
    assert.equal(actual.PATH, '/toolchain');
    for (const key of ['NODE_OPTIONS', 'ANTHROPIC_API_KEY', 'DB_PASSWORD']) assert.equal(key in actual, false);
});

function good() {
    const selected = { host: { name: '@particle-academy/fancy-term-host', commit: 'a'.repeat(40), integrity: 'host-pack' },
        pty: { name: '@particle-academy/fancy-pty', commit: 'b'.repeat(40), integrity: 'pty-pack' } };
    const receipt = { schema: 'terminal-consumer-v1', focus: 'both', external_model_calls: 0,
        packages: structuredClone(selected), executed: { host: 4, pty: 3 },
        inprocess: { tty: true, output: '7006652', initial: { cols: 90, rows: 30 }, resized: { cols: 110, rows: 40 }, exit: 7 },
        reattach: { existing: true, beforePid: 321, afterPid: 321, differentClient: true, scrollback: '7006652', exit: 7 },
        parser: parserReceipt(),
        batch: { refused: true, ordinaryOutput: 'ordinary:plain', ordinaryExit: 0 },
        shell: { status: 'passed', shell: 'powershell', command_pid: 12345, initial_cwd: path.resolve('/owned'),
            changed_cwd: path.resolve('/owned/changed'), expected_cwd: path.resolve('/owned/changed'),
            temp_root: path.resolve("/owned/owner's temp"),
            startup_files: [path.resolve("/owned/owner's temp/generated/osc7-profile.ps1")], exit: 0 },
        functions: { host: [
            { name: 'cwdHookSpawn', source: '../src/shells.ts', count: 1 },
            { name: 'writeShim', source: '../src/shells.ts', count: 1 },
            { name: 'privateTempDir', source: '../src/private-dir.ts', count: 1 },
        ] },
        cleanup: { started: [1234, 321], remainingOwned: [], pipeClosed: true } };
    return { receipt, selected };
}

test('quadratic parser growth and a spawned process refuse despite a claimed pass', async () => {
    const { evaluate } = await import(modulePath);
    for (const kind of ['quadratic', 'spawn', 'no-canary', 'changed-limit']) {
        const { receipt, selected } = good();
        receipt.parser.claimed_pass = true;
        if (kind === 'quadratic') {
            receipt.parser.series.forEach((row, index) => row.samples.forEach(sample => { sample.user_us = [40000, 160000, 640000][index]; }));
        } else if (kind === 'spawn') receipt.parser.no_spawn.attempts = 1;
        else if (kind === 'no-canary') receipt.parser.no_spawn.canary_denied = false;
        else receipt.parser.limits.growth_max = 1000;
        const check = kind === 'quadratic' ? 'parser-growth' : kind === 'changed-limit' ? 'parser-measured' : 'parser-no-spawn';
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(row => row.check === check), kind);
    }
});

test('a complete real-operation receipt has no findings', async () => {
    const { evaluate } = await import(modulePath);
    const { receipt, selected } = good();
    assert.deepEqual(evaluate(receipt, selected, 'both', parserLimits()), []);
});

test('different bytes or loaded-only packages cannot earn credit', async () => {
    const { evaluate } = await import(modulePath);
    for (const mutate of [
        r => { r.packages.host.commit = 'c'.repeat(40); },
        r => { r.packages.pty.integrity = 'different-pack'; },
        r => { r.executed.pty = 0; },
        r => { delete r.packages.host; },
    ]) {
        const { receipt, selected } = good(); mutate(receipt);
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(f => f.check === 'identity'));
    }
});

test('missing output, ignored resize or a lost exit each fail', async () => {
    const { evaluate } = await import(modulePath);
    for (const mutate of [
        r => { r.inprocess.output = '1234*5678'; },
        r => { r.inprocess.resized = { cols: 90, rows: 30 }; },
        r => { delete r.inprocess.exit; },
        r => { r.inprocess.tty = false; },
    ]) {
        const { receipt, selected } = good(); mutate(receipt);
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(f => f.check === 'lifecycle'));
    }
});

test('reattach must replay the same live terminal through a different client', async () => {
    const { evaluate } = await import(modulePath);
    for (const mutate of [
        r => { r.reattach.afterPid = 999; },
        r => { r.reattach.scrollback = ''; },
        r => { r.reattach.existing = false; },
        r => { r.reattach.differentClient = false; },
    ]) {
        const { receipt, selected } = good(); mutate(receipt);
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(f => f.check === 'reattach'));
    }
});

test('a refusal-only implementation and a leaked owned child both fail', async () => {
    const { evaluate } = await import(modulePath);
    for (const [check, mutate] of [
        ['batch', r => { r.batch.ordinaryOutput = ''; }],
        ['batch', r => { r.batch.refused = false; }],
        ['cleanup', r => { r.cleanup.remainingOwned = [321]; }],
        ['cleanup', r => { r.cleanup.pipeClosed = false; }],
    ]) {
        const { receipt, selected } = good(); mutate(receipt);
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(f => f.check === check));
    }
});

test('the PTY-only test does not require or credit a terminal host it never loads', async () => {
    const { evaluate } = await import(modulePath);
    const { receipt, selected } = good();
    receipt.focus = 'pty';
    delete receipt.packages.host;
    delete receipt.executed.host;
    delete receipt.reattach;
    receipt.cleanup.pipeClosed = null;
    assert.deepEqual(evaluate(receipt, { pty: selected.pty }, 'pty', parserLimits()), []);
});

test('the host test keeps unrelated PTY argument checks out of its own requirement', async () => {
    const { evaluate } = await import(modulePath);
    const { receipt, selected } = good();
    receipt.focus = 'host';
    delete receipt.batch;
    assert.deepEqual(evaluate(receipt, { host: selected.host }, 'host', parserLimits()), []);
    assert.ok(evaluate(receipt, { host: selected.host }, 'unknown', parserLimits()).length > 0);
    assert.ok(evaluate(receipt, {}, 'host', parserLimits()).length > 0);
});

test('the host requires shell startup, real directory tracking and measured shell/private-dir functions', async () => {
    const { evaluate } = await import(modulePath);
    for (const mutate of [
        r => { r.shell = { status: 'not_run', reason: 'No zsh or fish' }; },
        r => { r.shell.changed_cwd = r.shell.initial_cwd; },
        r => { r.shell.startup_files = [path.resolve('/foreign/osc7-profile.ps1')]; },
        r => { r.functions.host = r.functions.host.filter(row => row.name !== 'privateTempDir'); },
        r => { r.functions.host.find(row => row.name === 'writeShim').source = '../src/unrelated.ts'; },
    ]) {
        const { receipt, selected } = good(); mutate(receipt);
        assert.ok(evaluate(receipt, selected, 'both', parserLimits()).some(row => row.check.startsWith('shell-')));
    }
});
