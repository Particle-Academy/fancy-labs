// What only the npm package has: the Inertia 3 props and its default answer to
// an old build. Observations only; InertiaServerJsChecks judges them.

export async function captureProps({ request, inertiaHeaders }) {
    const rows = {};
    const calls = async () => (await request('/__lab/state')).data.calls;
    /** One request, with how often each prop function ran for it. */
    const see = async (name, path, headers = {}) => {
        const before = await calls();
        const row = await request(path, { headers: { ...inertiaHeaders, ...headers } });
        const after = await calls();
        rows[name] = { ...row, at: Date.now(), calls: Object.fromEntries(Object.entries(after).map(([key, count]) => [key, count - (before[key] ?? 0)])) };
    };
    const partial = (only, component = 'Props') => ({ 'X-Inertia-Partial-Component': component, 'X-Inertia-Partial-Data': only });

    await see('first', '/props');
    rows.html = await request('/props');
    await see('optional', '/props', partial('audit'));
    await see('stats', '/props', partial('stats'));
    await see('chart', '/props', partial('chart'));
    await see('merge', '/props?n=2', partial('feed'));
    await see('merge_reset', '/props', { ...partial('feed'), 'X-Inertia-Reset': 'feed' });
    await see('deep', '/props?n=2', partial('chat'));
    await see('once_known', '/props', { 'X-Inertia-Except-Once-Props': 'plans' });
    await see('scroll_first', '/scroll');
    await see('scroll_next', '/scroll?page=2', { ...partial('posts', 'Scroll'), 'X-Inertia-Infinite-Scroll-Merge-Intent': 'append' });
    await see('scroll_previous', '/scroll?page=1', { ...partial('posts', 'Scroll'), 'X-Inertia-Infinite-Scroll-Merge-Intent': 'prepend' });
    await see('scroll_reset', '/scroll', { ...partial('posts', 'Scroll'), 'X-Inertia-Reset': 'posts' });

    const counter = async () => (await request('/__lab/state')).data.counter;
    const before = await counter();
    rows.unversioned = await request('/users?tab=2', { headers: { 'X-Inertia': 'true' } });
    rows.unversioned.handler_delta = await counter() - before;
    rows.stale_write = await request('/form', {
        method: 'POST', headers: { ...inertiaHeaders, 'X-Inertia-Version': 'old-build', 'Content-Type': 'application/json' }, body: '{"name":""}',
    });
    return rows;
}

export async function browseProps({ page, origin, request, snapshot, wait }) {
    const rows = {};
    const seen = [];
    page.on('request', (r) => {
        const headers = r.headers();
        if (headers['x-inertia']) {
            seen.push({
                url: r.url().slice(origin.length), partial_data: headers['x-inertia-partial-data'] ?? null, except_once: headers['x-inertia-except-once-props'] ?? null,
                intent: headers['x-inertia-infinite-scroll-merge-intent'] ?? null, page: new URL(r.url()).searchParams.get('page'),
            });
        }
    });
    const settled = (test, arg) => page.waitForFunction(test, arg);
    const plansRun = async () => (await request('/__lab/state')).data.calls.plans ?? 0;

    await page.goto(origin + '/');
    await wait('Home');
    rows.injected = await page.evaluate(() => globalThis.__page_injected ?? null);
    seen.length = 0;

    // A full page load, after which the client asks for the deferred props itself.
    await page.goto(origin + '/props');
    await settled(() => window.__lab_page?.props.stats !== undefined && window.__lab_page.props.chart !== undefined);
    rows.deferred = await snapshot();
    rows.deferred_requests = seen.splice(0);

    // Settled by the server's answer, not by the effect it should have: a client
    // that replaced or doubled a list must be recorded, not timed out on.
    for (const [row, prop, data] of [['optional', 'audit', {}], ['merge', 'feed', { n: 2 }], ['deep', 'chat', { n: 2 }]]) {
        await page.evaluate(([only, data]) => new Promise((done) => {
            window.__lab_router.reload({ only: [only], data, onFinish: () => setTimeout(done, 50) });
        }), [prop, data]);
        rows[row] = await snapshot();
    }

    const before = await plansRun();
    seen.length = 0;
    await page.evaluate(() => window.__lab_router.get('/plans'));
    await wait('Plans');
    rows.once = { ...await snapshot(), except_once: seen[0]?.except_once ?? null, plans_delta: await plansRun() - before };

    // The middle page, then the real <InfiniteScroll> in both directions.
    await page.evaluate(() => window.__lab_router.get('/scroll?page=2'));
    await wait('Scroll');
    await settled(() => window.__lab_scroll?.hasPrevious() && window.__lab_scroll.hasNext());
    rows.scroll_start = await snapshot();
    seen.length = 0;
    for (const fetch of ['fetchPrevious', 'fetchNext']) {
        const answered = page.waitForResponse((r) => r.request().headers()['x-inertia-partial-data'] === 'posts');
        await page.evaluate((name) => window.__lab_scroll[name](), fetch);
        await (await answered).finished();
        await page.waitForTimeout(100);
    }
    rows.scroll_all = await snapshot();
    rows.scroll_requests = seen.splice(0);
    return rows;
}
