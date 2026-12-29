import assert from 'node:assert/strict';
import { EventEmitter } from 'node:events';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import test from 'node:test';

const modulePath = new URL('../../lanes/terminal/shell-session.mjs', import.meta.url);

function fixture() {
    const run = fs.mkdtempSync(path.join(os.tmpdir(), 'flabs-terminal383-shell-'));
    const temp = path.join(run, "owner's temp");
    const destination = path.join(run, "changed directory's name");
    fs.mkdirSync(temp); fs.mkdirSync(destination);
    return { run, temp, destination };
}
function remove(root) {
    assert.ok(fs.realpathSync(root).startsWith(fs.realpathSync(os.tmpdir()) + path.sep));
    fs.rmSync(root, { recursive: true, force: true });
}
function backend(f, { ignoreCwd = false, startupDelayMs = 0 } = {}) {
    const engine = new EventEmitter();
    engine.writes = [];
    engine.creates = 0;
    engine.create = options => {
        engine.creates++;
        engine.options = options;
        fs.mkdirSync(path.join(f.temp, 'generated'));
        fs.writeFileSync(path.join(f.temp, 'generated/osc7-profile.ps1'), 'unit fixture only');
        const ready = () => engine.emit('cwd', options.id, f.run);
        if (startupDelayMs) setTimeout(ready, startupDelayMs); else queueMicrotask(ready);
        return { pid: 4567 };
    };
    engine.write = (id, text) => {
        engine.writes.push(text);
        if (text.includes('FLABS-SHELL-')) queueMicrotask(() => engine.emit('data', id, 'FLABS-SHELL-' + id + ':9876\r\n'));
        if (text.startsWith('Set-Location') && !ignoreCwd) queueMicrotask(() => engine.emit('cwd', id, f.destination));
        if (text.startsWith('exit')) queueMicrotask(() => engine.emit('exit', id, { exitCode: 0 }));
        return true;
    };
    return engine;
}

test('shell detection uses PowerShell on Windows and records a missing POSIX shell without spawning', async () => {
    const { chooseShell } = await import(modulePath);
    const shell = chooseShell('win32', { SystemRoot: 'C:/fixture/Windows' }, () => true);
    assert.equal(shell.kind, 'powershell');
    assert.ok(shell.args.includes('-NoProfile'));
    assert.equal(chooseShell('linux', {}, () => false), null);
    assert.equal(chooseShell('darwin', {}, file => file.endsWith('/fish')).kind, 'fish');
});

test('the shell check requires generated startup files and an actual reported directory change', async () => {
    const { driveShell } = await import(modulePath);
    const f = fixture();
    try {
        const api = backend(f);
        const report = await driveShell(api, { ...f, id: 'owned-shell383', env: {},
            shell: { kind: 'powershell', command: 'powershell.exe', args: ['-NoProfile'] },
            timeoutMs: 100, pollMs: 1, maxBytes: 4096, maxStartupFiles: 8 });
        assert.equal(report.status, 'passed');
        assert.equal(report.changed_cwd, f.destination);
        assert.equal(report.initial_cwd, f.run);
        assert.equal(report.startup_files.length, 1);
        assert.ok(report.startup_files[0].startsWith(f.temp + path.sep));
        assert.ok(api.writes[1].includes("directory''s name"));
        assert.equal(report.command_pid, 9876);
        assert.equal(report.exit, 0);
    } finally { remove(f.run); }
});

test('lost directory reports fail while an unavailable shell remains explicitly not run', async t => {
    t.mock.timers.enable({ apis: ['Date'] });
    const readClock = Date.now.bind(Date);
    const clock = t.mock.method(Date, 'now', readClock);
    const waitFor = async condition => {
        const deadline = performance.now() + 10_000;
        while (!condition() && performance.now() < deadline) await new Promise(resolve => setTimeout(resolve, 2));
        return condition();
    };
    const { driveShell } = await import(modulePath);
    const f = fixture();
    try {
        const args = { ...f, id: 'owned-shell383', env: {},
            shell: { kind: 'powershell', command: 'powershell.exe', args: [] },
            timeoutMs: 20, pollMs: 1, maxBytes: 4096, maxStartupFiles: 8 };
        const api = backend(f, { ignoreCwd: true, startupDelayMs: 300 });
        let settled = false;
        const checked = assert.rejects(driveShell(api, args), /deadline exceeded waiting for the new reported directory/)
            .finally(() => { settled = true; });
        checked.catch(() => {}); // The assertion is awaited below, after controlled clock advancement.
        // Startup uses fake time: CPU scheduling cannot exhaust the deadline under test.
        assert.ok(await waitFor(() => api.writes.some(text => text.startsWith('Set-Location'))), 'The shell PID must be known before the short directory deadline is advanced.');
        t.mock.timers.tick(args.timeoutMs - 1);
        const reads = clock.mock.callCount();
        assert.ok(await waitFor(() => settled || clock.mock.callCount() > reads), 'The driver must poll one millisecond before the deadline.');
        assert.equal(settled, false, 'The directory wait must last until its deadline.');
        t.mock.timers.tick(1);
        if (!await waitFor(() => settled)) {
            api.emit('error', new Error('The fixture deadline was not enforced.'));
            assert.ok(await waitFor(() => settled), 'The sentinel must settle a broken deadline.');
        }
        await checked;
        const unused = backend(f);
        const result = await driveShell(unused, { ...args, shell: null });
        assert.equal(result.status, 'not_run');
        assert.equal(unused.creates, 0);
    } finally { remove(f.run); }
});
