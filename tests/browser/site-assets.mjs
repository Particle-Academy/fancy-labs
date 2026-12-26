import assert from 'node:assert/strict';
import http from 'node:http';
import { createHash } from 'node:crypto';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { CmsPage } from '@particle-academy/fancy-cms-ui';
import { loadIcons } from '@particle-academy/fancy-cms-ui/icons';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
import { capture, pinOrigins, readCaptureRequest, resolverRules } from '../../vendor/particle-academy/prism-browser/sidecar/capture.mjs';

const path = relative => fileURLToPath(new URL(relative, import.meta.url));
const mode = process.argv[2] ?? 'current';
assert.ok(['current', 'lazy-control', 'sdk-gap', 'premium', 'media'].includes(mode));
const fixture = JSON.parse(await readFile(path(`../../storage/framework/testing/site-assets/${['premium', 'media'].includes(mode) ? `${mode}-` : ''}fixture.json`), 'utf8'));
const output = path(`../../storage/framework/testing/site-assets/browser/${mode}/`);
await mkdir(output, { recursive: true });
assert.match(fixture.csp, /img-src 'self'/);
assert.match(fixture.csp, /script-src 'none'/);
assert.ok(!fixture.html.includes('<script'));
assert.ok(!fixture.html.includes('loading="lazy"'));
const icons = await loadIcons(Object.values(fixture.doc.nodes).filter(node => node.type === 'icon').map(node => node.props.name));
const react = renderToStaticMarkup(createElement(CmsPage, { doc: fixture.doc, icons, includeStyles: false, imageResolver: handle => fixture.images[handle] }));
assert.equal(fixture.html.split('<body>')[1].split('</body>')[0], react, 'Released PHP/React capture projection must match exactly.');
const files = Object.fromEntries(Object.entries(fixture.files).map(([name, encoded]) => {
    const bytes = Buffer.from(encoded, 'base64');
    assert.equal(createHash('sha256').update(bytes).digest('hex'), name.split('.')[0]);
    return [name, bytes];
}));
const requests = [], screenshots = [], offOrigin = [], errors = [];
let failImage = mode === 'sdk-gap';
const html = mode === 'lazy-control'
    ? fixture.html.replaceAll('loading="eager"', 'loading="lazy"').replace(/<link rel="preload" as="image"[^>]*\/>/g, '')
    : fixture.html;
const server = http.createServer(async (request, response) => {
    const url = new URL(request.url, 'http://fixture.test');
    requests.push({ path: url.pathname, method: request.method });
    if (url.pathname === '/') {
        response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8', 'Content-Security-Policy': fixture.csp });
        response.end(html);
    } else if (url.pathname.startsWith(`/site-assets/${fixture.manifestHash}/`) && files[url.pathname.split('/').pop()]) {
        await new Promise(resolve => setTimeout(resolve, 150));
        response.writeHead(failImage ? 404 : 200, { 'Content-Type': 'image/png', 'Cache-Control': 'private, max-age=900, immutable', 'X-Content-Type-Options': 'nosniff' });
        response.end(failImage ? '' : files[url.pathname.split('/').pop()]);
    } else if (url.pathname === '/favicon.ico') {
        response.writeHead(204); response.end();
    } else {
        response.writeHead(404); response.end();
    }
});
let browser;
try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://site-assets.test:${server.address().port}`;
    const pins = await pinOrigins([origin], async () => [{ address: '127.0.0.1', family: 4 }]);
    browser = await chromium.launch({ headless: true, args: [`--host-resolver-rules=${resolverRules(pins)}`] });
    const observed = {
        async newContext(options) {
            const context = await browser.newContext(options);
            const route = context.route.bind(context);
            context.route = (pattern, handler) => route(pattern, request => {
                if (new URL(request.request().url()).origin !== origin) offOrigin.push(request.request().url());
                return handler(request);
            });
            const newPage = context.newPage.bind(context);
            context.newPage = async () => {
                const page = await newPage();
                page.on('pageerror', error => errors.push(error.message));
                page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
                const shot = page.screenshot.bind(page);
                page.screenshot = async options => {
                    const facts = await page.evaluate(() => ({ ready: document.documentElement.hasAttribute('data-prism-capture-ready'),
                        scrollWidth: document.documentElement.scrollWidth, width: innerWidth,
                        images: [...document.querySelectorAll('[data-cms] > img[src]')].map(image => ({ currentSrc: image.currentSrc,
                            id: image.parentElement.getAttribute('data-cms'), naturalWidth: image.naturalWidth,
                            naturalHeight: image.naturalHeight, complete: image.complete, width: image.getAttribute('width'),
                            height: image.getAttribute('height'), loading: image.loading })) }));
                    screenshots.push(facts);
                    if (!failImage) {
                        assert.ok(facts.ready);
                        assert.equal(facts.images.length, 1);
                        assert.equal(facts.scrollWidth, facts.width);
                        const image = facts.images[0];
                        assert.equal(image.width, '1536'); assert.equal(image.height, '1024');
                        assert.equal(image.loading, 'eager', 'Capture projection must eagerly load every supplied image.');
                        assert.ok(image.complete && image.naturalWidth > 0 && image.naturalHeight > 0);
                        // Decoding is observed by the TEST harness, never page code.
                        await page.locator('[data-cms="test-image"] > img').evaluate(image => image.decode());
                        const computed = fixture.selections.find(selection => selection.viewportWidth === facts.width);
                        assert.equal(computed.dpr, 1);
                        assert.equal(computed.selectionMethod, 'manifest-sizes-dpr-1');
                        const selectedFile = new URL(image.currentSrc).pathname.split('/').pop();
                        assert.equal(selectedFile, computed.images[0].file);
                        assert.equal(createHash('sha256').update(files[selectedFile]).digest('hex'), computed.images[0].selectedSha256);
                    }
                    return shot(options);
                };
                return page;
            };
            return context;
        },
    };
    if (mode === 'sdk-gap') {
        failImage = false;
        await capture(observed, [origin], readCaptureRequest({ url: `${origin}/`, widths: [375], full_page: true,
            clip: false, wait_for_ready_attribute: true, measure: true, require_images: true, timeout_ms: 10000 }));
        assert.deepEqual(errors, []);
        failImage = true;
        const healthyScreenshots = screenshots.length;
        let refused = null;
        let failed = null;
        try {
            await capture(observed, [origin], readCaptureRequest({ url: `${origin}/`, widths: [375], full_page: true,
                clip: false, wait_for_ready_attribute: true, measure: true, require_images: true, timeout_ms: 10000 }));
        } catch (error) { refused = error.code ?? error.message; failed = { images: error.details?.failed_images, total: error.details?.failed_images_total }; }
        await writeFile(`${output}evidence.json`, JSON.stringify({ refused, failed, healthyScreenshots, screenshots, errors, requests, offOrigin }, null, 2));
        assert.equal(refused, 'capture_images_failed', 'The released SDK must refuse a failed image with its exact code.');
        assert.equal(failed.total, 1); assert.equal(failed.images.length, 1);
        assert.equal(failed.images[0].natural_width, 0); assert.equal(failed.images[0].decoded, false);
        assert.equal(new URL(failed.images[0].src).pathname.split('/').pop(), fixture.selections[0].images[0].file);
        assert.equal(screenshots.length, healthyScreenshots, 'A failed image must produce no screenshot.');
        console.log(JSON.stringify({ status: 'PASS', failedImageRefused: refused, output }, null, 2));
    } else {
        const { captures: results } = await capture(observed, [origin], readCaptureRequest({ url: `${origin}/`, widths: [375, 768, 1280],
            full_page: true, clip: false, wait_for_ready_attribute: true, measure: true, require_images: true, timeout_ms: 30000 }));
        assert.equal(screenshots.length, 3);
        assert.deepEqual(offOrigin, []);
        assert.deepEqual(errors, []);
        assert.ok(requests.every(request => request.method === 'GET'), 'Inert capture must not post page receipts.');
        for (const result of results) {
            const expected = fixture.selections.find(selection => selection.viewportWidth === result.width);
            assert.equal(result.facts.images_total, 1); assert.equal(result.facts.images.length, 1);
            const measured = result.facts.images[0];
            assert.ok(measured.natural_width > 0 && measured.natural_height > 0);
            assert.equal(new URL(measured.src).pathname.split('/').pop(), expected.images[0].file, 'SDK PageFacts must match the server selection.');
            await writeFile(`${output}${result.width}.png`, Buffer.from(result.png, 'base64'));
        }
        const evidence = { status: 'PASS', manifestHash: fixture.manifestHash, widths: results.map(result => result.width), screenshots,
            computedSelections: fixture.selections, sdkMeasuredImages: results.map(result => ({ width: result.width, images: result.facts.images })),
            offOriginRouteAttempts: offOrigin, consoleErrors: errors, requests,
            note: 'Actual Laravel inert response/headers and released PHP/React/SDK, deterministic technical PNGs. require_images is true. SDK PageFacts source selection is checked against server computation; harness currentSrc/decode is a second witness. No page script or receipt endpoint.' };
        await writeFile(`${output}evidence.json`, JSON.stringify(evidence, null, 2));
        console.log(JSON.stringify({ status: 'PASS', manifestHash: evidence.manifestHash, widths: evidence.widths,
            offOriginRouteAttempts: offOrigin.length, consoleErrors: errors.length, output }, null, 2));
    }
} catch (error) {
    await writeFile(`${output}failure.json`, JSON.stringify({ error: error.message, code: error.code, errors, requests, screenshots, offOrigin }, null, 2));
    throw error;
} finally {
    if (browser) await browser.close();
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
}
