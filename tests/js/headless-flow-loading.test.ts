import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, readdirSync, readFileSync, writeFileSync, rmSync, realpathSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join, resolve, relative } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));

test('the real installed Flow runner executes only its headless first-party module contract', () => {
    const retained = JSON.parse(readFileSync(join(root, 'tests/Fixtures/headless-flow-trace.json'), 'utf8'));
    assert.deepEqual(retained.packages, ['@particle-academy/fancy-flow']);
    assert.ok(retained.modules.includes('@particle-academy/fancy-flow/dist/engine.js'));
    assert.ok(retained.modules.includes('@particle-academy/fancy-flow/dist/registry.js'));
    const dir = mkdtempSync(join(tmpdir(), 'flabs-headless-flow-'));
    try {
        const coverage = join(dir, 'coverage');
        mkdirSync(coverage);
        const request = join(dir, 'request.json');
        writeFileSync(request, JSON.stringify({ schema: { version: 1, metadata: { name: 'headless loading control' }, graph: {
            nodes: [{ id: 'start', kind: 'manual_trigger' }, { id: 'snap', kind: 'lab_snapshot', config: { label: 'executed' } }],
            edges: [{ id: 'edge', source: 'start', target: 'snap' }],
        } }, initialInputs: { start: { value: 'control' } } }));
        const env: NodeJS.ProcessEnv = { ...process.env, NODE_V8_COVERAGE: coverage };
        // The actual runner has no model client. Blank provider credentials as defence in depth.
        for (const key of Object.keys(env)) {
            if (/(API_KEY|ACCESS_TOKEN|SECRET)/i.test(key)) env[key] = '';
        }
        const invoke = (...args: string[]) => JSON.parse(execFileSync(process.execPath, [join(root, 'lanes/node/flow-runner.mjs'), ...args], { cwd: root, env, encoding: 'utf8', timeout: 60000 }));
        assert.equal(invoke('version').name, '@particle-academy/fancy-flow');
        assert.ok(invoke('kinds').includes('lab_snapshot'));
        const result = invoke('run', request);
        assert.equal(result.ok, true, JSON.stringify(result));
        assert.equal(result.snapshots[0].label, 'executed');
        // Rich input is a separate UI opt-in; requesting its kind cannot import its renderer.
        writeFileSync(request, JSON.stringify({ schema: { version: 1, metadata: { name: 'unmounted rich input' }, graph: {
            nodes: [{ id: 'start', kind: 'manual_trigger' }, { id: 'rich', kind: 'rich_user_input' }],
            edges: [{ id: 'edge', source: 'start', target: 'rich' }],
        } } }));
        assert.ok(invoke('run', request).unsupported.includes('rich_user_input'));
        const packages = new Set<string>();
        for (const file of readdirSync(coverage)) {
            const report = JSON.parse(readFileSync(join(coverage, file), 'utf8'));
            for (const script of report.result) {
                const match = script.url.match(/\/node_modules\/(@particle-academy\/[^/]+)\//);
                if (match && script.functions.some((fn: { ranges: { count: number }[] }) => fn.ranges.some(range => range.count > 0))) packages.add(match[1]);
            }
        }
        assert.deepEqual([...packages].sort(), retained.packages, 'An entrypoint now executes a new first-party package: review the loading contract and coverage map instead of inheriting its dependency closure.');
    } finally {
        const parent = realpathSync(tmpdir());
        const target = resolve(dir);
        assert.equal(relative(parent, target).startsWith('..'), false);
        assert.ok(target.startsWith(join(parent, 'flabs-headless-flow-')));
        rmSync(target, { recursive: true, force: true });
    }
});
