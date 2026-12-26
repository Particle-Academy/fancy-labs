import test from 'node:test';
import assert from 'node:assert/strict';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { randomBytes } from 'node:crypto';
import { pipeClosed } from '../../lanes/terminal/capture.mjs';

const timeout = Number(process.env.FLABS_TERMINAL_UNIT_TIMEOUT_MS ?? 5000);
function address() {
    const name = 'flabs-cleanup-' + process.pid + '-' + randomBytes(6).toString('hex');
    return process.platform === 'win32' ? '\\\\.\\pipe\\' + name : path.join(os.tmpdir(), name + '.sock');
}

test('cleanup waits for the owned pipe to close after its first successful connection', async () => {
    const socket = address();
    let connections = 0;
    const server = net.createServer(client => { connections++; client.destroy(); server.close(); });
    const closed = new Promise(resolve => server.once('close', resolve));
    await new Promise((resolve, reject) => { server.once('error', reject); server.listen(socket, resolve); });
    try {
        assert.equal(await pipeClosed(socket, timeout, 5), true);
        assert.equal(connections, 1, 'The test must observe the open state before closure.');
    } finally {
        if (server.listening) server.close();
        await closed;
    }
});

test('a still-open owned pipe never earns a closed result', async () => {
    const socket = address();
    const server = net.createServer(client => client.destroy());
    const closed = new Promise(resolve => server.once('close', resolve));
    await new Promise((resolve, reject) => { server.once('error', reject); server.listen(socket, resolve); });
    try {
        assert.equal(await pipeClosed(socket, 30, 5), false);
    } finally {
        server.close();
        await closed;
    }
});
