import assert from 'node:assert/strict';
import { mkdir, writeFile } from 'node:fs/promises';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { createElement } from 'react';
import { renderToStaticMarkup } from 'react-dom/server';
import { CmsPage, cmsStyleText, emitDocCss } from '@particle-academy/fancy-cms-ui';
import { loadIcons } from '@particle-academy/fancy-cms-ui/icons';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';

const path = (relative) => fileURLToPath(new URL(relative, import.meta.url));
const label = process.argv[2] ?? 'current';
assert.match(label, /^[a-z0-9-]+$/);
const output = path(`../../storage/framework/testing/site-reference/${label}/`);
await mkdir(output, { recursive: true });
const rendered = spawnSync('php', [path('render-reference.php')], { cwd: path('../../'), encoding: 'utf8', maxBuffer: 16 * 1024 * 1024 });
assert.equal(rendered.status, 0, rendered.stderr || rendered.error?.message || rendered.stdout);
const cases = JSON.parse(rendered.stdout);
// Exact existing SiteRenderController baseline; no reference-only CSS or assets.
const baseline = 'html,body{margin:0;padding:0}body{font-family:var(--cms-font-body,system-ui,sans-serif);color:var(--cms-color-ink,#0f172a);background:var(--cms-color-surface,#fff)}';
const html = (body, css = '') => `<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><style>${baseline}\n${css}</style></head><body>${body}</body></html>`;
const errors = [], metrics = [];
const check = (message, run) => { try { run(); } catch (error) { errors.push(`${message}: ${error.message}`); } };
const iconSets = {};
for (const [name, fixture] of Object.entries(cases)) {
    iconSets[name] = await loadIcons(Object.values(fixture.doc.nodes).filter((node) => node.type === 'icon').map((node) => node.props.name));
    check(`${name} PHP/JS stylesheet parity`, () => assert.equal(fixture.rendered.css, emitDocCss(fixture.doc)));
    check(`${name} PHP/React exact markup parity`, () => assert.equal(fixture.rendered.html, renderToStaticMarkup(createElement(CmsPage, { doc: fixture.doc, icons: iconSets[name], includeStyles: false }))));
}
const sources = {
    php: html(cases.premium.rendered.html, cases.premium.rendered.css),
    // fancy-cms-ui 0.14 no longer writes a <style> into server-rendered markup:
    // a server-rendering host puts the stylesheet in its head, as here.
    react: html(renderToStaticMarkup(createElement(CmsPage, { doc: cases.premium.doc, icons: iconSets.premium, includeStyles: false })), cmsStyleText(cases.premium.doc)),
};
const browser = await chromium.launch({ headless: true });
try {
    for (const [renderer, markup] of Object.entries(sources)) {
        await writeFile(`${output}${renderer}.html`, markup);
        for (const width of [375, 768, 1280]) {
            const page = await browser.newPage({ viewport: { width, height: 900 }, deviceScaleFactor: 1, reducedMotion: 'reduce' });
            const consoleErrors = [];
            page.on('pageerror', (error) => consoleErrors.push(error.message));
            page.on('console', (message) => { if (message.type() === 'error') consoleErrors.push(message.text()); });
            await page.route('**/*', (route) => route.abort());
            await page.setContent(markup);
            await page.evaluate(() => document.fonts.ready);
            const measured = await page.evaluate(() => {
                const rect = (id) => {
                    const element = document.querySelector(`[data-cms="${id}"]`);
                    if (!element) return null;
                    const { x, y, width, height, bottom } = element.getBoundingClientRect();
                    return { x, y, width, height, bottom };
                };
                const lastLineBottom = (id) => {
                    const node = document.querySelector(`[data-cms="${id}"]`)?.firstChild;
                    if (!node?.textContent) return null;
                    const range = document.createRange();
                    range.setStart(node, node.textContent.length - 1);
                    range.setEnd(node, node.textContent.length);
                    return range.getBoundingClientRect().bottom;
                };
                return { scrollWidth: document.documentElement.scrollWidth, viewport: innerWidth,
                    artwork: rect('hero-visual'),
                    artworkHidden: document.querySelector('[data-cms="hero-visual"]')?.getAttribute('aria-hidden') === 'true',
                    artworkVisible: Boolean(document.querySelector('[data-cms="hero-visual"]') && getComputedStyle(document.querySelector('[data-cms="hero-visual"]')).display !== 'none'),
                    artworkGlyphs: document.querySelector('[data-cms="hero-visual"]')?.querySelectorAll('svg').length ?? 0,
                    artworkPieces: [...(document.querySelector('[data-cms="hero-visual"]')?.querySelectorAll('[data-cms]') ?? [])].map((element) => rect(element.dataset.cms)),
                    visibleGlyphs: [...document.querySelectorAll('svg')].filter((element) => { const box = element.getBoundingClientRect(); return box.width > 0 && box.height > 0; }).length,
                    supportingGlyphs: ['f1-marker', 'f2-marker', 'f3-marker', 'quote-icon'].map((id) => ({ id,
                        svg: document.querySelector(`[data-cms="${id}"] svg`) !== null,
                        decorative: document.querySelector(`[data-cms="${id}"]`)?.getAttribute('aria-hidden') === 'true' })),
                    hero: rect('hero-c'), features: rect('features-c'), brand: rect('brand'), primary: rect('cta'),
                    secondary: rect('cta2'), heroCopy: rect('hero-copy'),
                    headerTrial: rect('nav-trial'), heading: document.querySelector('h1')?.textContent,
                    headerPricing: rect('nav-pricing'), title: rect('title'),
                    proofBaselines: ['proof-count', 'quote'].map(lastLineBottom),
                    quoteSize: parseFloat(getComputedStyle(document.querySelector('[data-cms="quote"]')).fontSize),
                    quoteText: document.querySelector('[data-cms="quote"]')?.textContent,
                    quote: rect('quote'), quoteIcon: rect('quote-icon'), byline: rect('quote-byline'),
                    proofGroups: ['proof-stat', 'proof-quote'].map(rect),
                    statSize: parseFloat(getComputedStyle(document.querySelector('[data-cms="proof-count"]')).fontSize),
                    featureTiles: ['f1-marker', 'f2-marker', 'f3-marker'].map(rect),
                    footerItems: ['footer-t', 'footer-note', 'footer-link'].map(rect),
                    prices: ['solo', 'studio'].map((id) => ({
                        text: document.querySelector(`[data-cms="${id}-rate"]`)?.textContent,
                        amount: rect(`${id}-price`), period: rect(`${id}-period`), list: rect(`${id}-list`),
                        amountSize: parseFloat(getComputedStyle(document.querySelector(`[data-cms="${id}-price"]`)).fontSize),
                        periodSize: document.querySelector(`[data-cms="${id}-period"]`) ? parseFloat(getComputedStyle(document.querySelector(`[data-cms="${id}-period"]`)).fontSize) : null,
                    })),
                    bylineSize: parseFloat(getComputedStyle(document.querySelector('[data-cms="quote-byline"]')).fontSize),
                    planIndents: ['solo', 'studio'].map((id) => rect(`${id}-h`).x - rect(id).x),
                    footerNote: document.querySelector('[data-cms="footer-note"]')?.textContent,
                    secondarySizes: ['trial-note', 'footer-t', 'footer-link'].map((id) => parseFloat(getComputedStyle(document.querySelector(`[data-cms="${id}"]`)).fontSize)),
                    cards: ['f1', 'f2', 'f3'].map(rect), plans: ['solo', 'studio'].map(rect),
                    planCtas: ['solo-cta', 'studio-cta'].map(rect), pricingAnchor: Boolean(document.getElementById('pricing')),
                    text: document.body.innerText.replace(/\s+/g, ' ').trim() };
            });
            metrics.push({ renderer, width, ...measured });
            await page.screenshot({ path: `${output}${renderer}-${width}.png`, fullPage: true, animations: 'disabled' });
            const at = `${renderer}/${width}`;
            check(`${at} no overflow`, () => assert.ok(measured.scrollWidth <= width));
            check(`${at} native feature and quote glyphs`, () => assert.ok(measured.supportingGlyphs.every((glyph) => glyph.svg && glyph.decorative)));
            check(`${at} artwork hidden from assistive technology`, () => assert.equal(measured.artworkHidden, true));
            check(`${at} complete three-glyph native composition`, () => assert.equal(measured.artworkGlyphs, 3));
            check(`${at} responsive artwork visibility`, () => assert.equal(measured.artworkVisible, width >= 768));
            check(`${at} selected icons render`, () => assert.equal(measured.visibleGlyphs, width >= 768 ? 7 : 4));
            if (width >= 768) {
                check(`${at} artwork fits its native frame`, () => assert.ok(measured.artworkPieces.every((piece) => piece.x >= measured.artwork.x - 1 && piece.y >= measured.artwork.y - 1 && piece.x + piece.width <= measured.artwork.x + measured.artwork.width + 1 && piece.bottom <= measured.artwork.bottom + 1)));
            }
            check(`${at} primary CTA target`, () => assert.ok(measured.primary.height >= 44));
            check(`${at} prominent hero CTA`, () => assert.ok(measured.primary.height >= 56 && measured.primary.width >= measured.secondary.width));
            check(`${at} substantial feature icon tiles`, () => assert.ok(measured.featureTiles.every((tile) => tile.width >= 64 && tile.height >= 64)));
            check(`${at} header trial CTA target`, () => assert.ok(measured.headerTrial.height >= 44 && measured.headerTrial.x >= 0 && measured.headerTrial.x + measured.headerTrial.width <= width));
            check(`${at} header pricing tap target`, () => assert.ok(measured.headerPricing.height >= 44 && measured.headerPricing.width >= 44));
            check(`${at} hero CTA breathing room`, () => assert.ok(measured.primary.y - measured.title.bottom >= (width < 768 ? 40 : 48) - 0.1));
            check(`${at} quote hierarchy`, () => assert.ok(measured.quoteSize >= 28 && measured.quoteSize < measured.statSize && measured.bylineSize >= 20));
            check(`${at} attribution belongs directly under quote`, () => assert.ok(Math.abs(measured.byline.x - measured.quote.x) < 1 && measured.byline.y >= measured.quote.bottom && measured.byline.y - measured.quote.bottom <= 20));
            check(`${at} quote icon remains attached`, () => assert.ok(Math.abs(measured.quoteIcon.x - measured.quote.x) < 1 && measured.quote.y - measured.quoteIcon.bottom <= 13));
            check(`${at} one quotation treatment with exact brief words`, () => assert.equal(measured.quoteText, 'I stopped dreading April.'));
            check(`${at} factual footer trial note`, () => assert.equal(measured.footerNote, '30-day free trial. No card required to start.'));
            check(`${at} brief positioning is the headline`, () => assert.equal(measured.heading, 'Invoices, expenses and taxes in one place, without an accountant.'));
            check(`${at} readable secondary text`, () => assert.ok(measured.secondarySizes.every((size) => size >= 16)));
            check(`${at} exact monthly prices`, () => assert.deepEqual(measured.prices.map((price) => price.text), ['$9/month', '$24/month']));
            for (const price of ['$9/month', '$24/month']) check(`${at} ${price} visibly stated once`, () => assert.equal(measured.text.replace(/(\$\d+)\s+\/month/g, '$1/month').split(price).length - 1, 1));
            check(`${at} monthly unit is visible, secondary and adjacent`, () => assert.ok(measured.prices.every((price) => price.amount.width > 0 && price.amount.height > 0 && price.period.width > 0 && price.period.height > 0 && price.periodSize >= 16 && price.periodSize <= price.amountSize / 2 && price.period.x >= price.amount.x + price.amount.width && price.period.x - price.amount.x - price.amount.width <= 9)));
            check(`${at} compact Solo CTA spacing`, () => assert.ok(measured.planCtas[0].y - measured.prices[0].list.bottom <= 56));
            check(`${at} pricing anchor`, () => assert.ok(measured.pricingAnchor));
            check(`${at} console`, () => assert.deepEqual(consoleErrors, []));
            for (const fact of ['Invoices, expenses and taxes in one place, without an accountant.',
                'Send an invoice in under a minute.', 'Snap a receipt and it is categorised for you.',
                'A running estimate of the tax you will owe this quarter.',
                '1 user', 'Unlimited invoices', 'Up to 5 users', 'Team expenses', 'Priority support',
                '30-day free trial', 'No card required', '12,000 freelancers', 'I stopped dreading April.', 'Maya Okafor, illustrator']) {
                check(`${at} visible brief fact: ${fact}`, () => assert.ok(measured.text.includes(fact)));
            }
            check(`${at} one h1`, () => assert.equal(markup.match(/<h1\b/g)?.length, 1));
            check(`${at} CTA href`, () => assert.match(markup, /href="https:\/\/app\.example\.com\/signup"/));
            if (width === 375) {
                check(`${at} CTA above fold`, () => assert.ok(measured.primary.bottom <= 900));
                check(`${at} compact plan inset`, () => assert.ok(measured.planIndents.every((inset) => inset <= 25)));
            }
            if (width >= 768) {
                check(`${at} proof groups center vertically`, () => assert.ok(Math.abs(measured.proofGroups[0].y + measured.proofGroups[0].height / 2 - measured.proofGroups[1].y - measured.proofGroups[1].height / 2) < 1));
                check(`${at} features have no orphan`, () => assert.ok(Math.max(...measured.cards.map((r) => r.y)) - Math.min(...measured.cards.map((r) => r.y)) < 1));
                check(`${at} pricing CTAs align`, () => assert.ok(Math.abs(measured.planCtas[0].y - measured.planCtas[1].y) < 1));
                check(`${at} plan cards equal height`, () => assert.ok(Math.abs(measured.plans[0].height - measured.plans[1].height) < 1));
            }
            if (width === 768) {
                check(`${at} tablet hero artwork follows copy`, () => assert.ok(measured.artwork.y >= measured.heroCopy.bottom && measured.artwork.x >= measured.hero.x && measured.artwork.x + measured.artwork.width <= measured.hero.x + measured.hero.width));
                check(`${at} deliberate tablet footer stack`, () => assert.ok(measured.footerItems.every((item) => Math.abs(item.x - measured.footerItems[0].x) < 1) && measured.footerItems[1].y >= measured.footerItems[0].bottom && measured.footerItems[2].y >= measured.footerItems[1].bottom));
            }
            if (width === 1280) {
                check(`${at} hero content shares section axis`, () => assert.ok(Math.abs(measured.hero.x - measured.features.x) < 1));
                check(`${at} wordmark shares section axis`, () => assert.ok(Math.abs(measured.brand.x - measured.features.x) < 1));
            }
            await page.locator('[data-cms="cta2"]').click();
            try {
                await page.waitForFunction(() => document.getElementById('pricing')?.getBoundingClientRect().top < innerHeight && scrollY > 0, null, { timeout: 2500 });
            } catch {
                errors.push(`${at} pricing link did not scroll to its section.`);
            }
            await page.close();
        }
    }
    for (const width of [375, 768, 1280]) {
        const php = metrics.find((row) => row.renderer === 'php' && row.width === width);
        const react = metrics.find((row) => row.renderer === 'react' && row.width === width);
        for (const key of ['hero', 'features', 'primary', 'headerTrial', 'headerPricing', 'proofBaselines', 'cards', 'plans', 'planCtas']) {
            check(`${width} PHP/React ${key} parity`, () => assert.deepEqual(php[key], react[key]));
        }
    }
    const overflowWidths = [];
    for (const renderer of ['php', 'react']) {
        const page = await browser.newPage({ viewport: { width: 375, height: 900 } });
        const fixture = cases['mobile-overflow'];
        const markup = renderer === 'php' ? html(fixture.rendered.html, fixture.rendered.css)
            : html(renderToStaticMarkup(createElement(CmsPage, { doc: fixture.doc, icons: iconSets['mobile-overflow'], includeStyles: false })), cmsStyleText(fixture.doc));
        await page.setContent(markup);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth);
        overflowWidths.push(overflow);
        check(`${renderer} single-defect overflow measured`, () => assert.ok(overflow > 375));
        await page.close();
    }
    check('overflow specimen PHP/React parity', () => assert.equal(overflowWidths[0], overflowWidths[1]));
} finally {
    await browser.close();
}
await writeFile(`${output}metrics.json`, JSON.stringify({ errors, metrics }, null, 2));
console.log(JSON.stringify({ output, checksFailed: errors.length, errors }, null, 2));
assert.deepEqual(errors, [], 'Reference browser regressions failed. See metrics.json and captures.');
