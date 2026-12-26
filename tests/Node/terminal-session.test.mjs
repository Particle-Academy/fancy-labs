import assert from 'node:assert/strict';
import test from 'node:test';

const target = new URL('../../lanes/terminal/session.mjs', import.meta.url);

// A protocol double for the session controller, never candidate execution evidence.
function channel({ noOutput = false, ignoreResize = false, exit = 7, tty = true } = {}) {
    let data;
    let ended;
    let size = { c: 90, r: 30 };
    const writes = [];
    const emit = row => {
        const text = '\x1b[32mFLABS-unit383 ' + JSON.stringify(row) + '\x1b[0m\r\n';
        data(text.slice(0, 15)); data(text.slice(15));
    };
    return { writes, onData: cb => { data = cb; }, onExit: cb => { ended = cb; }, onError: () => {},
        start: () => emit({ e: 'ready', tty, ...size, pid: 4567 }),
        resize: (c, r) => { if (!ignoreResize) size = { c, r }; return true; },
        write: command => {
            writes.push(command);
            if (command === 'SUM\n' && !noOutput) emit({ e: 'sum', value: '7006652' });
            else if (command === 'SIZE\n') emit({ e: 'size', ...size });
            else if (command === 'EXIT\n') ended(exit);
            return true;
        },
    };
}
const limits = { timeoutMs: 100, pollMs: 1, maxBytes: 4096, maxResizeProbes: 2 };

test('the session uses observed terminal replies for command, resize and exit', async () => {
    const { driveTerminal } = await import(target);
    const c = channel();
    const result = await driveTerminal(c, { tag: 'unit383', ...limits });
    assert.equal(result.tty, true);
    assert.equal(result.commandPid, 4567);
    assert.ok(result.output.includes('7006652'));
    assert.deepEqual(result.initial, { cols: 90, rows: 30 });
    assert.deepEqual(result.resized, { cols: 110, rows: 40 });
    assert.equal(result.exit, 7);
    assert.deepEqual(c.writes, ['SUM\n', 'SIZE\n', 'EXIT\n']);
});

test('missing output, ignored resize, non-TTY or wrong exit never yield a complete session', async () => {
    const { driveTerminal } = await import(target);
    for (const defect of [{ noOutput: true }, { ignoreResize: true }, { exit: 0 }, { tty: false }]) {
        await assert.rejects(driveTerminal(channel(defect), { tag: 'unit383', ...limits }));
    }
});

test('unbounded output and a failed write refuse within the supplied limits', async () => {
    const { driveTerminal } = await import(target);
    await assert.rejects(driveTerminal(channel(), { tag: 'unit383', ...limits, maxBytes: 5 }));
    const c = channel(); c.write = () => false;
    await assert.rejects(driveTerminal(c, { tag: 'unit383', ...limits }));
});
