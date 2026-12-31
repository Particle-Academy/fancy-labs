import assert from 'node:assert/strict';
import { after, before, test } from 'node:test';
import { mkdirSync, mkdtempSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createElement, type ComponentType } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { build } from 'vite';
import type { KitArtifacts } from '../../resources/js/lab/KitRunEvidence';
import type { RunLane } from '../../resources/js/lab/types';

const project = resolve(dirname(fileURLToPath(import.meta.url)), '../..');
const parent = join(project, 'storage/framework/testing');
let temporary: string;
let view: Record<string, unknown>;

before(async () => {
    mkdirSync(parent, { recursive: true });
    temporary = mkdtempSync(join(parent, 'pdf-evidence-view-'));
    const entry = join(temporary, 'entry.ts');
    const inertia = join(temporary, 'inertia.mjs');
    writeFileSync(inertia, 'import { createElement } from "react"; export const Link = ({ children, ...props }) => createElement("a", props, children); export const router = { reload() { throw new Error("Navigation is outside this server-rendered view test"); } };');
    writeFileSync(entry, [
        `export { LaneInspector } from ${JSON.stringify(join(project, 'resources/js/lab/LaneInspector.tsx'))};`,
        `export { KitRunEvidenceContent } from ${JSON.stringify(join(project, 'resources/js/lab/KitRunEvidence.tsx'))};`,
    ].join('\n'));
    const bundle = await build({
        configFile: false, root: project, envDir: temporary, logLevel: 'silent',
        resolve: { alias: { '@': join(project, 'resources/js'), '@inertiajs/react': inertia } },
        ssr: { external: ['react', 'react/jsx-runtime', 'react-dom', '@particle-academy/react-fancy'] },
        build: {
            ssr: entry, write: false, minify: false,
            rollupOptions: { output: { entryFileNames: 'view.mjs', chunkFileNames: '[name]-[hash].mjs' } },
        },
    });
    assert.ok(!Array.isArray(bundle) && 'output' in bundle);
    for (const item of bundle.output) {
        const target = resolve(temporary, item.fileName);
        assert.ok(target.startsWith(temporary + sep));
        mkdirSync(dirname(target), { recursive: true });
        writeFileSync(target, item.type === 'chunk' ? item.code : item.source);
    }
    view = await import(pathToFileURL(join(temporary, 'view.mjs')).href);
});

after(() => {
    if (!temporary) return;
    assert.ok(temporary.startsWith(parent + sep));
    assert.equal(realpathSync(temporary), temporary);
    rmSync(temporary, { recursive: true, force: false });
});

test('the actual PDF lane inspector opens package artifacts instead of a website review', () => {
    const lane: RunLane = {
        id: 7, run_id: 3, test_lane_id: 2, position: 1, runtime: 'php', builder: 'reference',
        model: null, reference: 'pdf-reader-python-v1', label: 'Python PDF upload reference',
        status: 'clean', structural: 'pass', structural_reasoning: 'Ten checks passed.',
        semantic: 'unknown', semantic_reasoning: 'No model judge.',
        report: { kind: 'pdf-reader-python' }, stack: null, error: null,
        started_at: null, finished_at: null,
    };
    const render = (kind: string) => renderToStaticMarkup(createElement(
        view.LaneInspector as ComponentType<Record<string, unknown>>,
        { lane: { ...lane, report: { kind } }, lab: 'sites', test: { structural: '', semantic: '' }, onLane: () => {} },
    ));
    const html = render('pdf-reader-python');
    assert.match(html, /Reading the run(?:&#x27;|&#39;|')s artifacts/);
    assert.doesNotMatch(html, /data-testid="site-not-judged"/);
    assert.match(render('kit-site'), /Reading the run(?:&#x27;|&#39;|')s artifacts/);
    assert.match(render('site'), /data-testid="site-not-judged"/);
});

test('PDF artifacts show all ten checks, selected code and links to original receipts', () => {
    const checks = ['host', 'page-text', 'word-boxes', 'redaction', 'encrypted', 'damaged', 'bytes-mode', 'path-mode', 'missing-path', 'schemes'];
    const files = ['pdf-reader-result.json', 'pdf-reader-oracle.json', 'pdf-reader-execution.json', 'inputs/plain.pdf'];
    const data: KitArtifacts = {
        kind: 'pdf-reader-python', run_dir_exists: true, host: null, timing: null,
        acceptance: [], failures: [], contrast_crosscheck: [], screenshots: [], pages: [],
        used: [{ repo: 'fine-print-py', name: 'fancy-fine-print', ecosystem: 'pypi', version: '0.2.0', reference: '272f76f58816ae2c25796bf7a00709e7753d59f2' }],
        steps: checks.map((call, index) => ({ index, call, by: 'lab', pass: true })),
        files: files.map((path) => ({ path, type: path.endsWith('.pdf') ? 'pdf' : 'json', label: 'PDF receipt', bytes: 123, url: `/lab/lanes/7/artifacts/file?f=${encodeURIComponent(path)}` })),
        unclassified: [], scratch: 0,
    };
    const html = renderToStaticMarkup(createElement(
        view.KitRunEvidenceContent as ComponentType<{ laneId: number; data: KitArtifacts }>, { laneId: 7, data },
    ));
    assert.match(html, /PDF upload checks/);
    for (const check of checks) assert.ok(html.includes(check), check);
    for (const file of files) assert.ok(html.includes(encodeURIComponent(file)), file);
    assert.match(html, /fancy-fine-print/);
    assert.match(html, /272f76f5/);
});
