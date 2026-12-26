import assert from 'node:assert/strict';
import { before, after, test } from 'node:test';
import { mkdirSync, mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createElement, type ComponentType, type ReactNode } from 'react';
import { renderToString } from 'react-dom/server';
import { build } from 'vite';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const parent = join(project, 'storage/framework/testing');
let temporary: string;
let Island: ComponentType<{ type: string; children: ReactNode }>;
before(async () => {
    mkdirSync(parent, { recursive: true });
    temporary = mkdtempSync(join(parent, 'island-ssr-'));
    const bundle = await build({ configFile: false, root: project, envDir: temporary, logLevel: 'silent',
        ssr: { external: ['react', 'react/jsx-runtime'] },
        build: { ssr: join(project, 'resources/kit-site/host/resources/js/kit/Island.tsx'), write: false, minify: false,
            rollupOptions: { output: { entryFileNames: 'entry.mjs' } } } });
    assert.ok(!Array.isArray(bundle) && 'output' in bundle);
    for (const item of bundle.output) {
        const target = resolve(temporary, item.fileName);
        assert.ok(target.startsWith(temporary + sep));
        mkdirSync(dirname(target), { recursive: true });
        writeFileSync(target, item.type === 'chunk' ? item.code : item.source);
    }
    ({ Island } = await import(pathToFileURL(join(temporary, 'entry.mjs')).href));
});
after(() => {
    if (!temporary) return;
    assert.ok(temporary.startsWith(parent + sep));
    assert.equal(realpathSync(temporary), temporary);
    rmSync(temporary, { recursive: true, force: false });
});
test('the actual host wrapper preserves SSR content without claiming client readiness', () => {
    const markup = renderToString(createElement(Island, { type: 'kit:Form', children: createElement('label', null, 'Email') }));
    assert.match(markup, /data-kit-island="kit:Form"/);
    assert.match(markup, /<label>Email<\/label>/);
    assert.doesNotMatch(markup, /data-kit-island-ready/);
});
test('server rendering escapes an island type and still never sets the mounted marker', () => {
    const markup = renderToString(createElement(Island, { type: 'kit:"<Unknown>', children: 'Content' }));
    assert.match(markup, /&quot;&lt;Unknown&gt;/);
    assert.doesNotMatch(markup, /data-kit-island-ready/);
    assert.ok(markup.includes('Content'));
});
