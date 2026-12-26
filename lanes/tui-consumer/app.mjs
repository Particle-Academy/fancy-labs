// Copied into the private installed project so bare imports resolve its peers.
import fs from 'node:fs';
import net from 'node:net';
import { Transform } from 'node:stream';
import { takeCoverage } from 'node:v8';
import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { render } from 'ink';
import { FancyTuiProvider, TuiSurfaceProvider, createTuiSurfaceRegistry, useTuiSurface,
    Composer, MessageList, LiveRegion, Pillbox, Stack, Text, darkTheme, useFocusManager } from '@particle-academy/fancy-tui';
import { MicroMcpServer } from '@particle-academy/agent-integrations/mcp';
import { attachStdio } from '@particle-academy/agent-integrations/mcp/stdio';
import { registerTuiBridge } from '@particle-academy/agent-integrations/bridges/tui';
import { MemoryHumanPlusEventStore } from '@particle-academy/agent-integrations/human-plus';

const job = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));
for (const key of ['total_timeout_ms', 'max_frame_bytes', 'max_total_bytes', 'max_exchanges', 'max_connections', 'max_error_chars']) {
    if (!Number.isSafeInteger(job.bounds?.[key]) || job.bounds[key] < 1) throw new Error('Invalid TUI app bound: ' + key);
}
if (!process.stdin.isTTY || !process.stdout.isTTY) throw new Error('The TUI consumer requires its real owned pseudo-terminal.');
if (fs.existsSync(job.ready_file) || fs.existsSync(job.app_result)) throw new Error('Existing TUI app evidence is preserved.');
const registry = createTuiSurfaceRegistry();
const store = new MemoryHumanPlusEventStore();
const mcp = new MicroMcpServer({ info: { name: 'tui-consumer', version: '1.0.0' } });
const bridge = registerTuiBridge(mcp, { registry, eventStore: store, appId: 'tui-consumer', actor: { kind: 'agent', id: 'consumer', name: 'Consumer' } });
const sockets = new Set();
const transports = new Set();
const errors = [];
let instance;
let stopped = false;
let terminal = null;

function finish(code = 0) {
    if (stopped) return;
    stopped = true;
    clearTimeout(deadline);
    try { instance?.unmount(); } catch (error) { errors.push(String(error)); code = 1; }
    bridge.dispose();
    for (const socket of sockets) socket.end();
    server.close();
    process.stdin.pause();
    try { fs.writeFileSync(job.app_result, JSON.stringify({ terminal, errors, registry_ids: registry.list().map(row => row.id) }), { flag: 'wx' }); }
    catch (error) { process.stderr.write(String(error).slice(0, job.bounds.max_error_chars) + '\n'); code = 1; }
    takeCoverage();
    process.exitCode = code;
}

const server = net.createServer(socket => {
    sockets.add(socket);
    let total = 0, frame = 0, exchanges = 0;
    const bounded = new Transform({ transform(chunk, encoding, callback) {
        total += chunk.length;
        for (const byte of chunk) {
            if (byte === 10) { frame = 0; exchanges++; } else frame++;
            if (frame > job.bounds.max_frame_bytes || total > job.bounds.max_total_bytes || exchanges > job.bounds.max_exchanges) {
                callback(new Error('The private TUI MCP input exceeded its configured bound.'));
                return;
            }
        }
        callback(null, chunk);
    } });
    socket.pipe(bounded);
    const transport = attachStdio(mcp, { input: bounded, output: socket, onError: error => {
        errors.push(error.message.slice(0, job.bounds.max_error_chars));
        finish(1);
    } });
    transports.add(transport);
    socket.on('error', error => { errors.push(error.message.slice(0, job.bounds.max_error_chars)); finish(1); });
    socket.once('close', () => { sockets.delete(socket); transports.delete(transport); transport.close(); });
});
server.maxConnections = job.bounds.max_connections;
server.on('error', error => { errors.push(error.message.slice(0, job.bounds.max_error_chars)); finish(1); });
const deadline = setTimeout(() => { errors.push('TUI app deadline exceeded.'); finish(1); }, job.bounds.total_timeout_ms);

function App() {
    const [value, setValue] = useState('');
    const [messages, setMessages] = useState([]);
    const [submits, setSubmits] = useState([]);
    const [tags, setTags] = useState([]);
    const [tagInput, setTagInput] = useState('');
    const [theme, setTheme] = useState('default');
    const [live, setLive] = useState('starting');
    const forbiddenCalls = useRef(0);
    const { activeId } = useFocusManager();
    useEffect(() => {
        if (stopped) return;
        terminal = { stdin_tty: process.stdin.isTTY === true, stdout_tty: process.stdout.isTTY === true, cols: process.stdout.columns, rows: process.stdout.rows };
        fs.writeFileSync(job.ready_file, JSON.stringify({ host: '127.0.0.1', port: server.address().port, pid: process.pid, terminal }), { flag: 'wx' });
    }, []);
    const submit = useCallback(text => {
        setSubmits(previous => [...previous, text]);
        setMessages(previous => [...previous, { id: 'message-' + (previous.length + 1), role: 'user', content: 'COMMIT_' + (previous.length + 1) + ': ' + text }]);
        setValue('');
    }, []);
    const descriptor = useMemo(() => ({ id: 'host', kind: 'fixture-host',
        read: () => ({ submits, tags, theme, live, focus: activeId, forbidden_calls: forbiddenCalls.current }),
        commands: [
            { name: 'theme', policy: 'execute', invoke: () => { setTheme('custom'); return { theme: 'custom' }; } },
            { name: 'live', policy: 'execute', invoke: input => { setLive(String(input?.value ?? '')); return { changed: true }; } },
            { name: 'observe', policy: 'observe', invoke: () => { forbiddenCalls.current++; return { unexpectedly_executed: true }; } },
            { name: 'finish', policy: 'execute', invoke: () => { setImmediate(() => finish()); return { stopping: true }; } },
        ],
    }), [submits, tags, theme, live, activeId]);
    useTuiSurface(descriptor);
    const selectedTheme = theme === 'custom' ? { ...darkTheme, colors: { ...darkTheme.colors, primary: 'magenta' } } : undefined;

    return React.createElement(FancyTuiProvider, selectedTheme ? { theme: selectedTheme } : {},
        React.createElement(Stack, { gap: 0 },
            React.createElement(MessageList, { messages }),
            React.createElement(LiveRegion, null,
                React.createElement(Text, null, 'LIVE: ' + live),
                React.createElement(Composer, { id: 'compose', value, onChange: setValue, onSubmit: submit }),
                React.createElement(Pillbox, { id: 'tags', value: tags, onChange: setTags, inputValue: tagInput, onInputChange: setTagInput }),
            ),
        ),
    );
}

process.on('uncaughtException', error => { errors.push(error.message.slice(0, job.bounds.max_error_chars)); finish(1); });
process.on('unhandledRejection', error => { errors.push(String(error).slice(0, job.bounds.max_error_chars)); finish(1); });
server.listen(0, '127.0.0.1', () => {
    // This host already verified its real PTY. Keep the public renderer in
    // interactive mode even if a validation runner supplied a CI hint.
    instance = render(React.createElement(TuiSurfaceProvider, { registry }, React.createElement(App)), { exitOnCtrlC: false, interactive: true });
});
