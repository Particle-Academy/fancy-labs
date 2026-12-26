import assert from 'node:assert/strict';
import test from 'node:test';
import { savedSiteHref } from '../../resources/js/lab/savedSite.ts';

const base = '/sites/saved/42/view';

test('a site route becomes that page of the saved site', () => {
    assert.equal(savedSiteHref(base, '/'), base);
    assert.equal(savedSiteHref(base, '/about'), `${base}/about`);
    assert.equal(savedSiteHref(base, '/about/'), `${base}/about`);
    assert.equal(savedSiteHref(base, '/pricing#plans'), `${base}/pricing#plans`);
    assert.equal(savedSiteHref(base, '/#top'), `${base}#top`);
    assert.equal(savedSiteHref(base, '/search?q=a'), `${base}/search?q=a`);
});

test('anchors, external and protocol-relative links are left alone', () => {
    for (const href of ['#features', 'https://example.com/', '//example.com/x', 'mailto:hello@example.com', 'about']) {
        assert.equal(savedSiteHref(base, href), null, href);
    }
});
