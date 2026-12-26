// Finite browser consumer: native facts only; PHP holds every expectation.
import { readFileSync, writeFileSync } from 'node:fs';
import { join, relative, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { spawnSync } from 'node:child_process';
import { serveBuilt } from './static-server.mjs';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, output] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
for (const key of ['action_timeout_ms', 'ssr_timeout_ms', 'diagnostic_limit', 'diagnostic_chars', 'settle_frames', 'stable_frames', 'quiet_window_ms']) {
    if (!Number.isSafeInteger(job[key]) || job[key] < 1) throw new Error(`Missing positive driver limit: ${key}`);
}
if (job.stable_frames > job.settle_frames) throw new Error('The stable frame count exceeds the observation window');
const result = { version: null, observations: {}, page_errors: [], console_errors: [], errors: [], coverage: null, closed: false,
    diagnostics: { page: 0, console: 0 }, browser: null, origin: null };
const record = (kind, message) => {
    if (kind === 'page_errors') result.diagnostics.page++;
    if (kind === 'console_errors') result.diagnostics.console++;
    if (result[kind].length < job.diagnostic_limit) result[kind].push(String(message).slice(0, job.diagnostic_chars));
};
let server, browser, page;
try {
    result.version = JSON.parse(readFileSync(join(job.fixture, 'node_modules/@particle-academy/fancy-screens/package.json'), 'utf8')).version;
    for (const [field, root, mode] of [
        ['ssr', job.fixture, 'esm'], ['main_commonjs', job.fixture, 'commonjs'],
        ['fancy_adapter_esm', join(job.fixture, 'adapter'), 'adapter-esm'],
        ['fancy_adapter_commonjs', join(job.fixture, 'adapter'), 'adapter-commonjs'],
    ]) {
        const ssr = spawnSync(job.node, [join(root, 'ssr.mjs'), mode], { cwd: root, encoding: 'utf8', timeout: job.ssr_timeout_ms, windowsHide: true });
        try { result.observations[field] = JSON.parse(ssr.stdout); } catch { result.observations[field] = { errors: ['SSR produced no JSON'] }; }
        if (ssr.status !== 0 || ssr.error) record('errors', `${field} failed: ${ssr.status ?? ssr.error?.message}`);
    }
    server = await serveBuilt(join(job.fixture, 'dist'));
    result.origin = server.origin;
    const { chromium } = await import(pathToFileURL(job.playwright).href);
    browser = await chromium.launch({ headless: true,
        ...(job.channel ? { channel: job.channel } : {}), ...(job.executablePath ? { executablePath: job.executablePath } : {}) });
    result.browser = browser.version();
    page = await browser.newPage({ viewport: { width: 1000, height: 700 } });
    page.setDefaultTimeout(job.action_timeout_ms);
    page.on('pageerror', (error) => record('page_errors', error.message));
    page.on('console', (message) => { if (message.type() === 'error') record('console_errors', message.text()); });
    await page.route('**/*', async (route) => {
        if (new URL(route.request().url()).origin === server.origin) return route.continue();
        record('errors', 'Fixture attempted a request outside its loopback origin');
        return route.abort();
    });
    await page.coverage.startJSCoverage({ resetOnNavigation: false });
    await page.goto(server.origin);
    await page.waitForFunction(() => document.title === 'screens lab ready' && window.__lab.snapshot().ids.length === 3, null, { timeout: job.action_timeout_ms });
    const o = result.observations;
    o.registry = await page.evaluate(() => window.__lab.snapshot().registry);
    // Wait for the mount hook to run, then observe useScreens rather than
    // substituting the raw registry's value for a missing public snapshot.
    await page.waitForFunction(() => window.__lab.snapshot().keys.includes('alpha.user'), null, { timeout: job.action_timeout_ms });
    await page.evaluate(() => new Promise(requestAnimationFrame));
    o.mount_store = await page.evaluate(() => window.__lab.snapshot().values.alpha ?? null);
    o.schema = await page.evaluate(() => ({ text: document.querySelector('#literal').textContent,
        elements: document.querySelectorAll('#literal img').length, unknown: document.querySelector('#unknown').textContent }));
    o.document = await page.evaluate(() => ({ ...window.__lab.document(), text: document.querySelector('[data-fancy-screens-screen][data-screen-id="document"]').textContent }));
    await page.evaluate(() => window.__lab.schema());
    await page.waitForFunction(() => document.querySelector('[data-screen-id="beta"] [data-schema-prop]'), null, { timeout: job.action_timeout_ms });
    o.screen_schema = await page.evaluate(() => {
        const node = document.querySelector('[data-screen-id="beta"] [data-schema-prop]');
        return { text: node.textContent, prop: node.getAttribute('data-schema-prop'), title: node.getAttribute('title') };
    });
    await page.evaluate(() => window.__lab.presence());
    await page.waitForFunction(() => document.querySelector('[data-fancy-screens-screen][data-screen-id="alpha"]').classList.contains('agent-focused-element'), null, { timeout: job.action_timeout_ms });
    o.presence = await page.evaluate(() => {
        const node = (id) => document.querySelector(`[data-fancy-screens-screen][data-screen-id="${id}"]`);
        return { alpha: node('alpha').classList.contains('agent-focused-element'), beta: node('beta').classList.contains('agent-focused-element'),
            color: node('alpha').style.getPropertyValue('--agent-color').trim() };
    });
    await page.evaluate(() => window.__lab.clearPresence());
    await page.waitForFunction(() => !document.querySelector('[data-fancy-screens-screen][data-screen-id="alpha"]').classList.contains('agent-focused-element'), null, { timeout: job.action_timeout_ms });
    o.presence_cleared = await page.evaluate(() => {
        const node = (id) => document.querySelector(`[data-fancy-screens-screen][data-screen-id="${id}"]`);
        return { alpha: node('alpha').classList.contains('agent-focused-element'), beta: node('beta').classList.contains('agent-focused-element'),
            color: node('alpha').style.getPropertyValue('--agent-color').trim() };
    });
    await page.locator('#uncontrolled-switcher [data-screen-action="activate"][data-screen-id="beta"]').click();
    await page.waitForFunction(() => document.querySelector('#uncontrolled-switcher [data-screen-action="activate"][aria-pressed="true"]')?.getAttribute('data-screen-id') === 'beta', null, { timeout: job.action_timeout_ms });
    o.uncontrolled = await page.evaluate(() => ({ active: document.querySelector('#uncontrolled-switcher [data-screen-action="activate"][aria-pressed="true"]').getAttribute('data-screen-id') }));
    await page.locator('#controlled-switcher [data-screen-action="activate"][data-screen-id="beta"]').click();
    await page.waitForFunction(() => window.__lab.snapshot().selected === 'beta', null, { timeout: job.action_timeout_ms });
    o.selected = await page.evaluate(() => ({ id: document.querySelector('#controlled-switcher [data-screen-action="activate"][aria-pressed="true"]').getAttribute('data-screen-id'), callbacks: window.__lab.snapshot().selections }));

    // Beta additionally exercises attachment after initial mount.
    await page.evaluate(() => window.__lab.attach());
    await page.waitForFunction(() => window.__lab.snapshot().keys.length === 2, null, { timeout: job.action_timeout_ms });
    o.stores = await page.evaluate(() => window.__lab.snapshot().stores);
    await page.evaluate(() => window.__lab.mutate());
    await page.waitForFunction(() => document.querySelector('[aria-label="alpha name"]').value === 'Grace', null, { timeout: job.action_timeout_ms });
    o.mutated = await page.evaluate(() => ({ ...window.__lab.snapshot().names, input: document.querySelector('[aria-label="alpha name"]').value }));
    // useScreens returns getState() at hook-call time. The existing metadata
    // action renders Consumer again; inspect that new public snapshot.
    await page.evaluate(() => window.__lab.rename());
    await page.waitForFunction(() => window.__lab.snapshot().registry.find((screen) => screen.id === 'alpha')?.title === 'Renamed', null, { timeout: job.action_timeout_ms });
    o.renamed = await page.evaluate(() => ({ id: 'alpha', title: window.__lab.snapshot().registry.find((screen) => screen.id === 'alpha').title, name: window.__lab.snapshot().names.alpha }));
    await page.waitForFunction(() => window.__lab.snapshot().values.alpha?.user?.name === 'Grace', null, { timeout: job.action_timeout_ms });
    o.hook_value = await page.evaluate(() => window.__lab.snapshot().values.alpha?.user?.name ?? null);
    const sharedSnapshot = () => page.evaluate(() => {
        const snapshot = window.__lab.snapshot();
        return { ...snapshot.registration, registered: snapshot.keys.includes('beta.user'),
            value: snapshot.stores['beta.user']?.name ?? null, hook_value: snapshot.values.beta?.user?.name ?? null };
    });
    await page.evaluate(() => window.__lab.share());
    await page.waitForFunction(() => window.__lab.snapshot().registration.second, null, { timeout: job.action_timeout_ms });
    await page.evaluate(() => window.__lab.unshare());
    await page.waitForFunction(() => !window.__lab.snapshot().registration.second && window.__lab.snapshot().registration.first, null, { timeout: job.action_timeout_ms });
    o.shared_store = [await sharedSnapshot()];
    await page.evaluate(() => window.__lab.share());
    await page.waitForFunction(() => window.__lab.snapshot().registration.second, null, { timeout: job.action_timeout_ms });
    await page.evaluate(() => window.__lab.detach());
    await page.waitForFunction(() => !window.__lab.snapshot().registration.first && window.__lab.snapshot().registration.second, null, { timeout: job.action_timeout_ms });
    o.shared_store.push(await sharedSnapshot());
    await page.evaluate(() => window.__lab.unshare());
    await page.waitForFunction(() => !window.__lab.snapshot().registration.second, null, { timeout: job.action_timeout_ms });
    await page.waitForFunction(() => !window.__lab.snapshot().keys.includes('beta.user'), null, { timeout: job.action_timeout_ms });
    o.released_store = await page.evaluate(() => ({ ids: window.__lab.snapshot().ids, keys: window.__lab.snapshot().keys,
        beta_values: window.__lab.snapshot().values.beta ?? null }));
    await page.evaluate(() => window.__lab.attach());
    await page.waitForFunction(() => window.__lab.snapshot().keys.includes('beta.user'), null, { timeout: job.action_timeout_ms });
    await page.locator('#controlled-switcher [data-screen-action="activate"][data-screen-id="alpha"]').click();
    await page.waitForFunction(() => window.__lab.snapshot().selected === 'alpha', null, { timeout: job.action_timeout_ms });
    const beforeClose = await page.evaluate(() => window.__lab.snapshot().selections);
    await page.locator('#controlled-switcher [data-screen-action="close"][data-screen-id="beta"]').click();
    await page.waitForFunction(() => !window.__lab.snapshot().ids.includes('beta'), null, { timeout: job.action_timeout_ms });
    o.closed_screen = await page.evaluate(() => ({ ids: window.__lab.snapshot().ids, stores: window.__lab.snapshot().keys, callbacks: window.__lab.snapshot().closes }));
    o.close_activation = await page.evaluate((before) => ({ before, after: window.__lab.snapshot().selections,
        selected: window.__lab.snapshot().selected }), beforeClose);
    await page.evaluate(() => window.__lab.reopen());
    await page.waitForFunction(() => window.__lab.snapshot().ids.includes('beta') && window.__lab.snapshot().keys.includes('beta.user'), null, { timeout: job.action_timeout_ms });
    o.remounted = await page.evaluate(() => ({ ids: window.__lab.snapshot().ids, name: window.__lab.snapshot().stores['beta.user']?.name }));
    const thumbnails = page.locator('#thumbnail-switcher [data-fancy-screens-thumbnails]');
    const betaThumbnail = thumbnails.locator('[data-screen-action="activate"][data-screen-id="beta"]');
    // Missing output is a measured failure, not a tab-header fallback or a retry.
    if (await betaThumbnail.count()) await betaThumbnail.click();
    await page.evaluate(() => new Promise((done) => requestAnimationFrame(() => requestAnimationFrame(done))));
    o.thumbnails = await page.evaluate(() => {
        const grid = document.querySelector('#thumbnail-switcher [data-fancy-screens-thumbnails]');
        const entries = [...(grid?.querySelectorAll('[data-lab-thumbnail]') ?? [])]
            .map((node) => ({ id: node.getAttribute('data-lab-thumbnail'), title: node.textContent })).sort((a, b) => a.id.localeCompare(b.id));
        return { ids: entries.map((entry) => entry.id), titles: entries.map((entry) => entry.title),
            frames: grid?.querySelectorAll('[data-fancy-screens-thumbnail-frame]').length ?? 0,
            active: grid?.querySelector('[data-screen-action="activate"][aria-pressed="true"]')?.getAttribute('data-screen-id') ?? null };
    });
    o.stability = await page.evaluate(async ({ maximum, required, quietMs }) => {
        const before = window.__lab.renders();
        let last = before, stable = 0;
        for (let frame = 1; frame <= maximum; frame++) {
            await new Promise(requestAnimationFrame);
            const now = window.__lab.renders();
            stable = now === last ? stable + 1 : 0;
            last = now;
            if (stable >= required) {
                const baseline = now;
                const start = performance.now();
                let changed = false;
                while (performance.now() - start < quietMs) {
                    await new Promise(requestAnimationFrame);
                    last = window.__lab.renders();
                    changed ||= last !== baseline;
                }
                return { settled: !changed, before: baseline, after: last, frames: frame, observed_ms: performance.now() - start };
            }
        }
        return { settled: false, before, after: last, frames: maximum, observed_ms: 0 };
    }, { maximum: job.settle_frames, required: job.stable_frames, quietMs: job.quiet_window_ms });
    await page.screenshot({ path: join(job.out, 'screens.png') });
} catch (error) {
    record('errors', error?.stack ?? error);
} finally {
    if (page) {
        try {
            const coverage = await page.coverage.stopJSCoverage();
            result.coverage = loadedPackages(coverage, { resolveScript: (url) => {
                const path = new URL(url).pathname;
                if (!path.startsWith('/assets/')) return null;
                const dist = resolve(job.fixture, 'dist');
                const file = resolve(dist, '.' + path);
                const within = relative(dist, file);
                return within.startsWith('..') ? null : file;
            } });
        } catch (error) { record('errors', `Coverage unavailable: ${error.message}`); }
    }
    let browserClosed = false, serverClosed = false;
    try { if (browser) { await browser.close(); browserClosed = !browser.isConnected(); } } catch (error) { record('errors', `Browser close failed: ${error.message}`); }
    try { if (server) { await server.close(); serverClosed = true; } } catch (error) { record('errors', `Server close failed: ${error.message}`); }
    result.closed = browserClosed && serverClosed;
    writeFileSync(output, JSON.stringify(result, null, 2));
    if (result.errors.length || result.page_errors.length || result.console_errors.length || !result.closed) process.exitCode = 1;
}
