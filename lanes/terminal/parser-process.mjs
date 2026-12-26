import { spawn } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { validateParserLimits } from './parser-growth.mjs';

const here = path.dirname(fileURLToPath(import.meta.url));

/** A finite measurement child has no permission to start any further process. */
export async function runParser(entry, limits, { project, run, env, track, maxBytes }) {
    validateParserLimits(limits);
    const helper = path.join(run, 'parser-helper-must-not-exist.exe');
    if (fs.existsSync(helper)) throw new Error('The parser helper override must not exist.');
    return new Promise((resolve, reject) => {
        const child = spawn(process.execPath, ['--permission', '--allow-fs-read=' + project,
            '--allow-fs-read=' + here, '--allow-fs-read=' + run, '--allow-fs-write=' + path.join(run, 'coverage'),
            path.join(here, 'parser-worker.mjs')], { cwd: project, env, windowsHide: true, detached: false,
            stdio: ['pipe', 'pipe', 'pipe'] });
        track(child.pid);
        let output = '';
        let diagnostic = '';
        let bytes = 0;
        const fail = error => { child.kill('SIGKILL'); reject(error); };
        const timer = setTimeout(() => fail(new Error('Configured parser wall safety stop; growth not measured.')), limits.timeout_ms);
        const consume = (data, stdout) => {
            bytes += data.length;
            if (bytes > maxBytes) return fail(new Error('Parser output exceeds the configured receipt bound.'));
            if (stdout) output += data.toString('utf8'); else diagnostic += data.toString('utf8');
        };
        child.stdout.on('data', data => consume(data, true));
        child.stderr.on('data', data => consume(data, false));
        child.once('error', error => { clearTimeout(timer); fail(error); });
        child.once('close', code => {
            clearTimeout(timer);
            if (code !== 0) return reject(new Error('Parser measurement child failed; growth not measured. ' + diagnostic));
            try { resolve(JSON.parse(output)); } catch (error) { reject(error); }
        });
        child.stdin.on('error', error => fail(error));
        child.stdin.end(JSON.stringify({ entry, helper, limits }));
    });
}
