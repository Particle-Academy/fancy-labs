import assert from 'node:assert/strict';
import test from 'node:test';
import type { FontAsset, PageDoc } from '@particle-academy/fancy-cms-ui';
import { prepareSiteFonts, checkSiteFontLoads } from '../../resources/js/lab/siteFonts.ts';

const sha = 'a'.repeat(64);
const doc = { id: 'font-test', seq: 0, meta: { title: 'Fonts', slug: '/', scrollMode: 'smooth' }, theme: { font: { body: { family: 'Inter', source: 'bundled', weights: [400] } } }, breakpoints: ['base'], nodes: {} } as PageDoc;
const asset: FontAsset = { family: 'Inter', source: 'bundled', manifestSha256: sha, faces: [{ src: `/site-fonts/${'b'.repeat(64)}.woff2`, sha256: 'b'.repeat(64), weight: [100, 900], style: 'normal' }] };

test('missing or malformed structured font assets produce a deliberate error before Editor renders', () => {
    assert.equal(prepareSiteFonts(doc, {}).error, true);
    assert.equal(prepareSiteFonts(doc, { 'bundled:Inter': { ...asset, faces: [] } }).error, true);
    const ready = prepareSiteFonts(doc, { 'bundled:Inter': asset });
    assert.equal(ready.error, false);
    assert.equal(ready.resolver({ family: 'Inter', source: 'bundled', weights: [400], styles: ['normal'] })?.manifestSha256, sha);
});

test('legacy documents retain normal rendering without any font registry or browser load', async () => {
    const legacy = { ...doc, theme: { font: { body: 'system-ui' } } } as PageDoc;
    const ready = prepareSiteFonts(legacy, {});assert.equal(ready.error, false);
    assert.equal(await checkSiteFontLoads([], { load: async () => { throw new Error('No load expected'); } }), true);
});

test('failed or empty FontFace loads report unavailable instead of accepting resolved fonts.ready', async () => {
    const required = [{ family: `cms-font-${sha}`, weight: 400, style: 'normal' }];
    assert.equal(await checkSiteFontLoads(required, { load: async () => [] }), false);
    assert.equal(await checkSiteFontLoads(required, { load: async () => { throw new Error('font 404'); } }), false);
    assert.equal(await checkSiteFontLoads(required, { load: async (font) => { assert.equal(font, `normal 400 16px "cms-font-${sha}"`); return [{ status: 'loaded' }]; } }), true);
});
