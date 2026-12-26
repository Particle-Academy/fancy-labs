// The `cli` benchmark's driver: the CANDIDATE fancy-cli, run the way a
// consumer runs it, in a scratch Vite + React project, against a registry
// served over loopback from the committed snapshot (lanes/cli/registry).
//
//   node lanes/cli/driver.mjs <job.json> <result.json>
//
// It records FACTS and judges nothing: for every `add`, what the snapshot and
// the disk say must happen (computed here, before the call, from the served
// JSON and the files already present) beside what the CLI printed and what is
// on disk afterwards. App\Lab\Cli\CliChecks compares the two.
//
// The CLI is run as `node <fixture>/node_modules/fancy-cli/dist/index.js`, the
// file the packed candidate installed, never a copy from the lab or from npm.
// FANCY_CLI_NO_UPDATE_CHECK keeps it off the network; NO_COLOR keeps its
// output parseable. `--no-install` throughout: the vendored code resolves
// its npm dependencies from the lab's node_modules, so the run installs
// nothing and the printed install command is checked instead.
import { spawn } from 'node:child_process';
import { createHash } from 'node:crypto';
import { copyFileSync, existsSync, mkdirSync, readdirSync, readFileSync, rmSync, statSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { dirname, join, relative, resolve, sep } from 'node:path';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const result = { version: null, help: null, init: null, steps: [], build: null, served: [], errors: [] };
const save = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));

const ANSI = /\x1b\[[0-9;]*m/g;
const posix = (p) => p.split(sep).join('/');
const sha = (s) => createHash('sha256').update(s).digest('hex');
const COMPONENTS = 'src/components/fancy/';

// ---------------------------------------------------------------- the registry
const registryRoot = resolve(job.registry_dir);
const server = createServer((req, res) => {
    const url = new URL(req.url ?? '/', 'http://127.0.0.1');
    const file = resolve(registryRoot, '.' + decodeURIComponent(url.pathname));
    result.served.push(url.pathname);
    // Only files under the snapshot, only .json: anything else is the 404 the
    // hosted registry answers for an unknown slug.
    if (!file.startsWith(registryRoot + sep) || !file.endsWith('.json') || !existsSync(file) || !statSync(file).isFile()) {
        res.writeHead(404, { 'content-type': 'application/json' });
        res.end(JSON.stringify({ error: 'not found' }));
        return;
    }
    res.writeHead(200, { 'content-type': 'application/json' });
    res.end(readFileSync(file));
});
await new Promise((ok) => server.listen(0, '127.0.0.1', ok));
const registryUrl = `http://127.0.0.1:${server.address().port}`;

const item = (name) => {
    const file = join(registryRoot, 'r', `${name}.json`);
    return existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : null;
};
const closureOf = (names) => {
    const seen = new Map();
    const visit = (n) => {
        if (seen.has(n)) return;
        const it = item(n);
        if (!it) throw new Error(`the snapshot has no ${n}`);
        seen.set(n, it);
        (it.registryDependencies ?? []).forEach(visit);
    };
    names.forEach(visit);
    return [...seen.values()];
};
const componentPath = (target) => COMPONENTS + target.replace(/\\/g, '/').replace(/^\/+/, '').replace(/^components\/fancy\//, '');

// ------------------------------------------------------------------ the app
const app = resolve(job.app_dir);
rmSync(app, { recursive: true, force: true });
mkdirSync(app, { recursive: true });
writeFileSync(join(app, 'package.json'), JSON.stringify({ name: 'flabs-cli-scratch-app', private: true, type: 'module' }, null, 2) + '\n');

const tree = () => {
    const out = {};
    const walk = (dir) => {
        for (const e of readdirSync(dir, { withFileTypes: true })) {
            const p = join(dir, e.name);
            if (e.isDirectory()) {
                if (e.name !== 'dist' && e.name !== 'node_modules') walk(p);
            } else {
                out[posix(relative(app, p))] = sha(readFileSync(p));
            }
        }
    };
    walk(app);
    return out;
};

// Asynchronous on purpose: the registry is served from THIS process, so a
// synchronous spawn would block the very event loop the CLI is fetching from.
const exec = (command, args, options, timeoutMs) => new Promise((done) => {
    const t = Date.now();
    const child = spawn(command, args, { ...options, stdio: ['ignore', 'pipe', 'pipe'] });
    let stdout = '';
    let stderr = '';
    let error = null;
    child.stdout.on('data', (d) => { stdout += d; });
    child.stderr.on('data', (d) => { stderr += d; });
    const timer = setTimeout(() => { error = `timed out after ${timeoutMs} ms`; child.kill(); }, timeoutMs);
    child.on('error', (e) => { error = String(e.message); });
    child.on('close', (code, signal) => {
        clearTimeout(timer);
        done({ args, exit: code, signal: signal ?? null, stdout: stdout.replace(ANSI, ''), stderr: stderr.replace(ANSI, ''), ms: Date.now() - t, error });
    });
});

// `args` records the CLI's own arguments, never the path of the script it ran.
const cli = async (args) => ({ ...(await exec(job.node, [job.cli, ...args], {
    cwd: app,
    env: { ...process.env, NO_COLOR: '1', FORCE_COLOR: '0', FANCY_CLI_NO_UPDATE_CHECK: '1' },
}, 120000)), args });

// What a component add printed: the files under "Files written (N)", the
// files and count under "Skipped N existing file(s)", and the install command.
const parseAdd = (stdout) => {
    const lines = stdout.split(/\r?\n/);
    const out = { written_count: null, written: [], skipped_count: null, skipped: [], install: null, nothing_new: /Nothing new written/.test(stdout), done: /^Done\.$/m.test(stdout) };
    let section = null;
    for (const line of lines) {
        let m;
        if ((m = line.match(/^Files written \((\d+)\)/))) { out.written_count = Number(m[1]); section = 'written'; continue; }
        if ((m = line.match(/^Skipped (\d+) existing file\(s\)/))) { out.skipped_count = Number(m[1]); section = 'skipped'; continue; }
        if ((m = line.match(/^\s+run:\s+(.+)$/))) { out.install = m[1].trim(); section = null; continue; }
        if ((m = line.match(/^\s{2}([+=])\s(.+)$/)) && section) {
            (section === 'written' ? out.written : out.skipped).push(m[2].trim());
            continue;
        }
        if (line.trim() === '' || /^\S/.test(line)) section = null;
    }
    return out;
};

const addStep = async (name, names, { overwrite = false } = {}) => {
    const closure = closureOf(names);
    const files = new Map();
    for (const it of closure) for (const f of it.files ?? []) if (!files.has(componentPath(f.target))) files.set(componentPath(f.target), f.content);
    const before = tree();
    const existing = [...files.keys()].filter((p) => p in before);
    const expected = {
        items: closure.map((i) => i.name).sort(),
        written: (overwrite ? [...files.keys()] : [...files.keys()].filter((p) => !(p in before))).sort(),
        skipped: (overwrite ? [] : existing).sort(),
        dependencies: [...new Set(closure.flatMap((i) => i.dependencies ?? []))].sort(),
    };
    const run = await cli(['add', ...names, '--no-install', ...(overwrite ? ['--overwrite'] : [])]);
    const after = tree();
    const disk = { missing: [], differs: [] };
    for (const [p, content] of files) {
        if (!(p in after)) disk.missing.push(p);
        else if (expected.written.includes(p) && after[p] !== sha(content)) disk.differs.push(p);
    }
    // A skipped file must still hold what was there before the call.
    const kept = expected.skipped.filter((p) => after[p] !== before[p]);
    return { name, kind: 'component', names, overwrite, expected, observed: parseAdd(run.stdout), disk: { ...disk, changed_skipped: kept }, run: trim(run) };
};

const trim = (run) => ({ ...run, stdout: run.stdout.slice(-6000), stderr: run.stderr.slice(-3000) });

try {
    // ---------------------------------------------------------- help, version
    const version = await cli(['--version']);
    result.version = { exit: version.exit, value: version.stdout.trim(), expected: job.expected_version };
    const help = await cli(['--help']);
    result.help = { exit: help.exit, names_kit: /Fancy Dev Kit/.test(help.stdout), first_line: help.stdout.split(/\r?\n/)[0] ?? '' };

    // ------------------------------------------------------------------ init
    const init = await cli(['init', '--yes']);
    let config = null;
    try {
        config = JSON.parse(readFileSync(join(app, 'fancy.json'), 'utf8'));
    } catch (e) {
        config = null;
    }
    result.init = { exit: init.exit, config_written: config !== null, components_dir: config?.dirs?.components ?? null, registry_default: config?.registry ?? null, run: trim(init) };
    if (config === null) throw new Error('init wrote no readable fancy.json; nothing after it can run');
    config.registry = registryUrl;
    writeFileSync(join(app, 'fancy.json'), JSON.stringify(config, null, 2) + '\n');

    // ------------------------------------------------------------------ adds
    result.steps.push(await addStep('add-simple', ['skip-link']));
    result.steps.push(await addStep('add-shared-lib', ['select']));
    result.steps.push(await addStep('add-npm-deps', ['button']));
    result.steps.push(await addStep('add-media-channel', ['channel-guide']));

    // ------------------------------------------------------------ a flow node
    {
        const node = JSON.parse(readFileSync(join(registryRoot, 'r', 'nodes', 'particle-academy__ui_effect.json'), 'utf8'));
        const nodeBase = COMPONENTS + 'flow-nodes/';
        const expected = node.files.filter((f) => !f.target.split('/').includes('php')).map((f) => nodeBase + f.target).sort();
        const run = await cli(['add', 'node', 'ui_effect', '--backend', 'js', '--no-install']);
        const after = tree();
        const written = [];
        let inAdded = false;
        for (const line of run.stdout.split(/\r?\n/)) {
            if (/^Added/.test(line)) { inAdded = true; continue; }
            const m = line.match(/^\s{2}\+\s(.+)$/);
            if (inAdded && m) written.push(m[1].trim());
            else if (inAdded && line.trim() === '') inAdded = false;
        }
        const missing = expected.filter((p) => !(p in after));
        const differs = node.files.filter((f) => !f.target.split('/').includes('php')).filter((f) => after[nodeBase + f.target] !== undefined && after[nodeBase + f.target] !== sha(f.content)).map((f) => nodeBase + f.target);
        const php = Object.keys(after).filter((p) => p.endsWith('.php'));
        result.steps.push({ name: 'add-flow-node', kind: 'node', names: [node.kind], expected: { written: expected }, observed: { written: written.sort() }, disk: { missing, differs, php }, run: trim(run) });
    }

    // ------------------------------------------- a re-run keeps a local edit
    {
        const edited = COMPONENTS + 'skip-link/SkipLink.tsx';
        writeFileSync(join(app, edited), '// a local edit the CLI must keep\n' + readFileSync(join(app, edited), 'utf8'));
        const step = await addStep('rerun-keeps-edits', ['skip-link']);
        step.edited = { path: edited, kept: readFileSync(join(app, edited), 'utf8').startsWith('// a local edit the CLI must keep') };
        result.steps.push(step);
        const over = await addStep('overwrite-restores', ['skip-link'], { overwrite: true });
        over.edited = { path: edited, restored: !readFileSync(join(app, edited), 'utf8').startsWith('// a local edit the CLI must keep') };
        result.steps.push(over);
    }

    // ------------------------------------------------- an unknown slug fails
    {
        const before = tree();
        const run = await cli(['add', 'no-such-component-lab', '--no-install']);
        const after = tree();
        const output = run.stdout + run.stderr;
        result.steps.push({
            name: 'unknown-slug-fails-cleanly', kind: 'unknown', names: ['no-such-component-lab'],
            observed: { exit: run.exit, names_slug: output.includes('no-such-component-lab'), says_not_found: /not found/i.test(output), stack_trace: /^\s+at\s.+:\d+:\d+\)?$/m.test(output), tree_unchanged: JSON.stringify(before) === JSON.stringify(after) },
            run: trim(run),
        });
    }

    // -------------------------------------------------------------- the build
    {
        mkdirSync(join(app, 'src'), { recursive: true });
        copyFileSync(join(job.app_template, 'index.html'), join(app, 'index.html'));
        copyFileSync(join(job.app_template, 'main.tsx'), join(app, 'src', 'main.tsx'));
        const r = await exec(job.node, [job.vite, 'build', '--config', job.vite_config], {
            cwd: app, env: { ...process.env, CLI_APP_ROOT: app, CLI_OUT: join(app, 'dist') },
        }, 300000);
        const assets = existsSync(join(app, 'dist', 'assets')) ? readdirSync(join(app, 'dist', 'assets')).filter((f) => f.endsWith('.js')) : [];
        const bundle = assets.map((f) => readFileSync(join(app, 'dist', 'assets', f), 'utf8')).join('\n');
        const markers = Object.fromEntries(job.bundle_markers.map((m) => [m, bundle.includes(m)]));
        result.build = { exit: r.exit, ms: r.ms, error: r.error, index_html: existsSync(join(app, 'dist', 'index.html')), assets, markers, output: (r.stdout + r.stderr).slice(-4000) };
    }
} catch (e) {
    result.errors.push(String(e?.stack ?? e));
} finally {
    server.close();
    save();
}
