import test from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { StdioClient } from '../../lanes/flow-mcp-node/client.mjs';
import { startFixture } from '../Support/flow-mcp-fixture.mjs';

const options = { timeout_ms: 2000, stop_timeout_ms: 2000, max_frame_bytes: 8192, max_exchanges: 20 };
const echo = `process.stdin.setEncoding('utf8'); let pending=''; process.stdin.on('data',chunk=>{ pending+=chunk;
  while(pending.includes('\\n')) { const end=pending.indexOf('\\n'); const message=JSON.parse(pending.slice(0,end)); pending=pending.slice(end+1);
    if(message.id !== undefined) process.stdout.write(JSON.stringify({jsonrpc:'2.0',id:message.id,result:{method:message.method}})+'\\n');
  }});`;

test('fixture startup does not consume the two-second response budget', async () => {
    const client = await startFixture(`await new Promise(resolve=>setTimeout(resolve,2100)); ${echo}`, options);
    try { assert.deepEqual(await client.request('initialize', {}, 'slow-init'), { method: 'initialize' }); }
    finally { await client.close(); }
    assert.equal(client.exitCode, 0);
    assert.equal(client.stopped, true);
});

test('the external client correlates real newline-delimited JSON-RPC replies and stops its child', async () => {
    const client = await startFixture(echo, options);
    try {
        assert.deepEqual(await client.request('initialize', { protocolVersion: '2025-11-25' }, 'init'), { method: 'initialize' });
        client.notify('notifications/initialized');
        assert.deepEqual(await client.request('tools/list', {}, 'tools'), { method: 'tools/list' });
        assert.equal(client.exchanges.init.request.method, 'initialize');
        assert.equal(client.exchanges.tools.response.id, client.exchanges.tools.request.id);
    } finally { await client.close(); }
    assert.equal(client.exitCode, 0);
    assert.equal(client.stopped, true);
});

for (const [name, output] of [
    ['stdout log pollution', 'not a JSON frame'],
    ['uncorrelated reply', JSON.stringify({ jsonrpc: '2.0', id: 999, result: {} })],
    ['malformed envelope', JSON.stringify({ id: 1, result: {} })],
    ['oversized frame', 'x'.repeat(8193)],
]) {
    test(`the client refuses ${name}`, async () => {
        const program = `process.stdin.once('data',()=>process.stdout.write(${JSON.stringify(output + '\n')}));`;
        const client = await startFixture(program, options);
        try { await assert.rejects(client.request('tools/list', {}, 'tools')); }
        finally { await client.close(); }
        assert.equal(client.stopped, true);
    });
}

test('an exited server cannot masquerade as a successful empty response', async () => {
    const client = await startFixture("process.stdin.once('data',()=>process.exit(7));", options);
    try { await assert.rejects(client.request('tools/list', {}, 'tools')); }
    finally { await client.close(); }
    assert.equal(client.exitCode, 7);
    assert.equal(client.stopped, true);
});

test('the stdio preload accepts a file URL and blocks real network attempts', async () => {
    const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'flow-mcp-network-'));
    const log = path.join(directory, 'attempts.log');
    const guard = new URL('../../lanes/flow-mcp-node/no-network.mjs', import.meta.url).href;
    const client = new StdioClient([process.execPath, '--import', guard, '-e', "fetch('https://example.com/forbidden')"], directory,
        { ...process.env, FLABS_MCP_NETWORK_LOG: log }, options);
    try {
        await client.closed;
        assert.equal(client.exitCode, 1);
        assert.equal(fs.readFileSync(log, 'utf8'), 'blocked network call\n');
        assert.match(client.stderr, /no network capability/);
    } finally {
        await client.close();
        fs.rmSync(directory, { recursive: true });
    }
});

test('an unresponsive server times out and only the owned child is stopped', async () => {
    const client = await startFixture('process.stdin.resume(); setInterval(()=>{},1000)',
        { ...options, timeout_ms: 50, stop_timeout_ms: 50 });
    try { await assert.rejects(client.request('tools/list', {}, 'tools'), /exceeded 50 ms/); }
    finally { await client.close(); }
    assert.equal(client.stopped, true);
    assert.notEqual(client.exitCode, 0);
});

test('a fixture that exits before readiness is refused and stopped', async () => {
    await assert.rejects(startFixture('process.exit(7)', options), /before readiness \(exit 7\)/);
});
