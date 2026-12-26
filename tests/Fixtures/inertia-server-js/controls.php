<?php

declare(strict_types=1);

/*
 * One defect at a time, planted in a COPY of the installed candidate's built
 * code, and every check that must fail for it. broken-<name>.json beside this
 * file is what the real host and the real browser client then showed; recapture
 * with tests/Support/inertia-server-js-controls.php.
 *
 * name => [file in dist/, code to replace, replacement, checks that must fail]
 */
return [
    // ---- the props only this package has
    'optional' => ['index.js', 'var optional = (value) => new Prop({ value, skipFirst: true });', 'var optional = (value) => new Prop({ value });',
        ['props-first', 'optional']],
    'always' => ['index.js', '!(isProp(prop) && prop.state.always) && ', '',
        ['optional', 'always', 'defer', 'merge', 'deep-merge']],
    'defer-group' => ['index.js', 'deferGroup: options.group ?? "default"', 'deferGroup: "default"',
        ['props-first', 'defer']],
    'defer-computed' => ['index.js', 'if (deferGroup !== void 0 && !loaded) notes.deferred.push([deferGroup, path]);',
        'if (deferGroup !== void 0 && !loaded) { notes.deferred.push([deferGroup, path]); prop.state.value(); }',
        ['props-first']],
    'merge' => ['index.js', 'else if (appendAt.length + prependAt.length === 0) (state.prependRoot ? notes.prepend : notes.merge).push(path);',
        'else if (appendAt.length + prependAt.length === 0) ;',
        ['props-first', 'merge']],
    'merge-match' => ['index.js', 'notes.match.push(...(state.matchOn ?? []).map((field) => `${path}.${field}`));', '',
        ['props-first', 'merge']],
    'merge-reset' => ['index.js', '!state.merge || this.reset.includes(path) ||', '!state.merge ||',
        ['merge', 'scroll']],
    'deep-merge' => ['index.js', 'if (state.deep) notes.deep.push(path);', 'if (state.deep) notes.merge.push(path);',
        ['props-first', 'deep-merge']],
    'once' => ['index.js', 'this.loadedOnce.includes(remembered.as ?? path)', 'false',
        ['once']],
    'once-expiry' => ['index.js', 'Math.round(until * 1e3)', 'Math.round(until)',
        ['once']],
    'scroll' => ['index.js', 'if (this.prepends) prependAt =', 'if (false) prependAt =',
        ['scroll']],

    // ---- an old build
    'stale-bare' => ['index.js', 'if (this.config.staleResponse === "bare")', 'if (this.config.staleResponse !== "location")',
        ['stale-version', 'infrastructure', 'stale-default']],
    'stale-unversioned' => ['index.js', '(this.request.headers.get("x-inertia-version") ?? "") === version', '(this.request.headers.get("x-inertia-version") ?? version) === version',
        ['stale-default']],
    'stale-write' => ['index.js', '!this.isInertia || this.request.method.toUpperCase() !== "GET"', '!this.isInertia',
        ['stale-default']],
    'stale-late' => ['index.js', 'return finish(request, await page.stale() ?? await next(page));',
        'const answer = await next(page); return finish(request, await page.stale() ?? answer);',
        ['stale-version', 'stale-default']],

    // ---- the protocol both packages follow
    // Every reload then sends everything, the once prop included, so that is issued again too.
    'partial' => ['index.js', '(this.only.length === 0 || covers(this.only, path)) && ', '',
        ['partial', 'optional', 'defer', 'merge', 'deep-merge', 'once']],
    'plain-partial' => ['index.js', 'this.isPartial = isInertia && header(', 'this.isPartial = header(',
        ['plain-partial']],
    'form-errors' => ['index.js', 'Array.isArray(messages) ? messages[0] : messages', 'messages',
        ['form-errors']],
    'redirect' => ['chunk-FWYTTKYP.js', 'new Set(["PUT", "PATCH", "DELETE", "QUERY"])', 'new Set()',
        ['redirects', 'infrastructure']],
    'vary' => ['chunk-FWYTTKYP.js', 'return [...listed, "X-Inertia"].join(", ");', 'return listed.join(", ");',
        ['vary']],
    'title' => ['vite.js', '<title>${escapeHtml(title)}</title>', '<title>${title}</title>',
        ['title-escaping']],
    'page-ampersand' => ['chunk-EAQITUZW.js', '[<>&$', '[<>$',
        ['page-escaping']],
    'back' => ['index.js', 'from.host === base.host && ', '',
        ['back', 'back-port']],
    'back-port' => ['index.js', 'from.host === base.host', 'from.hostname === base.hostname',
        ['back-port']],
    'location' => ['index.js', 'new Set(["javascript", "data", "vbscript"])', 'new Set()',
        ['location', 'plain-location']],
    'plain-location' => ['index.js', 'this.empty(302, { location: target })', 'this.empty(200, { location: target })',
        ['plain-location']],
    // Hostile text closes the script, so the page has no JSON and no app starts:
    // whatever the browser would have shown is missing, and missing is a failure.
    'page' => ['chunk-EAQITUZW.js', '[<>&$', '[$',
        ['first-load', 'visit', 'partial', 'form-errors', 'redirects', 'stale-version', 'infrastructure', 'page-escaping',
            'optional', 'always', 'defer', 'merge', 'deep-merge', 'once', 'scroll']],
];
