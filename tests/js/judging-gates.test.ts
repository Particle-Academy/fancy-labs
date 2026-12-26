import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    clsFromShifts,
    decodeEntities,
    duplicateIds,
    median,
    normaliseLandmark,
    parseDiff,
    routeSlug,
    samePath,
    seoFromHtml,
    sitemapLocs,
    startTagCounts,
    // @ts-expect-error -- plain ESM module, no types
} from '../../lanes/node/judging/gates-lib.mjs';

test('median of three runs, ignoring missing measurements', () => {
    assert.equal(median([0.3, 0.01, 0.05]), 0.05);
    assert.equal(median([0.1, 0.2]), 0.15000000000000002);
    assert.equal(median([null, 2, undefined]), 2);
    assert.equal(median([]), null);
});

test('CLS is the largest session window, not the sum of every shift', () => {
    const shifts = [
        { value: 0.05, startTime: 100, hadRecentInput: false },
        { value: 0.04, startTime: 600, hadRecentInput: false },
        // a 2 s gap: a new window
        { value: 0.02, startTime: 2600, hadRecentInput: false },
        // shifts right after input are excluded
        { value: 0.5, startTime: 2700, hadRecentInput: true },
    ];
    assert.equal(clsFromShifts(shifts), 0.09);
    // A window closes at 5 s even without a gap.
    const steady = Array.from({ length: 12 }, (_, i) => ({ value: 0.01, startTime: i * 900, hadRecentInput: false }));
    assert.equal(clsFromShifts(steady), 0.06);
    assert.equal(clsFromShifts([]), 0);
});

test('start tags are counted outside comments and raw-text elements', () => {
    const html = '<!doctype html><html><head><title>a <b> title</title><script>const x = "<div>";</script></head>'
        + '<body><!-- <p>hidden</p> --><p>one</p><p>two <a href="/">x</a></p><my-el></my-el></body></html>';
    assert.deepEqual(startTagCounts(html), { title: 1, script: 1, p: 2, a: 1, 'my-el': 1 });
});

test('a parser repair shows as a tag-count difference; implied and custom elements do not', () => {
    // "<p><div></div></p>" parses as <p></p><div></div><p></p>: the browser built an extra <p>.
    assert.deepEqual(parseDiff({ p: 1, div: 1, 'x-y': 1 }, { p: 2, div: 1, tbody: 1 }), [{ tag: 'p', raw: 1, parsed: 2 }]);
    assert.deepEqual(parseDiff({ p: 1 }, { p: 1 }), []);
});

test('duplicate ids', () => {
    assert.deepEqual(duplicateIds(['a', 'b', 'a', 'c', 'a']), [{ id: 'a', count: 3 }]);
    assert.deepEqual(duplicateIds(['a', 'b']), []);
});

test('SEO facts come from the first byte, with entities decoded', () => {
    const html = `<!DOCTYPE html><html lang="en"><head><title>Pricing &amp; plans</title>
        <meta name="description" content="Solo $9/month">
        <meta name="robots" content="index, follow">
        <link rel="canonical" href="http://127.0.0.1:9/pricing"></head>
        <body><nav><a href="/">Home</a></nav><h1 class="x">Pricing <span>now</span></h1><script>"<h1>no</h1>"</script></body></html>`;
    const seo = seoFromHtml(html);
    assert.equal(seo.title, 'Pricing & plans');
    assert.equal(seo.description, 'Solo $9/month');
    assert.equal(seo.lang, 'en');
    assert.equal(seo.canonical, 'http://127.0.0.1:9/pricing');
    assert.equal(seo.noindex, false);
    assert.equal(seo.h1Count, 1);
    assert.deepEqual(seo.h1, ['Pricing now']);
    assert.equal(seo.hasNav, true);
    assert.equal(seoFromHtml('<html><head><meta name="robots" content="noindex"></head><body></body></html>').noindex, true);
    assert.equal(seoFromHtml('<html><head></head><body></body></html>').title, null);
    // Two titles in the first byte (measured on the kit host 2026-11-12): a reader
    // without JavaScript takes the FIRST; every title is reported.
    const two = seoFromHtml('<html><head><title inertia>Fancy</title><title data-inertia="">Pricing</title></head><body></body></html>');
    assert.equal(two.title, 'Fancy');
    assert.deepEqual(two.titles, ['Fancy', 'Pricing']);
});

test('landmarks compare by structure: per-page text and current-link state are ignored, hrefs are not', () => {
    const home = '<nav class="n"><a href="/" aria-current="page" class="active">Home</a><a href="/pricing">Pricing</a></nav>';
    const pricing = '<nav class="n"><a href="/" class="">Home</a><a href="/pricing" aria-current="page">Pricing</a></nav>';
    const broken = '<nav class="n"><a href="/">Home</a><a href="/pricng">Pricing</a></nav>';
    assert.equal(normaliseLandmark(home), normaliseLandmark(pricing));
    assert.notEqual(normaliseLandmark(home), normaliseLandmark(broken));
    assert.equal(normaliseLandmark(home), '<nav><a href="/"></a><a href="/pricing"></a></nav>');
});

test('sitemap locations and same-origin paths', () => {
    assert.deepEqual(sitemapLocs('<urlset><url><loc> http://h/a </loc></url><url><loc>http://h/b?x=1&amp;y=2</loc></url></urlset>'), ['http://h/a', 'http://h/b?x=1&y=2']);
    assert.equal(samePath('/pricing#faq', 'http://127.0.0.1:5'), '/pricing');
    assert.equal(samePath('https://example.com/x', 'http://127.0.0.1:5'), null);
    assert.equal(routeSlug('/'), 'home');
    assert.equal(routeSlug('/posts/winter-layering'), 'posts_winter_layering');
});

test('entities are decoded once, and a script closed with a space is still a script', () => {
    assert.equal(decodeEntities('&amp;lt;b&amp;gt; &amp;amp; &lt;i&gt;'), '&lt;b&gt; &amp; <i>');
    const seo = seoFromHtml('<html><head><title>a</title></head><body><h1>Real</h1><script>"<h1>no</h1>"</script ><style>/*<h1>no</h1>*/</style\n></body></html>');
    assert.deepEqual(seo.h1, ['Real']);
});
