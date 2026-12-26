import assert from 'node:assert/strict';
import http from 'node:http';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
import { capture, pinOrigins, readCaptureRequest, resolverRules } from '../../vendor/particle-academy/prism-browser/sidecar/capture.mjs';

const path = relative => fileURLToPath(new URL(relative, import.meta.url));
const label = process.argv[2] ?? 'current';
assert.match(label, /^[a-z0-9-]+$/);
const fixture = JSON.parse(await readFile(path('../../storage/framework/testing/site-image-security/fixture.json'), 'utf8'));
const output = path(`../../storage/framework/testing/site-image-security/browser/${label}/`);
await mkdir(output, { recursive: true });
assert.match(fixture.csp, /script-src 'none'/);
const nonce = fixture.csp.match(/style-src 'nonce-([a-f0-9]+)'/)[1];
// Deliberately bypass the host's document guard in this test fixture, so the
// independent, actual response CSP is the only layer stopping these resources.
const external = 'https://outside.invalid/security-probe.png';
const data = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>');
const html = fixture.html.replace('</head>', `<style nonce="${nonce}">#css-probe{width:20px;height:20px;background-image:url(${external}?css)}</style></head>`)
    .replace('</body>', `<img id="external-probe" src="${external}" alt="Deliberate external probe"><img id="data-probe" src="${data}" alt="Deliberate data probe"><div id="css-probe"></div></body>`);
const served = [];
const server = http.createServer((request, response) => {
    served.push(request.url);
    response.setHeader('Content-Type', 'text/html; charset=UTF-8');
    response.setHeader('Content-Security-Policy', fixture.csp);
    response.end(html);
});
let browser;
const attempts = [], violations = [], imageFacts = [];
try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://image-security.test:${server.address().port}`;
    const pins = await pinOrigins([origin], async () => [{ address: '127.0.0.1', family: 4 }]);
    browser = await chromium.launch({ headless: true, args: [`--host-resolver-rules=${resolverRules(pins)}`] });
    // Instrument real Chromium and the unmodified published capture. The SDK's
    // existing off-origin abort stays intact: even a RED test cannot make an
    // actual outbound connection or DNS lookup to the reserved .invalid host.
    const observed = {
        async newContext(options) {
            const context = await browser.newContext(options);
            const route = context.route.bind(context);
            context.route = (pattern, handler) => route(pattern, request => {
                if (new URL(request.request().url()).origin !== origin) attempts.push(request.request().url());
                return handler(request);
            });
            const newPage = context.newPage.bind(context);
            context.newPage = async () => {
                const page = await newPage();
                page.on('console', message => {
                    if (message.type() === 'error' && /content security policy|violat.*img-src/i.test(message.text())) violations.push(message.text());
                });
                const screenshot = page.screenshot.bind(page);
                page.screenshot = async options => {
                    imageFacts.push(await page.evaluate(() => ({ width: innerWidth,
                        externalWidth: document.querySelector('#external-probe').naturalWidth,
                        dataWidth: document.querySelector('#data-probe').naturalWidth,
                    })));
                    return screenshot(options);
                };
                return page;
            };
            return context;
        },
    };
    const { captures } = await capture(observed, [origin], readCaptureRequest({ url: `${origin}/page`, widths: [375, 768, 1280],
        full_page: true, clip: false, measure: true, wait_for_ready_attribute: true, timeout_ms: 30000 }));
    for (const result of captures) {
        const png = Buffer.from(result.png, 'base64');
        assert.equal(png.readUInt32BE(16), result.width);
        await writeFile(`${output}${result.width}.png`, png);
    }
    await writeFile(`${output}evidence.json`, JSON.stringify({ csp: fixture.csp, widths: captures.map(x => x.width),
        served, offOriginRouteAttempts: attempts, cspViolations: violations, imageFacts,
        sdk: 'Unmodified vendor/particle-academy/prism-browser/sidecar/capture.mjs',
        note: 'Adversarial fixture retains the real Laravel render response CSP. SDK routing and pinned DNS prevent real outbound traffic even in RED.',
    }, null, 2) + '\n');
    assert.deepEqual(captures.map(x => x.width), [375, 768, 1280]);
    assert.equal(attempts.length, 0, 'CSP must stop external img and CSS image requests before the SDK network filter');
    assert.ok(violations.length >= 3, 'Chromium must report the image CSP violations');
    assert.ok(imageFacts.every(x => x.externalWidth === 0 && x.dataWidth === 0), 'External and data image sources must both be blocked');
    console.log(JSON.stringify({ status: 'PASS', widths: captures.map(x => x.width), offOriginRouteAttempts: attempts.length,
        cspViolations: violations.length, imageFacts, output }, null, 2));
} finally {
    if (browser) await browser.close();
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
}
