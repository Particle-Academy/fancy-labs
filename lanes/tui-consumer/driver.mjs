import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { createRequire } from 'node:module';
import { StringDecoder } from 'node:string_decoder';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { McpClient, toolValue } from './client.mjs';

const alive = pid => {
    try { process.kill(pid, 0); return true; }
    catch (error) { return error.code !== 'ESRCH'; }
};

async function portClosed(endpoint, timeout) {
    return new Promise(resolve => {
        const socket = net.createConnection(endpoint);
        const timer = setTimeout(() => { socket.destroy(); resolve(false); }, timeout);
        socket.once('connect', () => { clearTimeout(timer); socket.destroy(); resolve(false); });
        socket.once('error', error => { clearTimeout(timer); socket.destroy(); resolve(error.code === 'ECONNREFUSED'); });
    });
}

export async function capture(job, resultFile) {
    for (const key of ['step_timeout_ms', 'total_timeout_ms', 'call_timeout_ms', 'stop_timeout_ms', 'poll_ms', 'max_frame_bytes', 'max_total_bytes', 'max_exchanges', 'max_connections', 'max_error_chars', 'max_output_bytes']) {
        if (!Number.isSafeInteger(job.bounds?.[key]) || job.bounds[key] < 1) throw new Error('Invalid TUI driver bound: ' + key);
    }
    const run = path.resolve(job.run_dir);
    const project = path.resolve(job.fixture.dir);
    for (const dir of [run, project]) {
        if (!fs.statSync(dir).isDirectory() || fs.realpathSync(dir).toLowerCase() !== dir.toLowerCase()) {
            throw new Error('The TUI consumer requires its own physical directories.');
        }
    }
    if (fs.existsSync(resultFile)) throw new Error('Existing TUI evidence is preserved.');
    const readyFile = path.join(run, 'tui-ready.json');
    const appResult = path.join(run, 'tui-app-result.json');
    const appJob = path.join(run, 'tui-app-job.json');
    const coverage = path.join(run, 'coverage');
    fs.mkdirSync(coverage, { recursive: false });
    fs.writeFileSync(appJob, JSON.stringify({ ...job, ready_file: readyFile, app_result: appResult }), { flag: 'wx' });
    const require = createRequire(path.join(project, 'package.json'));
    const ptyApi = require('@particle-academy/fancy-pty');
    const started = new Set();
    const track = pid => { if (Number.isSafeInteger(pid) && pid > 0 && pid !== process.pid) started.add(pid); };
    const result = { schema: 'flabs.tui-consumer.v1', errors: [], output: {}, exchanges: {} };
    let pty, client, ready, exit = null, failure = null, output = '';
    const decoder = new StringDecoder('utf8');
    const deadline = Date.now() + job.bounds.total_timeout_ms;
    const until = async (label, probe, allowExit = false) => {
        const end = Math.min(deadline, Date.now() + job.bounds.step_timeout_ms);
        while (Date.now() < end) {
            if (failure) throw failure;
            if (client?.error) throw client.error;
            const found = await probe();
            if (found) return found;
            if (!allowExit && exit !== null) throw new Error('The TUI app exited before ' + label + ': ' + exit);
            await delay(Math.min(job.bounds.poll_ms, Math.max(1, end - Date.now())));
        }
        throw new Error('The TUI consumer deadline was reached while waiting for ' + label + '.');
    };
    const write = bytes => { if (pty.write(bytes) !== true) throw new Error('The real TUI terminal refused keyboard bytes.'); };
    const read = async (id, condition, label = null) => {
        const row = await until('surface ' + id, async () => {
            const pair = await client.call('tools/call', { name: 'tui_surface_read', arguments: { id } });
            const value = toolValue(pair);
            return value.id === id && condition(value.state) ? pair : null;
        });
        if (label) client.keep(label, row);
        return toolValue(row).state;
    };
    const invoke = async (label, surfaceId, command, input) => {
        const args = { surfaceId, command, ...(input === undefined ? {} : { input }) };
        const pair = await client.named(label, 'tools/call', { name: 'tui_action_invoke', arguments: args });
        if (toolValue(pair)?.executed !== true) throw new Error('The TUI surface did not execute ' + command + '.');
        return pair;
    };
    try {
        pty = ptyApi.open({ argv: [process.execPath, path.join(project, 'app.mjs'), appJob], cwd: project,
            env: { ...process.env, TERM: 'xterm-256color', FORCE_COLOR: '3', NODE_V8_COVERAGE: coverage }, cols: 90, rows: 30 });
        track(pty.pid);
        pty.onData(chunk => {
            track(pty.childPid);
            output += decoder.write(chunk);
            if (Buffer.byteLength(output) > job.bounds.max_output_bytes) failure = new Error('The TUI terminal output exceeded its configured bound.');
        });
        pty.onExit(code => { output += decoder.end(); exit = code; });
        pty.onError(error => { failure = error; });
        ready = await until('the mounted real app', () => {
            if (!fs.existsSync(readyFile)) return null;
            const value = JSON.parse(fs.readFileSync(readyFile, 'utf8'));
            if (!pty.childPid) return null;
            if (value.pid !== pty.childPid) throw new Error('The MCP endpoint is not owned by this terminal child.');
            return value;
        });
        track(ready.pid);
        result.terminal = ready.terminal;
        client = await McpClient.open({ host: ready.host, port: ready.port }, job.bounds);
        await client.named('initialize', 'initialize', { protocolVersion: '2025-11-25', capabilities: {}, clientInfo: { name: 'tui-consumer-client', version: '1.0.0' } });
        client.notify('notifications/initialized');
        await client.named('tools', 'tools/list', {});
        const surfaces = await until('the mounted registry', async () => {
            const pair = await client.call('tools/call', { name: 'tui_surfaces_list', arguments: {} });
            const rows = toolValue(pair);
            return ['compose', 'tags:add', 'host'].every(id => rows.some(row => row.id === id)) ? pair : null;
        });
        client.keep('surfaces', surfaces);

        write('alpha');
        await read('compose', state => state.value === 'alpha');
        write('\x1b\r');
        await read('compose', state => state.value === 'alpha\n');
        write('beta');
        await read('compose', state => state.value === 'alpha\nbeta');
        write('\x7f');
        await read('compose', state => state.value === 'alpha\nbet');
        write('a');
        await read('compose', state => state.value === 'alpha\nbeta', 'typed');
        write('\r');
        await read('host', state => state.submits.length === 1 && state.submits[0] === 'alpha\nbeta');
        await read('compose', state => state.value === '');
        write('\t');
        await read('host', state => state.focus === 'tags:add');
        write('one,');
        await read('host', state => state.tags.length === 1 && state.tags[0] === 'one');
        write('two');
        await read('tags:add', state => state.value === 'two');
        write('\r');
        await read('host', state => JSON.stringify(state.tags) === '["one","two"]' && state.submits.length === 1, 'pills');
        // ConPTY may move a line break after SGR and rewrite ESC[39m as ESC[m.
        // Readiness only waits for the paint; the independent PHP oracle judges color.
        await until('the default Pillbox output', () => output.includes('\x1b[36m') && output.includes('[one]') && output.includes('[two]'));
        result.output.default = output;
        const customStart = output.length;
        await invoke('live-update', 'host', 'live', { value: 'changed while committed output remains' });
        await read('host', state => state.live === 'changed while committed output remains');
        await invoke('custom-theme', 'host', 'theme');
        await read('host', state => state.theme === 'custom');
        await until('the custom Pillbox output', () => output.slice(customStart).includes('\x1b[35m') && output.slice(customStart).includes('[one]') && output.slice(customStart).includes('[two]'));
        result.output.custom = output.slice(customStart);
        await invoke('set', 'compose', 'set', { value: 'bridge-value' });
        await read('compose', state => state.value === 'bridge-value', 'bridge-read');
        await invoke('submit', 'compose', 'submit');
        await read('host', state => state.submits.length === 2 && state.submits[1] === 'bridge-value');
        await until('the second committed output', () => output.includes('COMMIT_2'));

        for (const [label, name, args] of [
            ['unknown-surface', 'tui_surface_read', { id: 'missing' }],
            ['unknown-action', 'tui_action_invoke', { surfaceId: 'compose', command: 'missing' }],
            ['observe-action', 'tui_action_invoke', { surfaceId: 'host', command: 'observe' }],
        ]) {
            const pair = await client.named(label, 'tools/call', { name, arguments: args });
            if (pair.response?.result?.isError !== true) throw new Error('The bridge did not refuse ' + label + '.');
        }
        await read('host', state => state.submits.length === 2 && state.tags.length === 2, 'final');
        await invoke('finish', 'host', 'finish');
        await until('the actual app exit', () => exit !== null, true);
        result.child_exit = exit;
        if (exit !== 0) throw new Error('The TUI app failed; see tui-output.log and tui-app-result.json.');
        const app = JSON.parse(fs.readFileSync(appResult, 'utf8'));
        if (app.errors?.length || JSON.stringify(app.terminal) !== JSON.stringify(ready.terminal)) throw new Error('The native TUI app reported errors or a different terminal.');
    } catch (error) { result.errors.push(error.message.slice(0, job.bounds.max_error_chars)); }
    finally {
        client?.close();
        if (pty && exit === null) { try { pty.kill(); } catch (error) { result.errors.push(error.message.slice(0, job.bounds.max_error_chars)); } }
        const stop = Date.now() + job.bounds.stop_timeout_ms;
        while (Date.now() < stop && [...started].some(alive)) await delay(job.bounds.poll_ms);
        client?.destroy();
        result.cleanup = { child_stopped: exit !== null, remaining_owned: [...started].filter(alive),
            bridge_closed: ready ? await portClosed({ host: ready.host, port: ready.port }, job.bounds.call_timeout_ms) : false };
        result.started_pids = [...started];
        result.exchanges = client?.exchanges ?? {};
        result.client_notifications = client?.notifications ?? [];
        result.output.all = output;
        fs.writeFileSync(path.join(run, 'tui-output.log'), output, { flag: 'wx' });
        fs.writeFileSync(path.join(run, 'tui-rpc-trace.json'), JSON.stringify(client?.trace ?? []), { flag: 'wx' });
    }
    fs.writeFileSync(resultFile, JSON.stringify(result), { flag: 'wx' });
    return result;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        const result = await capture(JSON.parse(fs.readFileSync(process.argv[2], 'utf8')), process.argv[3]);
        process.exitCode = result.errors.length || result.cleanup.remaining_owned.length ? 1 : 0;
    } catch (error) { process.stderr.write(error.message + '\n'); process.exitCode = 1; }
}
