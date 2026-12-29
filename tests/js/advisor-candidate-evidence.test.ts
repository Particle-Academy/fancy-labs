import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { mkdirSync, mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createElement, type ComponentType } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { build } from 'vite';
import type { KitArtifacts } from '../../resources/js/lab/KitRunEvidence';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const parent = join(project, 'storage/framework/testing');
let temporary: string;
let view: Record<string, unknown>;

before(async () => {
    mkdirSync(parent, { recursive: true });
    temporary = mkdtempSync(join(parent, 'advisor-view-'));
    const bundle = await build({
        configFile: false,
        root: project,
        envDir: temporary,
        logLevel: 'silent',
        resolve: { alias: { '@': join(project, 'resources/js') } },
        ssr: { external: ['react', 'react/jsx-runtime', 'react-dom', '@particle-academy/react-fancy'] },
        build: {
            ssr: join(project, 'resources/js/lab/KitRunEvidence.tsx'),
            write: false,
            minify: false,
            rollupOptions: { output: { entryFileNames: 'entry.mjs', chunkFileNames: '[name]-[hash].mjs' } },
        },
    });
    assert.ok(!Array.isArray(bundle) && 'output' in bundle);
    for (const item of bundle.output) {
        const target = resolve(temporary, item.fileName);
        assert.ok(target.startsWith(temporary + sep));
        mkdirSync(dirname(target), { recursive: true });
        writeFileSync(target, item.type === 'chunk' ? item.code : item.source);
    }
    view = await import(pathToFileURL(join(temporary, 'entry.mjs')).href);
});

after(() => {
    if (!temporary) return;
    assert.ok(temporary.startsWith(parent + sep));
    assert.equal(realpathSync(temporary), temporary);
    rmSync(temporary, { recursive: true, force: false });
});

test('the actual advisor artifact view displays withheld packages and safely escaped reasons', () => {
    assert.equal(typeof view.KitRunEvidenceContent, 'function');
    const base: KitArtifacts = {
        kind: 'advisor', run_dir_exists: true, host: null, timing: null,
        acceptance: [], failures: [], contrast_crosscheck: [], used: [], screenshots: [],
        pages: [], steps: [{ index: 0, call: 'late-proof', by: 'lab', pass: false, problems: ['Evidence withheld.'] }],
        files: [], unclassified: [], scratch: 0,
    };
    const render = (candidate_withheld: Record<string, string>) => renderToStaticMarkup(createElement(
        view.KitRunEvidenceContent as ComponentType<{ laneId: number; data: KitArtifacts }>,
        { laneId: 7, data: { ...base, candidate_withheld } },
    ));
    const html = render({ 'fancy-mlm-php': 'No real late HTTP proof for this commit.' });
    assert.match(html, /data-testid="candidate-withheld"/);
    assert.match(html, /fancy-mlm-php/);
    assert.match(html, /No real late HTTP proof for this commit\./);
    assert.match(html, /Advisor checks/);
    assert.doesNotMatch(render({}), /data-testid="candidate-withheld"/);
    const escaped = render({ 'fancy-mlm-php': '<script>unsafe reason</script>' });
    assert.doesNotMatch(escaped, /<script>/);
    assert.match(escaped, /&lt;script&gt;unsafe reason&lt;\/script&gt;/);
});

test('the actual artifact view renders the persisted error object without treating it as a package list', () => {
    const reason = 'Broker provenance was unavailable <script>unsafe</script>';
    const data = {
        kind: 'advisor', run_dir_exists: true, host: null, timing: null,
        acceptance: [], failures: [], contrast_crosscheck: [], used: { error: reason },
        screenshots: [], pages: [], steps: [], files: [], unclassified: [], scratch: 0,
    } as unknown as KitArtifacts;
    let html = '';
    assert.doesNotThrow(() => {
        html = renderToStaticMarkup(createElement(
            view.KitRunEvidenceContent as ComponentType<{ laneId: number; data: KitArtifacts }>,
            { laneId: 8, data },
        ));
    }, 'A persisted used.error object must render as unavailable evidence.');
    assert.match(html, /Packages this run used \(0\)/);
    assert.match(html, /Broker provenance was unavailable/);
    assert.match(html, /&lt;script&gt;unsafe&lt;\/script&gt;/);
    assert.doesNotMatch(html, /<script>/);
});

test('the actual artifact view keeps valid package counts and nullable evidence working', () => {
    const base: KitArtifacts = {
        kind: 'advisor', run_dir_exists: true, host: null, timing: null,
        acceptance: [], failures: [], contrast_crosscheck: [], used: null,
        screenshots: [], pages: [], steps: [], files: [], unclassified: [], scratch: 0,
    };
    const render = (data: KitArtifacts) => renderToStaticMarkup(createElement(
        view.KitRunEvidenceContent as ComponentType<{ laneId: number; data: KitArtifacts }>,
        { laneId: 9, data },
    ));
    assert.match(render(base), /Packages this run used \(0\)/);
    assert.match(render({ ...base, used: [{ repo: 'fixture', name: 'fixture/package', ecosystem: 'packagist', version: '1.0.0', reference: 'a'.repeat(40) }] }), /Packages this run used \(1\)/);
});

test('the artifact view shows chart PNGs as images linked to their original artifact', () => {
    const url = '/lab/lanes/9/artifacts/file?f=images%2Fchart.png';
    const data: KitArtifacts = {
        kind: 'chart-mail', run_dir_exists: true, host: null, timing: null,
        acceptance: [], failures: [], contrast_crosscheck: [], used: [], screenshots: [],
        images: [{ label: 'chart', url }], pages: [], steps: [], files: [], unclassified: [], scratch: 0,
    };
    const html = renderToStaticMarkup(createElement(
        view.KitRunEvidenceContent as ComponentType<{ laneId: number; data: KitArtifacts }>,
        { laneId: 9, data },
    ));
    assert.match(html, /aria-label="Chart images"/);
    assert.ok(html.includes(`href="${url}"`));
    assert.ok(html.includes(`src="${url}"`));
    assert.match(html, /alt="chart chart image"/);
});
