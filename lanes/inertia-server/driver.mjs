import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { spawnSync } from 'node:child_process';
import { pathToFileURL } from 'node:url';
import { browseProps, captureProps } from './props.mjs';

const [, , jobPath, output] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
if (!Number.isInteger(job.port) || job.port < 1 || job.port > 65535) throw new Error('Invalid loopback port');
const origin = `http://127.0.0.1:${job.port}`;
const started = Date.now();
const result = { schema: 'flabs.inertia-server.v1', origin, browser: {}, http: {}, http_complete: false, http_errors: [], console_errors: [], console_events: [], page_errors: [], errors: [] };
let browser;
const inertiaHeaders = { 'X-Inertia': 'true', 'X-Inertia-Version': 'build-one' };
const node = job.suite === 'node';
// Each package documents what a request with no version means: the Python one
// calls it current, the Node one stale (judged on its own as `stale-default`).
const linkHeaders = node ? inertiaHeaders : { 'X-Inertia': 'true' };

async function request(path, options = {}) {
    const response = await fetch(origin + path, { ...options, redirect: 'manual', signal: AbortSignal.timeout(job.request_timeout * 1000) });
    const reader = response.body?.getReader();
    const chunks = [];
    let length = 0;
    if (reader) {
        for (;;) {
            const part = await reader.read();
            if (part.done) break;
            length += part.value.length;
            if (length > job.max_body_bytes) { await reader.cancel(); throw new Error('Fixture response exceeds capture limit'); }
            chunks.push(part.value);
        }
    }
    const body = Buffer.concat(chunks).toString('utf8');
    const headers = {};
    for (const name of ['content-type', 'x-inertia', 'x-inertia-location', 'x-inertia-version', 'location', 'vary']) {
        if (response.headers.has(name)) headers[name] = response.headers.get(name);
    }
    let data = null;
    try { data = JSON.parse(body); } catch { /* An HTML page is an observation too. */ }
    let page = null;
    let pageSource = null;
    if ((headers['content-type'] ?? '').includes('text/html')) {
        const script = body.match(/<script\b[^>]*data-page=["']app["'][^>]*>([\s\S]*?)<\/script>/i);
        if (script) pageSource = script[1];
        else {
            const attribute = body.match(/\bdata-page='([^']*)'/i);
            if (attribute) pageSource = attribute[1].replace(/&quot;/g, '"').replace(/&#x27;|&#39;|&apos;/g, "'")
                .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
        }
        try { page = JSON.parse(pageSource); } catch { /* Malformed page data is retained, never repaired. */ }
    }
    return { status: response.status, headers, body, data, page, page_source: pageSource };
}

async function captureHttp() {
    result.http.first = await request('/');
    result.http.visit = await request('/users', { headers: inertiaHeaders });
    const partial = { 'X-Inertia-Partial-Component': 'Users', 'X-Inertia-Partial-Data': 'counter' };
    result.http.partial = await request('/users', { headers: { ...inertiaHeaders, ...partial } });
    result.http.plain_partial = await request('/users', { headers: partial });
    result.http.form = await request('/form', { method: 'POST', headers: { ...inertiaHeaders, 'Content-Type': 'application/json' }, body: '{"name":""}' });
    result.http.redirects = {};
    for (const method of ['PUT', 'DELETE']) {
        const row = await request('/mutate/' + method.toLowerCase(), { method, headers: inertiaHeaders });
        result.http.redirects[method] = { status: row.status, location: row.headers.location };
    }
    const before = (await request('/__lab/state')).data.counter;
    result.http.stale = await request('/users', { headers: { ...inertiaHeaders, 'X-Inertia-Version': 'old-build' } });
    result.http.stale.handler_delta = (await request('/__lab/state')).data.counter - before;
    result.http.back = {};
    const otherPort = job.port === 65535 ? 65534 : job.port + 1;
    for (const [name, referer] of [['same', origin + '/form?x=1'], ['foreign', 'https://elsewhere.invalid/form'], ['port', `http://127.0.0.1:${otherPort}/form?x=1`]]) {
        const row = await request('/back', { headers: { ...linkHeaders, Referer: referer } });
        result.http.back[name] = { status: row.status, location: row.headers.location, referer };
    }
    result.http.location = [];
    result.http.plain_location = [];
    for (const [id, target] of [
        ['external', 'https://example.invalid/guide'], ['relative', '/users'],
        ['script', 'javascript:alert(1)'], ['data', 'data:text/html,example'], ['vbs', 'vbscript:example'],
        ['cr', '/users\rinvalid'], ['lf', '/users\ninvalid'], ['tab', '/users\tinvalid'], ['nul', '/users\0invalid'],
    ]) {
        for (const [field, headers] of [['location', linkHeaders], ['plain_location', {}]]) {
            const row = await request('/location?' + new URLSearchParams({ target }), { headers });
            result.http[field].push({ id, status: row.status, location: row.headers['x-inertia-location'] ?? row.headers.location ?? null });
        }
    }
    if (node) result.http.props = await captureProps({ request, inertiaHeaders });
    result.state = (await request('/__lab/state')).data;
    result.http_complete = true;
}

try {
    try { await captureHttp(); }
    catch (error) { result.http_errors.push(String(error)); throw error; }
    if (!job.http_only) {
    const remaining = job.timeout * 1000 - (Date.now() - started);
    if (remaining <= 0) throw new Error('Protocol capture deadline ended before browser build');
    const build = spawnSync(process.execPath, [job.build_client, job.client_dir, ...(job.client_entry ? [job.client_entry] : [])], {
        cwd: process.cwd(), env: process.env, timeout: remaining, maxBuffer: job.max_body_bytes, encoding: 'utf8',
    });
    writeFileSync(job.build_log, `exit ${build.status}\n${build.stdout ?? ''}${build.stderr ?? ''}`);
    if (build.error || build.status !== 0 || !existsSync(job.client_dir + '/app.js')) throw new Error('The real Inertia browser client did not build.');
    const { chromium } = await import(pathToFileURL(job.playwright).href);
    browser = await chromium.launch({ headless: true });
    const context = await browser.newContext();
    await context.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
    const page = await context.newPage();
    page.setDefaultTimeout(job.request_timeout * 1000);
    page.on('console', message => {
        if (message.type() === 'error') {
            result.console_errors.push(message.text());
            result.console_events.push({ text: message.text(), url: message.location().url });
        }
    });
    page.on('pageerror', error => result.page_errors.push(error.message));
    const snapshot = () => page.evaluate(() => ({ ...window.__lab_page, nonce: window.__lab_nonce, text: document.querySelector('h1')?.textContent }));
    const wait = component => page.waitForFunction(expected => window.__lab_page?.component === expected, component);
    await page.goto(origin + '/', { waitUntil: 'networkidle' });
    await wait('Home');
    result.browser.first = await snapshot();

    const visit = page.waitForResponse(r => r.url() === origin + '/users');
    await page.evaluate(() => window.__lab_router.get('/users'));
    const visited = await visit;
    await wait('Users');
    result.browser.visit = { ...await snapshot(), request_inertia: visited.request().headers()['x-inertia'] ?? null };

    const partial = page.waitForResponse(r => r.request().headers()['x-inertia-partial-data'] === 'counter');
    await page.evaluate(() => window.__lab_router.reload({ only: ['counter'] }));
    const response = await partial;
    result.browser.partial_http = { status: response.status(), headers: await response.allHeaders(), data: await response.json() };
    await page.waitForFunction(n => window.__lab_page?.props.counter === n, result.browser.partial_http.data.props.counter);
    result.browser.partial = await snapshot();

    await page.evaluate(() => window.__lab_router.get('/form'));
    await wait('Form');
    await page.evaluate(() => window.__lab_router.post('/form', { name: '' }, { onError: errors => { window.__lab_errors = errors; } }));
    await page.waitForFunction(() => window.__lab_errors !== null);
    result.browser.form = { ...await snapshot(), errors: await page.evaluate(() => window.__lab_errors) };
    result.browser.form_http = await request('/form', { method: 'POST', headers: { ...inertiaHeaders, 'Content-Type': 'application/json' }, body: '{"name":""}' });

    result.browser.redirects = {};
    for (const method of ['PUT', 'DELETE']) {
        const redirect = await request('/mutate/' + method.toLowerCase(), { method, headers: inertiaHeaders });
        result.browser.redirects[method] = { status: redirect.status, location: redirect.headers.location };
        const final = page.waitForResponse(r => r.url() === origin + '/users');
        await page.evaluate(verb => window.__lab_router[verb]('/mutate/' + verb), method.toLowerCase());
        const followed = await final;
        if (followed.request().method() === 'GET' && followed.status() === 200) await wait('Users');
        result.browser.redirects[method] = { status: redirect.status, location: redirect.headers.location, final_method: followed.request().method(), client: await snapshot() };
        await page.evaluate(() => window.__lab_router.get('/form'));
        await wait('Form');
    }
    if (node) result.browser.props = await browseProps({ page, origin, request, snapshot, wait });
    await page.evaluate(() => window.__lab_router.get('/users'));
    await wait('Users');
    const before = (await request('/__lab/state')).data.counter;
    result.browser.stale_http = await request('/users', { headers: { ...inertiaHeaders, 'X-Inertia-Version': 'old-build' } });
    result.browser.stale_http.handler_delta = (await request('/__lab/state')).data.counter - before;
    const nonce = await page.evaluate(() => window.__lab_nonce);
    const statuses = [];
    const staleResponses = [];
    const responseJobs = [];
    page.on('response', r => {
        if (r.url() === origin + '/users') {
            statuses.push(r.status());
            responseJobs.push(r.allHeaders().then(headers => staleResponses.push({
                url: r.url(), status: r.status(), method: r.request().method(),
                location: headers['x-inertia-location'] ?? null, version: headers['x-inertia-version'] ?? null,
            })));
        }
    });
    await request('/__lab/version', { method: 'POST' });
    await page.evaluate(() => window.__lab_router.get('/users'));
    await page.waitForFunction(() => window.__lab_page?.version === 'build-two');
    await Promise.all(responseJobs);
    result.browser.stale = { ...await snapshot(), previous_nonce: nonce, statuses, responses: staleResponses, request_url: origin + '/users' };

    result.state = (await request('/__lab/state')).data;
    }
} catch (error) {
    result.errors.push(String(error));
    process.exitCode = 1;
} finally {
    if (browser) await browser.close();
    writeFileSync(output, JSON.stringify(result, null, 2));
}
