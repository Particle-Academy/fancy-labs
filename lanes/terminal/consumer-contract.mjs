import path from 'node:path';
import { judgeParser } from './parser-growth.mjs';

export const PACKAGES = Object.freeze({ host: '@particle-academy/fancy-term-host', pty: '@particle-academy/fancy-pty' });
export const ORACLE = '7006652';

export function assertPrivateHost(pidfile, probe, context) {
    if (!Number.isSafeInteger(context.pid) || context.pid <= 0 || pidfile?.pid !== context.pid
        || probe?.pid !== context.pid || probe?.tag !== context.tag || !context.tag
        || pidfile?.protocolVersion !== context.protocol
        || typeof context.expectedSocket !== 'string' || !context.expectedSocket
        || pidfile?.socketPath !== context.expectedSocket
        || (context.platform === 'win32' && pidfile.socketPath === context.defaultSocket)) {
        throw new Error('Refused: the pidfile and private pipe do not belong to the host this run started.');
    }
}

export function hostEnvironment(source, { userData, tag, coverage }) {
    if (typeof userData !== 'string' || !userData || typeof coverage !== 'string' || !coverage
        || typeof tag !== 'string' || !/^[a-z0-9]+(?:-[a-z0-9]+)*$/i.test(tag)) {
        throw new Error('A terminal test needs its own profile, coverage directory and private host tag.');
    }
    const keep = new Set(['path', 'pathext', 'systemroot', 'systemdrive', 'windir', 'comspec',
        'temp', 'tmp', 'tmpdir', 'home', 'userprofile', 'appdata', 'localappdata', 'lang', 'tz']);
    const env = Object.fromEntries(Object.entries(source).filter(([key, value]) => keep.has(key.toLowerCase()) && typeof value === 'string'));
    return { ...env, GENIE_USERDATA: path.resolve(userData), FLABS_TERMINAL_TAG: tag, NODE_V8_COVERAGE: path.resolve(coverage) };
}

/** Consume measured facts, never a package's dependency closure or a version probe. */
export function evaluate(receipt, selected, focus = 'both', parserLimits) {
    const failures = [];
    const fail = (check, detail) => failures.push({ check, detail });
    if (!['both', 'host', 'pty'].includes(focus) || receipt?.focus !== focus) {
        fail('driver', 'The receipt must match the requested terminal test.');
        return failures;
    }
    if (receipt?.schema !== 'terminal-consumer-v1' || receipt?.external_model_calls !== 0) {
        fail('driver', 'A complete zero-paid terminal consumer receipt is required.');
    }
    const required = focus === 'both' ? ['host', 'pty'] : [focus];
    const selectedRoles = Object.keys(selected ?? {});
    if (selectedRoles.some(role => !Object.hasOwn(PACKAGES, role))) {
        fail('identity', 'Only the explicitly selected terminal packages can earn credit.');
    }
    for (const role of new Set([...required, ...selectedRoles.filter(role => Object.hasOwn(PACKAGES, role))])) {
        const expected = selected?.[role];
        const actual = receipt?.packages?.[role];
        if (expected?.name !== PACKAGES[role] || actual?.name !== expected?.name
            || !/^[0-9a-f]{40}$/.test(expected?.commit ?? '') || actual?.commit !== expected?.commit
            || typeof expected?.integrity !== 'string' || !expected.integrity || actual?.integrity !== expected.integrity
            || !Number.isSafeInteger(receipt?.executed?.[role]) || receipt.executed[role] <= 0) {
            fail('identity', `${role}: the selected packed bytes and own execution were not proved.`);
        }
    }
    const live = receipt?.inprocess;
    if (live?.tty !== true || !live?.output?.includes(ORACLE) || live?.exit !== 7
        || live?.initial?.cols !== 90 || live?.initial?.rows !== 30
        || live?.resized?.cols !== 110 || live?.resized?.rows !== 40) {
        fail('lifecycle', 'Real command output, terminal size, resize and exit code must all arrive.');
    }
    const reattach = receipt?.reattach;
    if (focus !== 'pty' && (reattach?.existing !== true || reattach?.differentClient !== true
        || !Number.isSafeInteger(reattach?.beforePid) || reattach.beforePid <= 0
        || reattach?.beforePid !== reattach?.afterPid || !reattach?.scrollback?.includes(ORACLE) || reattach?.exit !== 7)) {
        fail('reattach', 'A new client must rejoin the same retained terminal and replay its real output.');
    }
    if (focus !== 'pty') {
        const shell = receipt?.shell;
        const normalPath = value => process.platform === 'win32' ? path.resolve(value).toLowerCase() : path.resolve(value);
        const samePath = (a, b) => typeof a === 'string' && typeof b === 'string' && normalPath(a) === normalPath(b);
        const inside = file => {
            if (typeof shell?.temp_root !== 'string' || !path.isAbsolute(shell.temp_root)
                || typeof file !== 'string' || !path.isAbsolute(file)) return false;
            const relative = path.relative(shell.temp_root, file);
            return relative !== '' && relative !== '..' && !relative.startsWith('..' + path.sep) && !path.isAbsolute(relative);
        };
        if (shell?.status !== 'passed' || !['powershell', 'zsh', 'fish'].includes(shell?.shell)
            || !Number.isSafeInteger(shell?.command_pid) || shell.command_pid <= 0
            || !samePath(shell?.changed_cwd, shell?.expected_cwd) || samePath(shell?.initial_cwd, shell?.changed_cwd)
            || !Array.isArray(shell?.startup_files) || shell.startup_files.length === 0 || shell.startup_files.some(file => !inside(file))
            || (shell.shell === 'powershell' && !path.basename(shell.temp_root ?? '').includes("'")) || shell?.exit !== 0) {
            fail('shell-cwd', shell?.status === 'not_run' ? 'Not run: no supported shell was available; this cannot count as a pass.'
                : 'A real shell must use its private startup files and report the changed working directory.');
        }
        const functions = receipt?.functions?.host;
        for (const [name, file] of [['cwdHookSpawn', 'shells.ts'], ['writeShim', 'shells.ts'], ['privateTempDir', 'private-dir.ts']]) {
            if (!Array.isArray(functions) || !functions.some(row => row?.name === name && row.count > 0
                && typeof row.source === 'string' && row.source.endsWith('/src/' + file))) {
                fail('shell-execution', 'No measured ' + name + ' execution from src/' + file + '.');
            }
        }
    }
    const batch = receipt?.batch;
    if (focus !== 'host') {
        const parser = judgeParser(receipt?.parser, parserLimits);
        if (!parser.measured) fail('parser-measured', 'Complete finite CPU samples must match the captured parser settings; a safety stop is not a growth measurement.');
        if (!parser.noSpawn) fail('parser-no-spawn', 'The real denied spawn canary and zero candidate spawn attempts are required.');
        if (parser.measured && !parser.growth) fail('parser-growth', 'Median per-call CPU exceeded the configured ratio at an input doubling.');
    }
    if (focus !== 'host' && (batch?.refused !== true || !batch?.ordinaryOutput?.includes('ordinary:plain') || batch?.ordinaryExit !== 0)) {
        fail('batch', 'Both the refused argument and an ordinary successful invocation are required.');
    }
    const cleanup = receipt?.cleanup;
    if (!Array.isArray(cleanup?.started) || cleanup.started.length === 0
        || cleanup.started.some(pid => !Number.isSafeInteger(pid) || pid <= 0)
        || !Array.isArray(cleanup?.remainingOwned) || cleanup.remainingOwned.length !== 0
        || (focus !== 'pty' && cleanup?.pipeClosed !== true)) {
        fail('cleanup', 'The private pipe and every process started by this run must be closed.');
    }
    return failures;
}
