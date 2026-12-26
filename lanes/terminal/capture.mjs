// Finite Node consumer. The lab launches it with a private coverage directory.
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { StringDecoder } from 'node:string_decoder';
import { setTimeout as delay } from 'node:timers/promises';
import { fileURLToPath } from 'node:url';
import { takeCoverage } from 'node:v8';
import { assertPrivateHost, evaluate, hostEnvironment } from './consumer-contract.mjs';
import { validateJob } from './job.mjs';
import { loadSelected, ownExecution, readCoverage, verifyInstalled } from './provenance.mjs';
import { driveTerminal, stageRetained } from './session.mjs';
import { chooseShell, driveShell } from './shell-session.mjs';
import { runParser } from './parser-process.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));
const noSnapshots = { readSnapshot: () => null, writeSnapshot: () => 1,
    deleteSnapshot: () => undefined, encrypting: () => false };
const normal = value => process.platform === 'win32' ? value.toLowerCase() : value;
const alive = pid => {
    try { process.kill(pid, 0); return true; }
    catch (error) { return error.code !== 'ESRCH'; }
};

function physical(dir) {
    if (!fs.lstatSync(dir).isDirectory() || normal(fs.realpathSync(dir)) !== normal(path.resolve(dir))) {
        throw new Error('The terminal consumer requires its own physical directory.');
    }
    return path.resolve(dir);
}

function backendChannel(backend, options, registerPid, replay = false) {
    let data = () => {};
    let exit = () => {};
    let error = () => {};
    let attached;
    const id = options.id;
    backend.on('data', (key, chunk) => {
        if (key === id) {
            registerPid(backend.list().find(row => row.id === id)?.pid);
            data(chunk);
        }
    });
    backend.on('exit', (key, result) => { if (key === id) exit(result.exitCode); });
    backend.on('create-error', (key, result) => { if (key === id) error(new Error(result.message)); });
    backend.on('error', failure => error(failure));
    return { onData: cb => { data = cb; }, onExit: cb => { exit = cb; }, onError: cb => { error = cb; },
        start: () => {
            attached = backend.create(options);
            if (attached.pid > 0) registerPid(attached.pid);
            if (replay && attached.scrollback) data(attached.scrollback);
        },
        write: text => backend.write(id, process.platform === 'win32' ? text.replace(/\n/g, '\r\n') : text),
        resize: (cols, rows) => backend.resize(id, cols, rows),
        attached: () => attached,
        helperPid: () => backend.list().find(row => row.id === id)?.pid,
    };
}

function ptyChannel(api, argv, cwd, env, registerPid, owned, dimensions = { cols: 90, rows: 30 }) {
    let data = () => {};
    let exit = () => {};
    let error = () => {};
    let pty;
    const decoder = new StringDecoder('utf8');
    return { onData: cb => { data = cb; }, onExit: cb => { exit = cb; }, onError: cb => { error = cb; },
        start: () => {
            pty = api.open({ argv, cwd, env, ...dimensions });
            owned.push(pty);
            if (pty.pid) registerPid(pty.pid);
            pty.onData(chunk => { if (pty.childPid) registerPid(pty.childPid); data(decoder.write(chunk)); });
            pty.onExit(code => { data(decoder.end()); exit(code); });
            pty.onError(failure => error(failure));
        },
        write: text => pty.write(process.platform === 'win32' ? text.replace(/\n/g, '\r\n') : text),
        resize: (cols, rows) => pty.resize(cols, rows),
    };
}

export async function pipeClosed(socket, timeoutMs, pollMs) {
    if (![timeoutMs, pollMs].every(value => Number.isSafeInteger(value) && value > 0)) {
        throw new Error('Pipe cleanup needs positive finite timeout and poll bounds.');
    }
    const deadline = Date.now() + timeoutMs;
    while (Date.now() < deadline) {
        const closed = await new Promise(resolve => {
            const client = net.createConnection(socket);
            const timer = setTimeout(() => { client.destroy(); resolve(false); }, Math.max(1, deadline - Date.now()));
            client.once('connect', () => { clearTimeout(timer); client.destroy(); resolve(false); });
            client.once('error', error => {
                clearTimeout(timer); client.destroy();
                resolve(['ENOENT', 'ECONNREFUSED'].includes(error.code));
            });
        });
        if (closed) return true;
        const remaining = deadline - Date.now();
        if (remaining > 0) await delay(Math.min(pollMs, remaining));
    }
    return false;
}

export async function capture(input) {
    const job = validateJob(input);
    const run = physical(job.run_dir);
    const project = physical(job.project_dir);
    const marker = JSON.parse(fs.readFileSync(path.join(run, '.terminal-run.json'), 'utf8'));
    if (marker.tag !== job.tag || typeof marker.project_dir !== 'string'
        || normal(path.resolve(marker.project_dir)) !== normal(project)) throw new Error('The owned run marker does not match this job.');
    const coverage = physical(path.join(run, 'coverage'));
    if (!process.env.NODE_V8_COVERAGE || normal(path.resolve(process.env.NODE_V8_COVERAGE)) !== normal(coverage)) {
        throw new Error('The terminal consumer was not launched with its own V8 coverage directory.');
    }
    const manifest = JSON.parse(fs.readFileSync(path.join(project, 'package.json'), 'utf8'));
    if (manifest.name !== 'flabs-terminal-consumer' || manifest.private !== true) throw new Error('A private installed consumer project is required.');
    const proof = verifyInstalled(project, job.selected);
    const temporary = path.join(run, "owner's temp");
    const home = path.join(run, 'home');
    const destination = path.join(run, "changed directory's name");
    for (const directory of [temporary, home, destination]) fs.mkdirSync(directory, { recursive: false });
    const env = { ...hostEnvironment(process.env, { userData: path.join(run, 'profile'), tag: job.tag, coverage }),
        TEMP: temporary, TMP: temporary, TMPDIR: temporary, HOME: home, USERPROFILE: home,
        XDG_CONFIG_HOME: home, XDG_DATA_HOME: home };
    // This changes only the finite consumer, before package code or children load.
    for (const key of Object.keys(process.env)) delete process.env[key];
    Object.assign(process.env, env);
    const options = { tag: job.tag, timeoutMs: job.limits.timeout_ms, pollMs: job.limits.poll_ms,
        maxBytes: job.limits.max_bytes, maxResizeProbes: job.limits.max_resize_probes };
    const until = async (label, condition) => {
        const end = Date.now() + job.limits.timeout_ms;
        while (Date.now() < end) { const value = condition(); if (value) return value; await delay(job.limits.poll_ms); }
        throw new Error('Terminal consumer deadline exceeded: ' + label);
    };
    const started = new Set();
    const track = pid => { if (Number.isSafeInteger(pid) && pid > 0 && pid !== process.pid) started.add(pid); };
    const ptys = [];
    const terminals = [];
    const clients = [];
    let host;
    let privateSocket;
    let api;
    const receipt = { schema: 'terminal-consumer-v1', focus: job.focus, external_model_calls: 0,
        platform: process.platform, packages: {}, executed: {}, failures: [] };
    try {
        const worker = path.join(here, 'terminal-worker.mjs');
        const workerArgs = [worker, job.tag, String(job.limits.max_command_bytes), String(job.limits.max_requests)];
        if (job.focus !== 'pty') {
            api = await loadSelected(proof.host);
            api.configureInProcessBackend({ settings: { get: key => key === 'track_cwd' ? 'on' : undefined }, snapshots: noSnapshots });
            const backend = api.inProcessBackend();
            const firstId = job.tag + '-local';
            terminals.push({ backend, id: firstId });
            const initial = backendChannel(backend, { id: firstId, cwd: run, shell: process.execPath,
                args: workerArgs, cols: 90, rows: 30, env }, track);
            receipt.inprocess = await driveTerminal(initial, options);
            track(receipt.inprocess.commandPid);

            const shellId = job.tag + '-shell';
            terminals.push({ backend, id: shellId });
            backend.on('data', key => { if (key === shellId) track(backend.list().find(row => row.id === shellId)?.pid); });
            receipt.shell = await driveShell(backend, { ...options, id: shellId, run, temp: temporary, destination, env,
                shell: chooseShell(process.platform, env), track, maxStartupFiles: job.limits.max_startup_files });

            const profile = path.join(run, 'profile');
            fs.mkdirSync(profile, { recursive: false });
            const defaultSocket = api.socketPathFor(profile);
            const hostname = os.hostname;
            try { os.hostname = () => 'flabs-terminal-' + job.tag; privateSocket = api.socketPathFor(profile); }
            finally { os.hostname = hostname; }
            if (process.platform === 'win32' && privateSocket === defaultSocket) throw new Error('Private host pipe did not differ from the real host default.');
            const hostScript = fs.realpathSync(api.ptyHostScriptPath());
            const relative = path.relative(proof.host.dir, hostScript).split(path.sep).join('/');
            if (!Object.hasOwn(proof.host.files, relative)) throw new Error('The host script is outside the selected package.');
            const log = fs.openSync(path.join(run, 'host.log'), 'wx');
            try {
                host = spawn(process.execPath, ['--require', path.join(here, 'private-pipe.cjs'), hostScript],
                    { cwd: profile, env, windowsHide: true, detached: false, stdio: ['ignore', log, log] });
            } finally { fs.closeSync(log); }
            let hostError;
            host.on('error', failure => { hostError = failure; });
            track(host.pid);
            const pidfile = await until('the owned host pidfile', () => {
                if (hostError) throw hostError;
                if (host.exitCode !== null) throw new Error('The private host exited before startup.');
                return api.readPidfile(profile);
            });
            const probe = JSON.parse(fs.readFileSync(path.join(profile, '.flabs-terminal-probe.json'), 'utf8'));
            assertPrivateHost(pidfile, probe, { pid: host.pid, tag: job.tag, expectedSocket: privateSocket,
                defaultSocket, platform: process.platform, protocol: api.PROTOCOL_VERSION });
            const connect = async () => {
                const client = await api.HostClient.connect(privateSocket, noSnapshots, job.limits.timeout_ms,
                    { requestTimeoutMs: job.limits.timeout_ms, heartbeatIntervalMs: 0 });
                clients.push(client);
                if (client.hostPid !== host.pid) throw new Error('The connected host is not the owned child.');
                return client;
            };
            const client = await connect();
            const retainedId = job.tag + '-retained';
            const create = { id: retainedId, cwd: run, shell: process.execPath, args: workerArgs, cols: 90, rows: 30, env };
            terminals.push({ backend: client, id: retainedId });
            const staged = backendChannel(client, create, track);
            const stagedFacts = await stageRetained(staged, options);
            track(stagedFacts.commandPid);
            const beforePid = await until('the retained helper pid', () => staged.helperPid());
            track(beforePid);
            client.disconnect();
            const second = await connect();
            terminals.push({ backend: second, id: retainedId });
            const replay = backendChannel(second, create, track, true);
            const completed = await driveTerminal(replay, options);
            receipt.reattach = { existing: replay.attached().existing, beforePid,
                afterPid: replay.attached().pid, differentClient: client !== second,
                scrollback: replay.attached().scrollback, exit: completed.exit };
        } else {
            const pty = await loadSelected(proof.pty);
            receipt.inprocess = await driveTerminal(ptyChannel(pty, [process.execPath, ...workerArgs], run, env, track, ptys), options);
            track(receipt.inprocess.commandPid);
        }
        if (job.focus !== 'host') {
            receipt.parser = await runParser(proof.pty.entry, job.limits.parser, { project, run, env, track, maxBytes: job.limits.max_bytes });
            const pty = await loadSelected(proof.pty);
            const script = path.join(run, process.platform === 'win32' ? 'ordinary.cmd' : 'ordinary.sh');
            fs.writeFileSync(script, process.platform === 'win32' ? '@echo off\r\necho ordinary:%1\r\nexit /b 0\r\n' : 'printf "ordinary:%s\\n" "$1"\n', { flag: 'wx' });
            let refused = false;
            try {
                const unexpected = pty.open({ argv: [path.join(run, 'ordinary.cmd'), 'one&two'], cwd: run, env, cols: 90, rows: 30 });
                ptys.push(unexpected); track(unexpected.pid);
                unexpected.onData(() => {}); unexpected.onError(() => {});
            } catch (error) { refused = /refus|batch|argument/i.test(error.message); }
            const argv = process.platform === 'win32' ? [script, 'plain'] : ['/bin/sh', script, 'plain'];
            let output = '';
            let ended = null;
            let failure;
            const positive = pty.open({ argv, cwd: run, env, cols: 90, rows: 30 });
            ptys.push(positive); track(positive.pid);
            positive.onData(chunk => {
                track(positive.childPid);
                output += chunk.toString('utf8');
                if (output.length > job.limits.max_bytes) failure = new Error('Ordinary command output limit exceeded.');
            });
            positive.onError(error => { failure = error; });
            positive.onExit(code => { ended = { code }; });
            await until('the ordinary command exit', () => { if (failure) throw failure; return ended; });
            receipt.batch = { refused, ordinaryOutput: output, ordinaryExit: ended.code,
                positive_scope: process.platform === 'win32' ? 'windows-batch' : 'posix-script' };
        }
    } catch (error) { receipt.failures.push({ check: 'driver', detail: error.message }); }
    finally {
        for (const { backend, id } of terminals) { try { backend.kill(id); } catch { /* Still clean up the other owned handles. */ } }
        for (const pty of ptys) { try { if (!pty.exited) pty.kill(); } catch { /* Report survivors below. */ } }
        for (const client of [...clients].reverse()) {
            try { if (host?.exitCode === null) await client.shutdownHost(job.limits.timeout_ms); } catch { /* Own child fallback only. */ }
            client.disconnect();
        }
        if (host?.exitCode === null && host?.pid) host.kill();
        try { await until('all owned children to stop', () => [...started].every(pid => !alive(pid))); }
        catch (error) { receipt.failures.push({ check: 'cleanup', detail: error.message }); }
        receipt.cleanup = { started: [...started], remainingOwned: [...started].filter(alive),
            pipeClosed: privateSocket ? await pipeClosed(privateSocket, job.limits.timeout_ms, job.limits.poll_ms) : null };
    }
    try {
        takeCoverage();
        const documents = readCoverage(coverage, { maxFiles: job.limits.max_coverage_files, maxBytes: job.limits.max_coverage_bytes });
        const executed = ownExecution(documents, proof, { maxFunctions: job.limits.max_functions });
        receipt.functions = executed;
        for (const [role, row] of Object.entries(proof)) {
            receipt.packages[role] = { name: row.name, commit: row.commit, integrity: row.integrity };
            receipt.executed[role] = executed[role].length;
        }
    } catch (error) { receipt.failures.push({ check: 'identity', detail: error.message }); }
    receipt.failures.push(...evaluate(receipt, job.selected, job.focus, job.limits.parser));
    return receipt;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        const receipt = await capture(JSON.parse(fs.readFileSync(process.argv[2], 'utf8')));
        process.stdout.write(JSON.stringify(receipt) + '\n');
        process.exitCode = receipt.failures.length ? 1 : 0;
    } catch (error) {
        process.stderr.write('Terminal consumer refused: ' + error.message + '\n');
        process.exitCode = 1;
    }
}
