import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(new URL('../../lanes/terminal/terminal-worker.mjs', import.meta.url), 'utf8');

test('the real-PTY reporter enables raw input before observing resize-sensitive dimensions', () => {
    let raw = false;
    let data;
    const rows = [];
    const stdout = { columns: 90, rows: 30, isTTY: true,
        write(text) {
            assert.equal(raw, true, 'Cooked input leaves Node Windows TTY geometry stale after a PTY resize.');
            rows.push(JSON.parse(text.slice(text.indexOf(' ') + 1)));
        } };
    const stdin = { isTTY: true, setEncoding() {}, setRawMode(value) { raw = value; },
        on(name, callback) { assert.equal(name, 'data'); data = callback; } };
    vm.runInNewContext(source, { Buffer, process: { argv: ['node', 'worker', 'worker-test', '1024', '4'],
        pid: 1234, stdin, stdout, stderr: { write() {} }, exit(code) { throw new Error('exit:' + code); } } });
    assert.deepEqual([rows[0].c, rows[0].r], [90, 30]);
    stdout.columns = 110;
    stdout.rows = 40;
    data('SIZE\r\n');
    assert.deepEqual([rows.at(-1).c, rows.at(-1).r], [110, 40]);
    data('SUM\n');
    assert.equal(rows.at(-1).value, '7006652');
    assert.throws(() => data('EXIT\n'), /exit:7/);
});
