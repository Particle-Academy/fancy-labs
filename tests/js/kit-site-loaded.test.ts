import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, mkdirSync, writeFileSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';
// @ts-expect-error -- plain ESM module, no types
import { decodeMappings, lookup, offsetToPosition } from '../../lanes/node/kit-site/sourcemap.mjs';
// @ts-expect-error -- plain ESM module, no types
import { loadedPackages, packageOfSource } from '../../lanes/node/kit-site/loaded.mjs';

// Base64 VLQ for a few small numbers, written out so the test does not use the
// decoder to build its own input.
//   A = 0, C = 1, E = 2, G = 3, I = 4, K = 5, M = 6, O = 7, Q = 8, S = 9, U = 10
test('decodes mappings into absolute generated and original positions', () => {
    // line 0: col 0 -> src 0 line 0 col 0 ; col 10 -> src 1 line 4 col 2
    // line 1: col 2 (reset per line) -> src 1 (+0) line 6 (+2) col 0 (F = -2)
    const lines = decodeMappings('AAAA,UCIE;EAEF');
    assert.deepEqual(lines[0], [[0, 0, 0, 0], [10, 1, 4, 2]]);
    assert.deepEqual(lines[1], [[2, 1, 6, 0]]);
});

test('looks up the segment at or before a generated column, never after it', () => {
    const map = { sources: ['a.js', 'b.js'], mappings: 'AAAA,UCIE' };
    assert.equal(lookup(map, 0, 0)?.source, 'a.js');
    assert.equal(lookup(map, 0, 9)?.source, 'a.js');
    assert.equal(lookup(map, 0, 10)?.source, 'b.js');
    assert.equal(lookup(map, 0, 400)?.source, 'b.js');
    assert.equal(lookup(map, 7, 0), null, 'a line with no segments maps to nothing');
});

test('turns a V8 character offset into a zero-based line and column', () => {
    const text = 'ab\ncde\n\nf';
    assert.deepEqual(offsetToPosition(text, 0), { line: 0, column: 0 });
    assert.deepEqual(offsetToPosition(text, 4), { line: 1, column: 1 });
    assert.deepEqual(offsetToPosition(text, 8), { line: 3, column: 0 });
});

test('names the first-party package a source path belongs to, and nothing else', () => {
    assert.equal(packageOfSource('../../node_modules/@particle-academy/react-fancy/dist/index.js'), '@particle-academy/react-fancy');
    assert.equal(packageOfSource('C:/fixture/node_modules/@particle-academy/fancy-cms-ui/dist/react.js'), '@particle-academy/fancy-cms-ui');
    // The innermost node_modules wins: a nested copy is its own package.
    assert.equal(packageOfSource('/n/node_modules/@particle-academy/a/node_modules/@particle-academy/b/x.js'), '@particle-academy/b');
    assert.equal(packageOfSource('C:\\fixture\\node_modules\\@particle-academy\\fancy-map\\dist\\index.js'), '@particle-academy/fancy-map');
    assert.equal(packageOfSource('../../node_modules/react/index.js'), null);
    assert.equal(packageOfSource('../../resources/js/app.tsx'), null);
});

test('a package counts only when one of its FUNCTIONS ran, through the bundle source map', () => {
    const dir = mkdtempSync(join(tmpdir(), 'kit-loaded-'));
    try {
        // Two lines of "bundle". Line 0 is react-fancy, line 1 is fancy-map.
        const code = 'function a(){}function b(){}\nfunction c(){}\n';
        mkdirSync(join(dir, 'build'), { recursive: true });
        writeFileSync(join(dir, 'build', 'app.js'), code);
        writeFileSync(join(dir, 'build', 'app.js.map'), JSON.stringify({
            version: 3,
            sources: ['../node_modules/@particle-academy/react-fancy/dist/index.js', '../node_modules/@particle-academy/fancy-map/dist/index.js'],
            mappings: 'AAAA;ACAA',
        }));

        const coverage = [{
            url: 'http://127.0.0.1:9/build/app.js',
            functions: [
                // The whole-script entry: module evaluation, never a function.
                { functionName: '', ranges: [{ startOffset: 0, endOffset: code.length, count: 1 }] },
                { functionName: 'a', ranges: [{ startOffset: 0, endOffset: 14, count: 1 }] },
                // fancy-map's function exists but never ran.
                { functionName: 'c', ranges: [{ startOffset: 29, endOffset: 43, count: 0 }] },
            ],
        }];

        const result = loadedPackages(coverage, { resolveScript: (url: string) => (url.endsWith('/build/app.js') ? join(dir, 'build', 'app.js') : null) });
        assert.deepEqual(result.packages, ['@particle-academy/react-fancy']);
        assert.equal(result.scripts, 1);
        assert.deepEqual(result.unmapped, []);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('an SSR script that lives in node_modules counts by its own path, with no map', () => {
    const dir = mkdtempSync(join(tmpdir(), 'kit-loaded-'));
    try {
        const file = join(dir, 'node_modules', '@particle-academy', 'fancy-inertia', 'dist', 'server.js');
        mkdirSync(join(file, '..'), { recursive: true });
        writeFileSync(file, 'export function s(){}\n');
        const coverage = [{
            url: pathToFileURL(file).href,
            functions: [{ functionName: 's', ranges: [{ startOffset: 7, endOffset: 21, count: 2 }] }],
        }];

        const result = loadedPackages(coverage, { resolveScript: () => null });
        assert.deepEqual(result.packages, ['@particle-academy/fancy-inertia']);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('a third-party script loaded from node_modules is neither a package nor unmapped', () => {
    const dir = mkdtempSync(join(tmpdir(), 'kit-loaded-'));
    try {
        const file = join(dir, 'node_modules', 'echarts', 'lib', 'x.js');
        mkdirSync(join(file, '..'), { recursive: true });
        writeFileSync(file, 'export function x(){}\n');
        const coverage = [{ url: pathToFileURL(file).href, functions: [{ functionName: 'x', ranges: [{ startOffset: 7, endOffset: 21, count: 1 }] }] }];

        const result = loadedPackages(coverage, { resolveScript: () => null });
        assert.deepEqual(result.packages, []);
        assert.deepEqual(result.unmapped, []);
    } finally {
        rmSync(dir, { recursive: true, force: true });
    }
});

test('a script whose map cannot be read is reported as unmapped, never silently dropped', () => {
    const coverage = [{ url: 'http://127.0.0.1:9/build/missing.js', functions: [{ functionName: 'x', ranges: [{ startOffset: 3, endOffset: 9, count: 1 }] }] }];
    const result = loadedPackages(coverage, { resolveScript: () => null });
    assert.deepEqual(result.packages, []);
    assert.deepEqual(result.unmapped, ['http://127.0.0.1:9/build/missing.js']);
});
