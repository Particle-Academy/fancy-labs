import assert from 'node:assert/strict';
import { spawnSync } from 'node:child_process';
import test from 'node:test';
import { fileURLToPath } from 'node:url';

const worker = fileURLToPath(new URL('../../lanes/terminal/terminal-worker.mjs', import.meta.url));
const timeout = Number(process.env.FLABS_TERMINAL_UNIT_TIMEOUT_MS ?? 5000);
function run(input, args = ['unit383', '128', '20']) {
    return spawnSync(process.execPath, [worker, ...args], { input, encoding: 'utf8', timeout,
        env: {}, windowsHide: true, maxBuffer: 65536 });
}

test('the finite worker reports actual TTY state, executes its command and returns its exit code', () => {
    const result = run('SUM\nSIZE\nEXIT\n');
    assert.equal(result.status, 7, result.stderr);
    const rows = result.stdout.trim().split(/\r?\n/).map(line => {
        assert.ok(line.startsWith('FLABS-unit383 '));
        return JSON.parse(line.slice('FLABS-unit383 '.length));
    });
    assert.equal(rows[0].e, 'ready');
    assert.equal(rows[0].tty, false, 'A unit-test pipe must never claim to be a terminal.');
    assert.equal(rows[1].value, String(1234 * 5678));
    assert.deepEqual(rows[2], { e: 'size', c: null, r: null });
    assert.equal(result.signal, null);
});

test('unknown or unbounded worker input fails with no command result', () => {
    for (const [input, args] of [
        ['NOT_A_COMMAND\n', ['unit383', '128', '20']],
        ['x'.repeat(129), ['unit383', '128', '20']],
        ['SUM\nSUM\n', ['unit383', '128', '1']],
        ['SUM\n', ['../invalid', '128', '20']],
    ]) {
        const result = run(input, args);
        assert.equal(result.status, 2, result.stderr);
        assert.ok(!result.stdout.includes('"value"') || input.startsWith('SUM\nSUM'), result.stdout);
    }
});
