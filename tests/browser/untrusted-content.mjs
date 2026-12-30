import assert from 'node:assert/strict';
import { build } from 'vite';
import react from '@vitejs/plugin-react';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';

const path = (relative) => fileURLToPath(new URL(relative, import.meta.url));
const selected = process.argv.find((arg) => arg.startsWith('--only='))?.slice(7);
const surfaces = ['reference', 'site-finding', 'finding', 'thought'];
assert.ok(!selected || surfaces.includes(selected), 'Unknown content surface');
const output = path('../../storage/framework/testing/untrusted-content');
await mkdir(output, { recursive: true });
await build({ root: path('../../'), configFile: false, plugins: [react()], logLevel: 'warn', mode: 'development',
    define: { 'process.env.NODE_ENV': JSON.stringify('development') },
    resolve: { alias: { '@': path('../../resources/js') }, dedupe: ['react', 'react-dom', 'react/jsx-runtime'] },
    build: { lib: { entry: path('untrusted-content.fixture.tsx'), formats: ['iife'], name: 'ProseFixture', fileName: () => 'fixture.js' },
        outDir: output, emptyOutDir: false, minify: false } });

const preview = 'https://example.com/model-preview.png';
const raw = 'https://example.com/raw-preview.png';
const markdown = `A measured answer with **ordinary emphasis**.\n\n![Preview](${preview})\n\n<img src="${raw}" alt="Raw preview">\n\n\`\`\`js\nconst total = 3;\n\`\`\``;
const png = Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aV9sAAAAASUVORK5CYII=', 'base64');
const browser = await chromium.launch({ headless: true });
const results = [];
try {
    for (const surface of selected ? [selected] : surfaces) {
        const context = await browser.newContext({ viewport: { width: 1400, height: 1100 } });
        const page = await context.newPage();
        const errors = [], requests = [];
        page.setDefaultTimeout(10000);
        page.on('pageerror', (error) => errors.push(error.message));
        await page.route('**/*', async (route) => {
            const request = route.request();
            const url = new URL(request.url());
            if (url.origin !== 'http://prose.test') {
                requests.push(request.url());
                return route.fulfill({ status: 200, contentType: 'image/png', body: png });
            }
            if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: '<!doctype html><meta name="csrf-token" content="fixture"><div id="app"></div>' });
            if (url.pathname === '/reference.png') return route.fulfill({ contentType: 'image/png', body: png });
            const asset = /^\/build\/assets\/([a-zA-Z0-9._-]+)$/.exec(url.pathname);
            if (asset) return route.fulfill({ contentType: asset[1].endsWith('.woff2') ? 'font/woff2' : 'application/octet-stream',
                body: await readFile(path('../../public/build/assets/' + asset[1])) });
            if (url.pathname === '/lab/lanes/1/activity') return route.fulfill({ contentType: 'application/json', body: JSON.stringify({
                lane: { id: 1, run_id: 1, status: 'clean' },
                activities: url.searchParams.get('after') === '0' ? [{ id: 1, kind: 'thought', summary: 'Read this thought',
                    detail: { text: markdown }, level: 'info', at: '2026-01-01 00:00:00' }] : [],
            }) });
            throw new Error(`Unexpected fixture request: ${request.method()} ${url.pathname}`);
        });
        try {
            await page.goto('http://prose.test/');
            await page.evaluate(({ surface, markdown }) => { window.proseCase = surface; window.proseText = markdown; }, { surface, markdown });
            const manifest = JSON.parse(await readFile(path('../../public/build/manifest.json'), 'utf8'));
            await page.addStyleTag({ path: path('../../public/build/' + manifest['resources/css/app.css'].file) });
            await page.addScriptTag({ path: output + '/fixture.js' });
            let region;
            if (surface === 'reference') {
                region = page.locator('[data-testid="reference-1"] .max-h-64');
                const thumbnail = page.locator('[data-testid="reference-1"] > img');
                await thumbnail.evaluate((image) => image.decode());
                assert.equal(await thumbnail.count(), 1);
                assert.ok(await thumbnail.evaluate((image) => image.naturalWidth > 0), 'The trusted reference thumbnail must still load');
            } else if (surface === 'site-finding') {
                await page.getByRole('button', { name: 'The local findings, in full' }).click();
                region = page.locator('[data-testid="findings-doc"]');
            } else if (surface === 'finding') {
                await page.locator('#open-finding-1').click();
                region = page.locator('[data-finding-id="finding-1"]');
            } else {
                await page.locator('[data-activity-kind="thought"] button').click();
                region = page.locator('[data-activity-kind="thought"]');
            }
            await region.getByText('ordinary emphasis', { exact: true }).waitFor();
            assert.deepEqual(errors, [], 'The real page must render successfully');
            assert.equal(await region.locator('img').count(), 0, `${surface}: untrusted prose must not render images`);
            const text = await region.innerText();
            assert.ok(text.includes('A measured answer') && text.includes('const total = 3;'), 'Ordinary prose and code stay readable');
            for (const [address, alt] of [[preview, 'Preview'], [raw, 'Raw preview']]) {
                const link = region.locator(`a[href="${address}"]`);
                assert.equal(await link.count(), 1, `${surface}: image becomes a link`);
                assert.ok((await link.innerText()).includes(alt) && (await link.innerText()).includes(address), `${surface}: alt text and address stay visible`);
            }
            assert.deepEqual(requests, [], `${surface}: reading prose must not fetch remote images`);
            results.push({ surface, passed: true, remoteRequests: requests });
        } catch (error) {
            results.push({ surface, passed: false, reason: error.message, errors, remoteRequests: requests });
        } finally {
            await page.screenshot({ path: `${output}/${surface}.png`, fullPage: true });
            await context.close();
        }
    }
} finally {
    await browser.close();
}
await writeFile(output + '/result.json', JSON.stringify({ surfaces: results, expected: selected ? 1 : 4 }, null, 2));
for (const result of results) console.log(JSON.stringify(result));
assert.equal(results.length, selected ? 1 : 4, 'Every surface must run');
assert.ok(results.every((result) => result.passed), 'Untrusted content browser regressions failed');
