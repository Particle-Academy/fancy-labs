import { setTimeout as delay } from 'node:timers/promises';
import { stripVTControlCharacters } from 'node:util';
import { ORACLE } from './consumer-contract.mjs';

function observe(channel, options) {
    const { tag, timeoutMs, pollMs, maxBytes, maxResizeProbes } = options;
    if (!/^[a-z0-9-]+$/i.test(tag ?? '')
        || [timeoutMs, pollMs, maxBytes, maxResizeProbes].some(n => !Number.isSafeInteger(n) || n <= 0)) {
        throw new Error('The terminal session needs its own tag and positive finite limits.');
    }
    let output = '';
    let error = null;
    let exit = null;
    const events = [];
    const until = async (label, condition) => {
        const deadline = Date.now() + timeoutMs;
        while (Date.now() < deadline) {
            if (error) throw error;
            const value = condition();
            if (value !== undefined && value !== null && value !== false) return value;
            if (exit !== null) throw new Error('Terminal exited before ' + label + ': ' + exit);
            await delay(pollMs);
        }
        throw new Error('Terminal session deadline exceeded while waiting for ' + label + '.');
    };
    channel.onData(chunk => {
        output += String(chunk);
        if (Buffer.byteLength(output) > maxBytes) {
            error = new Error('Terminal output limit exceeded.');
            return;
        }
        // The tiny reporter emits short lines; split transport chunks are ordinary.
        const text = stripVTControlCharacters(output);
        const prefix = 'FLABS-' + tag + ' ';
        events.length = 0;
        for (const line of text.split(/\r?\n/)) {
            const start = line.indexOf(prefix);
            if (start < 0) continue;
            try { events.push(JSON.parse(line.slice(start + prefix.length))); }
            catch { /* An incomplete last frame is completed by the next chunk. */ }
        }
    });
    channel.onExit(code => { exit = code; });
    channel.onError(failure => { error = failure instanceof Error ? failure : new Error(String(failure)); });
    const write = command => {
        if (channel.write(command + '\n') !== true) throw new Error('Terminal refused the ' + command + ' write.');
    };
    const start = async () => {
        channel.start();
        const ready = await until('the actual terminal', () => events.find(row => row.e === 'ready'));
        if (ready.tty !== true || ready.c !== 90 || ready.r !== 30 || !Number.isSafeInteger(ready.pid) || ready.pid <= 0) {
            throw new Error('The command did not report the requested real terminal.');
        }
        write('SUM');
        await until('the command result', () => events.find(row => row.e === 'sum' && row.value === ORACLE));
        return { tty: ready.tty, commandPid: ready.pid, initial: { cols: ready.c, rows: ready.r } };
    };
    return { start, until, write, events, output: () => output, exit: () => exit };
}

/** Only the first reattach leg uses this; it cannot produce a completed receipt. */
export async function stageRetained(channel, options) {
    const observed = observe(channel, options);
    const initial = await observed.start();
    return { ...initial, output: observed.output(), exit: null, retained: true };
}

export async function driveTerminal(channel, options) {
    const observed = observe(channel, options);
    const initial = await observed.start();
    if (channel.resize(110, 40) !== true) throw new Error('Terminal refused the resize.');
    let resized = null;
    for (let attempt = 0; attempt < options.maxResizeProbes; attempt++) {
        const before = observed.events.filter(row => row.e === 'size').length;
        observed.write('SIZE');
        const value = await observed.until('the measured terminal size', () => {
            const rows = observed.events.filter(row => row.e === 'size');
            return rows.length > before ? rows.at(-1) : null;
        });
        if (value.c === 110 && value.r === 40) { resized = { cols: value.c, rows: value.r }; break; }
        await delay(options.pollMs);
    }
    if (resized === null) throw new Error('Terminal resize did not reach the command.');
    observed.write('EXIT');
    const exit = await observed.until('the actual exit', () => observed.exit() === null ? null : { code: observed.exit() });
    if (exit.code !== 7) throw new Error('The terminal reported a different exit code: ' + exit.code);
    return { ...initial, output: observed.output(), resized, exit: exit.code };
}
