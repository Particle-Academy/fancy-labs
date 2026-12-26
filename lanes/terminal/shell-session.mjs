import fs from 'node:fs';
import path from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

const normal = value => process.platform === 'win32' ? value.toLowerCase() : value;
const same = (a, b) => normal(path.resolve(a)) === normal(path.resolve(b));

export function chooseShell(platform = process.platform, env = process.env, exists = fs.existsSync) {
    if (platform === 'win32') {
        const root = env.SystemRoot ?? env.SYSTEMROOT;
        const command = root ? path.join(root, 'System32/WindowsPowerShell/v1.0/powershell.exe') : null;
        if (!command || !exists(command)) throw new Error('The Windows shell check requires PowerShell.');
        return { kind: 'powershell', command, args: ['-NoLogo', '-NoProfile', '-ExecutionPolicy', 'Bypass'] };
    }
    for (const [kind, paths] of [['zsh', ['/bin/zsh', '/usr/bin/zsh', '/usr/local/bin/zsh', '/opt/homebrew/bin/zsh']],
        ['fish', ['/usr/bin/fish', '/usr/local/bin/fish', '/opt/homebrew/bin/fish']]]) {
        const command = paths.find(exists);
        if (command) return { kind, command, args: kind === 'zsh' ? ['-l', '-i'] : ['--interactive'] };
    }
    return null;
}

function startupFiles(temp, shell, maximum) {
    const expected = shell === 'powershell' ? ['osc7-profile.ps1'] : shell === 'zsh' ? ['.zshenv', '.zprofile', '.zshrc'] : ['osc7.fish'];
    const root = fs.realpathSync(temp);
    const found = [];
    let entries = 0;
    function walk(directory) {
        for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
            if (++entries > maximum) throw new Error('The shell startup file limit was exceeded.');
            const file = path.join(directory, entry.name);
            if (entry.isSymbolicLink() || !normal(fs.realpathSync(file)).startsWith(normal(root + path.sep))) {
                throw new Error('A shell startup file leaves the private temporary directory.');
            }
            if (entry.isDirectory()) walk(file);
            else if (entry.isFile() && expected.includes(entry.name)) found.push(fs.realpathSync(file));
        }
    }
    walk(temp);
    if (expected.some(name => !found.some(file => path.basename(file) === name))) {
        throw new Error('The selected package wrote no complete shell startup files in its private temporary directory.');
    }
    return found.sort();
}

export async function driveShell(backend, options) {
    const { shell, id, run, temp, destination, env, timeoutMs, pollMs, maxBytes, maxStartupFiles } = options;
    if (!shell) return { status: 'not_run', reason: 'Neither zsh nor fish is installed on this host.' };
    if ([timeoutMs, pollMs, maxBytes, maxStartupFiles].some(value => !Number.isSafeInteger(value) || value <= 0)) {
        throw new Error('The shell check requires positive finite bounds.');
    }
    if (!same(fs.realpathSync(temp), temp) || !same(fs.realpathSync(destination), destination)
        || !normal(path.resolve(temp)).startsWith(normal(path.resolve(run) + path.sep))
        || !normal(path.resolve(destination)).startsWith(normal(path.resolve(run) + path.sep))
        || (shell.kind === 'powershell' && !path.basename(temp).includes("'"))) {
        throw new Error('The shell check needs its own physical temporary and destination directories.');
    }
    const reports = [];
    let output = '';
    let failure;
    let ended;
    backend.on('cwd', (key, cwd) => { if (key === id) reports.push(cwd); });
    backend.on('data', (key, chunk) => {
        if (key === id) {
            output += chunk;
            if (Buffer.byteLength(output) > maxBytes) failure = new Error('Shell output limit exceeded.');
        }
    });
    backend.on('exit', (key, exit) => { if (key === id) ended = exit.exitCode; });
    backend.on('error', error => { failure = error; });
    const until = async (label, condition) => {
        const deadline = Date.now() + timeoutMs;
        while (Date.now() < deadline) {
            if (failure) throw failure;
            const found = condition();
            if (found) return found;
            if (ended !== undefined) throw new Error('Shell exited before ' + label + '.');
            await delay(pollMs);
        }
        throw new Error('Shell check deadline exceeded waiting for ' + label + '.');
    };
    const attached = backend.create({ id, cwd: run, shell: shell.command, args: shell.args,
        cols: 90, rows: 30, env });
    options.track?.(attached.pid);
    const files = startupFiles(temp, shell.kind, maxStartupFiles);
    const initial = await until('the initial reported working directory', () => reports.find(cwd => same(cwd, run)));
    if (!/^[a-z0-9-]+$/i.test(id)) throw new Error('The real shell requires an owned terminal ID.');
    const pidPrefix = 'FLABS-SHELL-' + id + ':';
    const pidCommand = shell.kind === 'powershell' ? "[Console]::WriteLine('" + pidPrefix + "' + $PID)"
        : "printf '" + pidPrefix + "%s\\n' \"" + (shell.kind === 'fish' ? '$fish_pid' : '$$') + '\"';
    const enter = shell.kind === 'powershell' ? '\r\n' : '\n';
    if (backend.write(id, pidCommand + enter) !== true) throw new Error('The real shell refused its identity command.');
    const commandPid = await until('the actual shell PID', () => {
        const match = new RegExp(pidPrefix + '(\\d+)').exec(output);
        const value = match ? Number(match[1]) : null;
        return Number.isSafeInteger(value) && value > 0 ? value : null;
    });
    options.track?.(commandPid);
    const quote = shell.kind === 'powershell' ? value => "'" + value.replaceAll("'", "''") + "'"
        : shell.kind === 'fish' ? value => "'" + value.replaceAll('\\', '\\\\').replaceAll("'", "\\'") + "'"
            : value => "'" + value.replaceAll("'", "'\\''") + "'";
    const command = shell.kind === 'powershell' ? 'Set-Location -LiteralPath ' + quote(destination) : 'cd -- ' + quote(destination);
    if (backend.write(id, command + enter) !== true) throw new Error('The real shell refused the directory-change command.');
    const changed = await until('the new reported directory', () => reports.find(cwd => same(cwd, destination)));
    if (backend.write(id, 'exit 0' + enter) !== true) throw new Error('The real shell refused its exit command.');
    await until('the shell exit', () => ended !== undefined ? { code: ended } : null);
    if (ended !== 0) throw new Error('The real shell returned a nonzero exit.');
    return { status: 'passed', shell: shell.kind, command_pid: commandPid, initial_cwd: initial, changed_cwd: changed,
        expected_cwd: destination, temp_root: fs.realpathSync(temp), startup_files: files, output, exit: ended };
}
