import assert from 'node:assert/strict';
import http from 'node:http';
import { createHash } from 'node:crypto';
import { readFile, mkdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { assertDistinctReviewerInputs } from './site-review-inputs.mjs';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { CmsPage } from '@particle-academy/fancy-cms-ui';
import { loadIcons } from '@particle-academy/fancy-cms-ui/icons';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
import { capture, pinOrigins, readCaptureRequest, resolverRules } from '../../vendor/particle-academy/prism-browser/sidecar/capture.mjs';

const path = relative => fileURLToPath(new URL(relative, import.meta.url));
assert.ok(process.argv[2] === undefined || ['v2', 'v3'].includes(process.argv[2]));
const version = process.argv[2] === 'v3' ? 3 : (process.argv[2] === 'v2' ? 2 : 1);
const refined = version > 1;
const root = path(`../../storage/framework/testing/${({ 1: 'site-reviewed-images', 2: 'site-refined-images', 3: 'site-v3-images' })[version]}/`);
const output = `${root}browser/`;
await mkdir(output, { recursive: true });
const fixture = JSON.parse(await readFile(`${root}fixtures.json`, 'utf8'));
assert.equal(fixture.referenceVersion, version);
assert.equal(fixture.imageCount, version === 2 ? 1 : 4);
assert.deepEqual(Object.keys(fixture.cases).sort(), ['premium', 'plain', 'mobile-overflow', 'low-contrast', 'invented-fact', 'missing-fact', 'broken-hierarchy', 'missing-alt'].sort());
const files = {};
const fontFiles = {};
for (const [src,record] of Object.entries(fixture.fontFiles ?? {})) {
    const bytes = await readFile(`${root}fonts/${record.file}`);
    assert.equal(bytes.length,record.bytes);assert.equal(createHash('sha256').update(bytes).digest('hex'),record.sha256);
    fontFiles[src] = {...record,bytes};
}
for (const record of Object.values(fixture.files)) {
    assert.match(record.file, /^[a-f0-9]{64}\.(png|webp)$/);
    const bytes = await readFile(`${root}files/${record.file}`);
    assert.equal(bytes.length, record.bytes);
    assert.equal(createHash('sha256').update(bytes).digest('hex'), record.sha256);
    files[record.file] = { bytes, mime: record.mime };
}
for (const [name, page] of Object.entries(fixture.cases)) {
    assert.match(page.csp, /script-src 'none'/);
    assert.match(page.csp, /img-src 'self'/);
    assert.ok(!page.csp.includes("'unsafe-inline'"));
    assert.ok(!page.html.includes('<script') && !page.html.includes('loading="lazy"'));
    const icons = await loadIcons(Object.values(page.doc.nodes).filter(node => node.type === 'icon').map(node => node.props.name));
    const markup = renderToStaticMarkup(createElement(CmsPage, { doc: page.doc, icons, includeStyles: false, imageResolver: handle => page.images[handle], fontResolver: ref => page.fonts?.assets?.[`${ref.source}:${ref.family}`] }));
    assert.equal(page.html.split('<body>')[1].split('</body>')[0], markup, `${name}: released PHP/React exact markup`);
}
const requests = [], errors = [], offOrigin = [], screenshots = [], evidence = [];
const captureRecords = [];
let active;
const server = http.createServer((request, response) => {
    const url = new URL(request.url, 'http://fixture.test');
    requests.push({ path: url.pathname, method: request.method });
    if (url.pathname === '/') {
        response.writeHead(200, { 'Content-Type': 'text/html; charset=UTF-8', 'Content-Security-Policy': fixture.cases[active].csp });
        response.end(fixture.cases[active].html);
    } else if (url.pathname.startsWith(`/site-assets/${fixture.cases[active].manifestHash}/`) && files[url.pathname.split('/').pop()]) {
        const file = files[url.pathname.split('/').pop()];
        response.writeHead(200, { 'Content-Type': file.mime, 'Cache-Control': 'private, max-age=900, immutable', 'X-Content-Type-Options': 'nosniff' });
        response.end(file.bytes);
    } else if (url.pathname === '/favicon.ico') {
        response.writeHead(204); response.end();
    } else if (fontFiles[url.pathname]) {
        response.writeHead(200, {'Content-Type':'font/woff2','Cache-Control':'public,max-age=31536000,immutable','X-Content-Type-Options':'nosniff'});
        response.end(fontFiles[url.pathname].bytes);
    } else { response.writeHead(404); response.end(); }
});
let browser;
const filename = src => new URL(src).pathname.split('/').pop();
const scrub = src => { const url = new URL(src); return url.origin + url.pathname; };
try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const origin = `http://site-reviewed-images.test:${server.address().port}`;
    const pins = await pinOrigins([origin], async () => [{ address: '127.0.0.1', family: 4 }]);
    browser = await chromium.launch({ headless: true, args: [`--host-resolver-rules=${resolverRules(pins)}`] });
    const observed = { async newContext(options) {
        const context = await browser.newContext(options);
        const route = context.route.bind(context);
        context.route = (pattern, handler) => route(pattern, request => {
            if (new URL(request.request().url()).origin !== origin) offOrigin.push(scrub(request.request().url()));
            return handler(request);
        });
        const newPage = context.newPage.bind(context);
        context.newPage = async () => {
            const page = await newPage();
            const fontResponses = [];
            page.on('response', response => {
                const src = new URL(response.url()).pathname;
                if (fontFiles[src] && response.status() === 200) fontResponses.push(response.body().then(bytes => ({src,sha256:createHash('sha256').update(bytes).digest('hex'),bytes:bytes.length})));
            });
            page.on('pageerror', error => errors.push(error.message));
            page.on('console', message => { if (message.type() === 'error') errors.push(message.text()); });
            const screenshot = page.screenshot.bind(page);
            page.screenshot = async options => {
                try {
                const facts = await page.evaluate(async () => {
                    const images = [...document.querySelectorAll('[data-cms] > img[src]')];
                    await Promise.all(images.map(image => image.decode()));
                    const rect = id => {
                        const box = document.querySelector(`[data-cms="${id}"]`)?.getBoundingClientRect();
                        return box && { left: box.left, right: box.right, top: box.top, bottom: box.bottom, height: box.height, width: box.width };
                    };
                    const titleStyle = getComputedStyle(document.querySelector('[data-cms="title"]') ?? document.body);
                    let narrowTitleLines = null;
                    const title = document.querySelector('[data-cms="title"]');
                    if (innerWidth === 1280 && title) {
                        const probe = title.cloneNode(true);
                        probe.setAttribute('aria-hidden', 'true');
                        Object.assign(probe.style, { position: 'fixed', opacity: '0', pointerEvents: 'none',
                            width: `${title.getBoundingClientRect().width * 0.9}px`, maxWidth: 'none', height: 'auto', margin: '0' });
                        title.parentElement.append(probe);
                        narrowTitleLines = probe.getBoundingClientRect().height / parseFloat(getComputedStyle(probe).lineHeight);
                        probe.remove();
                    }
                    const visibleText = [...document.querySelectorAll('[data-cms], [data-cms] > *')].filter(element =>
                        element.getBoundingClientRect().height > 0 && [...element.childNodes].some(child => child.nodeType === Node.TEXT_NODE && child.textContent.trim()));
                    return { width: innerWidth, scrollWidth: document.documentElement.scrollWidth,
                        hero: { title: rect('title'), copy: rect('hero-copy'), stage: rect('hero-stage'),
                            actions: rect('hero-actions'), primary: rect('cta'), secondary: rect('cta2'), titleLineHeight: parseFloat(titleStyle.lineHeight),
                            fontFamily: titleStyle.fontFamily, fontSize: titleStyle.fontSize, fontWeight: titleStyle.fontWeight,
                            letterSpacing: titleStyle.letterSpacing, narrowTitleLines },
                        minTextSize: Math.min(...visibleText.map(element => parseFloat(getComputedStyle(element).fontSize))),
                        signupLinks: [...document.querySelectorAll('a[href="https://app.example.com/signup"]')].map(link => ({
                            label: link.textContent.trim(), width: link.getBoundingClientRect().width, height: link.getBoundingClientRect().height,
                            textLines: (() => { const range = document.createRange(); range.selectNodeContents(link);
                                return new Set([...range.getClientRects()].filter(box => box.height > 0).map(box => Math.round(box.top))).size; })() })),
                        footerLinks: [...document.querySelectorAll('[data-cms="footer-nav"] a')].map(link => ({
                            label: link.textContent.trim(), href: link.getAttribute('href'),
                            validAnchor: !link.getAttribute('href').startsWith('#') || document.querySelector(link.getAttribute('href')) !== null,
                            height: link.getBoundingClientRect().height })),
                        primaryCtaBottom: document.querySelector('[data-cms="cta"]')?.getBoundingClientRect().bottom,
                        headerTrialVisible: (document.querySelector('[data-cms="nav-trial"]')?.getBoundingClientRect().height ?? 0) > 0,
                        featurePanels: ['f1-marker', 'f2-marker', 'f3-marker'].map(id => {
                            const rect = document.querySelector(`[data-cms="${id}"]`)?.getBoundingClientRect();
                            return { id, height: rect?.height };
                        }),
                        featureCrops: ['f1', 'f2', 'f3'].map(id => ({ id, frame: rect(`${id}-marker`), window: rect(`${id}-window`), image: rect(`${id}-photo`) })),
                        featureTitleTops: ['f1-h', 'f2-h', 'f3-h'].map(id => document.querySelector(`[data-cms="${id}"]`)?.getBoundingClientRect().top),
                        headings: [...document.querySelectorAll('h1,h2,h3,h4,h5,h6')].map(heading => ({
                            node: heading.closest('[data-cms]')?.getAttribute('data-cms'), level: Number(heading.tagName.slice(1)), text: heading.textContent.trim() })),
                        images: images.map(image => ({ id: image.parentElement.getAttribute('data-cms'), src: image.currentSrc,
                            naturalWidth: image.naturalWidth, naturalHeight: image.naturalHeight, loading: image.loading, alt: image.alt })) };
                });
                if (version === 3) {
                    facts.fontResponses = await Promise.all(fontResponses);
                    for (const font of facts.fontResponses) assert.equal(font.sha256,fontFiles[font.src].sha256);
                    facts.loadedFonts = await page.evaluate(()=>[...document.fonts].map(face=>({family:face.family,weight:face.weight,style:face.style,status:face.status})));
                    if (active === 'premium') {
                        const cdp=await context.newCDPSession(page);await cdp.send('DOM.enable');await cdp.send('CSS.enable');
                        const {root:dom}=await cdp.send('DOM.getDocument');facts.fontGlyphs={};
                        for (const id of ['title','quote']) {
                            const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:dom.nodeId,selector:`[data-cms="${id}"]`});
                            const {fonts}=await cdp.send('CSS.getPlatformFontsForNode',{nodeId});
                            assert.ok(fonts.length&&fonts.every(font=>font.isCustomFont&&font.glyphCount>0),`${id}: real custom web-font glyphs`);facts.fontGlyphs[id]=fonts;
                        }
                        await cdp.detach();
                    }
                }
                assert.equal(facts.images.length, fixture.imageCount);
                if (active !== 'plain') {
                    assert.equal(facts.headings.find(heading => heading.node === 'features-h').level, active === 'broken-hierarchy' ? 1 : 2);
                    assert.equal(facts.headings.find(heading => heading.node === 'f1-h').level, active === 'broken-hierarchy' ? 4 : 3);
                }
                if (active === 'mobile-overflow' && facts.width === 375) assert.ok(facts.scrollWidth > facts.width);
                else assert.equal(facts.scrollWidth, facts.width, `${active}/${facts.width}: unexpected overflow`);
                assert.equal(facts.images.filter(image => image.alt === '').length, active === 'missing-alt' ? 1 : 0);
                if (refined && active !== 'plain' && facts.width === 375) {
                    assert.ok(facts.primaryCtaBottom > 0 && facts.primaryCtaBottom <= 900, 'Primary CTA must be visible above the phone fold');
                }
                if (refined && active !== 'plain') {
                    assert.equal(facts.headerTrialVisible, version === 3 || facts.width >= 768, 'Header trial CTA at the intended widths');
                    if (facts.width === 1280) {
                        const heights = facts.featurePanels.map(panel => panel.height);
                        assert.ok(Math.max(...heights) - Math.min(...heights) <= 1, 'Feature panel heights must align');
                        assert.ok(Math.max(...facts.featureTitleTops) - Math.min(...facts.featureTitleTops) <= 1, `Feature titles must align: ${facts.featureTitleTops}`);
                    }
                }
                if (version === 3 && active === 'premium') {
                    assert.ok(facts.minTextSize >= 14, `Visible text is at least 14px: ${facts.minTextSize}`);
                    assert.equal(new Set(facts.signupLinks.map(link => link.label)).size, facts.signupLinks.length, 'Signup actions have distinct native accessible names');
                    assert.ok(facts.signupLinks.every(link => link.width >= 44 && link.height >= 44), 'Signup actions have 44px targets');
                    assert.deepEqual(facts.footerLinks.map(link => link.href), ['#features', '#pricing', 'https://app.example.com/signup']);
                    assert.ok(facts.footerLinks.every(link => link.validAnchor && link.height >= 44), 'Footer links resolve and have 44px targets');
                    assert.ok(facts.hero.actions.top - facts.hero.title.bottom >= 24, 'Hero actions have clear separation from the headline');
                    if (facts.width >= 768) assert.ok(Math.abs((facts.hero.primary.top+facts.hero.primary.bottom)/2-(facts.hero.secondary.top+facts.hero.secondary.bottom)/2)<=1, 'Hero CTA row actions share a vertical centre');
                    if (facts.width === 1280) {
                        const lines = facts.hero.title.height / facts.hero.titleLineHeight;
                        const geometry = JSON.stringify({ ...facts.hero, actualTitleLines: lines });
                        assert.ok(lines >= 2.9 && lines <= 3.1, `Desktop headline uses three lines: ${lines}; geometry=${geometry}`);
                        assert.ok(facts.hero.narrowTitleLines <= 3.1, `Desktop headline retains 10% measure margin on this host font: ${facts.hero.narrowTitleLines}; geometry=${geometry}`);
                        assert.ok(Math.abs(facts.hero.copy.height - facts.hero.stage.height) <= 1, 'Desktop hero blocks share a height');
                    }
                }
                for (const image of facts.images) {
                    assert.equal(image.loading, 'eager');
                    assert.ok(image.naturalWidth > 0 && image.naturalHeight > 0);
                    image.src = scrub(image.src);
                }
                screenshots.push({ case: active, ...facts });
                return screenshot(options);
                } catch (error) {
                    error.code ??= 'reviewed_images_check_failed';
                    throw error;
                }
            };
            return page;
        };
        return context;
    } };
    for (const [name, page] of Object.entries(fixture.cases)) {
        active = name;
        const { captures: results } = await capture(observed, [origin], readCaptureRequest({ url: `${origin}/`, widths: [375, 768, 1280], viewport_height: 900,
            full_page: true, clip: false, wait_for_ready_attribute: true, measure: true, require_images: true, require_fonts: page.fonts?.required ?? [], timeout_ms: 30000 }));
        for (const result of results) {
            const expected = page.selections.find(row => row.viewportWidth === result.width);
            assert.equal(result.facts.images_total, fixture.imageCount);
            if (page.fonts?.required.length) {assert.equal(result.facts.fonts_measured,true);assert.ok(result.facts.rendered_fonts.some(font=>font.custom&&font.glyph_count>0));}
            assert.equal(result.facts.images.length, fixture.imageCount);
            assert.deepEqual(result.facts.images.map(image => filename(image.src)).sort(), expected.images.map(image => image.file).sort(), `${name}/${result.width}: actual SDK variant selection`);
            const observedShot = screenshots.find(row => row.case === name && row.width === result.width);
            assert.deepEqual(observedShot.images.map(image => filename(image.src)).sort(), expected.images.map(image => image.file).sort());
            await writeFile(`${output}${name}-${result.width}.png`, Buffer.from(result.png, 'base64'));
            const record = { ...result, case: name, png_file: `${name}-${result.width}.png`,
                facts: { ...result.facts, images: result.facts.images.map(image => ({ ...image, src: scrub(image.src) })) } };
            delete record.png;
            captureRecords.push(record);
            evidence.push({ case: name, width: result.width, capturedWidth: result.captured_width, capturedHeight: result.captured_height,
                manifestHash: page.manifestHash, computed: expected, measured: result.facts.images.map(image => ({ ...image, src: scrub(image.src) })) });
        }
    }
    if (version === 3) {
        const defects = [];
        for (const shot of screenshots.filter(row => row.case === 'premium')) {
            for (const crop of shot.featureCrops) {
                if (!['left', 'right', 'top', 'bottom'].every(edge => Math.abs(crop.frame[edge] - crop.window[edge]) <= 1)
                    || crop.image.left > crop.window.left + 1 || crop.image.right < crop.window.right - 1
                    || crop.image.top > crop.window.top + 1 || crop.image.bottom < crop.window.bottom - 1) {
                    defects.push(`${shot.width}/${crop.id}: image must cover the entire shared frame without margins`);
                }
            }
            if (shot.width === 768 && !shot.signupLinks.filter(link => /with (Solo|Studio)$/.test(link.label)).every(link => link.textLines === 1)) {
                defects.push('768: both plan CTA labels must stay on one line');
            }
        }
        assert.deepEqual(defects, [], 'Feature cover crops and tablet plan actions');
    }
    assert.deepEqual(errors, []); assert.deepEqual(offOrigin, []);
    assert.ok(requests.every(request => request.method === 'GET'));
    await writeFile(`${output}capture-records.json`, JSON.stringify(captureRecords, null, 2));
    const review = spawnSync('php', [path('review-site-images.php'), ...(refined ? [`v${version}`] : [])], { cwd: path('../../'), encoding: 'utf8', maxBuffer: 1024 * 1024 });
    assert.equal(review.status, 0, review.stderr || review.error?.message || review.stdout);
    const reviewerInputs = JSON.parse(await readFile(`${output}reviewer-inputs.json`, 'utf8'));
    const distinction = assertDistinctReviewerInputs(reviewerInputs);
    await writeFile(`${output}hierarchy-comparison.json`, JSON.stringify({
        reviewerField: 'CODE-DERIVED FACTS.page_checks, in SiteReview::prompt sent by HarnessSiteModels::review',
        premium: reviewerInputs.premium.facts.page_checks,
        brokenHierarchy: reviewerInputs['broken-hierarchy'].facts.page_checks,
        renderedDomOutline: {
            premium: screenshots.find(row => row.case === 'premium' && row.width === 375).headings,
            brokenHierarchy: screenshots.find(row => row.case === 'broken-hierarchy' && row.width === 375).headings,
        },
        pixelHashesEqual: JSON.stringify(reviewerInputs.premium.imageSha256) === JSON.stringify(reviewerInputs['broken-hierarchy'].imageSha256),
        oracle: { low: 'accessibility', lessThan: 80, check: 'h1_count', scoreBelowPremium: true }, distinction,
    }, null, 2));
    await writeFile(`${output}evidence.json`, JSON.stringify({ status: 'PASS', chromium: browser.version(), platform: process.platform, captures: evidence, screenshots, errors, offOrigin, requests,
        reviewerInputs, distinction,
        note: 'Actual approved artwork, Laravel inert responses and signed file responses, released PHP/React exact markup and SDK decode/measure. Technical evidence only; visual approval/calibration remain separate.' }, null, 2));
    console.log(JSON.stringify({ status: 'PASS', cases: Object.keys(fixture.cases), captures: evidence.length, errors: errors.length, offOrigin: offOrigin.length, output }));
} finally {
    if (browser) await browser.close();
    server.closeAllConnections();
    await new Promise(resolve => server.close(resolve));
}
