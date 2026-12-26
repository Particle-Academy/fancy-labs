import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { CmsPage, emitDocCss } from '@particle-academy/fancy-cms-ui';
import { loadIcons } from '@particle-academy/fancy-cms-ui/icons';

// The lab renders a site in PHP (particle-academy/fancy-cms) and in React
// (@particle-academy/fancy-cms-ui), and the two must agree byte for byte.
// They only do as a released PAIR: on 2026-11-14 a charlotte pin pulled
// fancy-cms 0.9.1 in through Composer while npm stayed on fancy-cms-ui 0.13.0,
// so PHP emitted 0.9.1's overflow-wrap base rules and JS did not. Nothing in
// CI compared them: only the browser test site-reference.mjs did, and CI does
// not run it. This is its no-browser half, on every fixture it renders.

const root = fileURLToPath(new URL('../../', import.meta.url));
const rendered = spawnSync('php', ['tests/browser/render-reference.php'], { cwd: root, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
const cases: Record<string, { doc: any; rendered: { css: string; html: string } }> =
    rendered.status === 0 ? JSON.parse(rendered.stdout) : {};

const installed = (() => {
    const composer = JSON.parse(readFileSync(`${root}vendor/composer/installed.json`, 'utf8'));
    const php = (composer.packages ?? composer).find((p: { name: string }) => p.name === 'particle-academy/fancy-cms')?.version;
    const js = JSON.parse(readFileSync(`${root}node_modules/@particle-academy/fancy-cms-ui/package.json`, 'utf8')).version;
    return `installed: fancy-cms ${php}, fancy-cms-ui ${js}; upgrade them together`;
})();

test('the PHP reference renderer runs and renders every fixture', () => {
    assert.equal(rendered.status, 0, rendered.stderr || rendered.error?.message);
    assert.ok(Object.keys(cases).length >= 2, 'expected the premium and plain pages at least');
});

for (const [name, fixture] of Object.entries(cases)) {
    test(`${name}: PHP and JS emit the same stylesheet (${installed})`, () => {
        assert.equal(fixture.rendered.css, emitDocCss(fixture.doc), installed);
    });

    test(`${name}: PHP and React render the same markup`, async () => {
        const icons = await loadIcons(Object.values(fixture.doc.nodes as Record<string, any>)
            .filter((node) => node.type === 'icon').map((node) => node.props.name));
        const react = renderToStaticMarkup(createElement(CmsPage, { doc: fixture.doc, icons, includeStyles: false }));
        assert.equal(fixture.rendered.html, react, installed);
    });
}
