import assert from 'node:assert/strict';
import { build } from 'vite';
import react from '@vitejs/plugin-react';
import { readFile } from 'node:fs/promises';
import { chromium } from '../../vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs';
import { fileURLToPath } from 'node:url';
import { createHash } from 'node:crypto';
import { loadIcons } from '@particle-academy/fancy-cms-ui/icons';

const path = (relative) => fileURLToPath(new URL(relative, import.meta.url));
const buildMode = process.argv.includes('--development') ? 'development' : 'production';
const assetFixture = JSON.parse(await readFile(path('../../storage/framework/testing/site-assets/fixture.json'), 'utf8'));
// Uses the existing app build tools and the approved prism-browser sidecar's
// installed Chromium. No server, model call or new dependency is started here.
await build({ root: path('../../'), configFile: false, plugins: [react()], logLevel: 'warn', mode: buildMode,
    define: { 'process.env.NODE_ENV': JSON.stringify(buildMode) },
    resolve: { dedupe: ['react', 'react-dom', 'react/jsx-runtime'] },
    build: { lib: { entry: path('site-live.fixture.tsx'), formats: ['iife'], name: 'SiteLiveFixture', fileName: () => 'site-live.js', cssFileName: 'site-live' },
        outDir: path('../../storage/framework/testing/site-live-browser'), emptyOutDir: false, minify: false } });
const browser = await chromium.launch({ headless: true });
const results = [];
let activeFixture;
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const previewIcons = await loadIcons(['accessibility']);
const fontManifestBytes=await readFile(path('../../node_modules/@particle-academy/fancy-cms-ui/fonts/inter-4.1/manifest.json'));
const fontManifest=JSON.parse(fontManifestBytes),fontManifestSha=createHash('sha256').update(fontManifestBytes).digest('hex');
const fontFace=fontManifest.faces.find(face=>face.style==='normal'),fontBytes=await readFile(path('../../node_modules/@particle-academy/fancy-cms-ui/fonts/inter-4.1/'+fontFace.file));
assert.equal(createHash('sha256').update(fontBytes).digest('hex'),fontFace.sha256);
const fontAssets={'bundled:Inter':{family:'Inter',source:'bundled',manifestSha256:fontManifestSha,faces:[{src:'/site-fonts/'+fontFace.sha256+'.woff2',sha256:fontFace.sha256,weight:fontFace.weight,style:'normal'}]}};
const fontLoadedOnly=process.argv.includes('--font-loaded-only'),fontRepairOnly=process.argv.includes('--font-repair-only'),fontOnly=fontLoadedOnly||fontRepairOnly;
const initial = () => ({ lane: { id: 7, run_id: 3, status: 'running' }, live_enabled: true,
    page: { revision: 'r0', finished: false, icons: previewIcons, images: assetFixture.images, doc: { id: 'lane-7', seq: 0, meta: { title: 'Fixture', slug: '/', scrollMode: 'smooth' }, theme: {}, breakpoints: ['base', 'md', 'lg'],
        nodes: { body: { id: 'body', type: 'text', parent: null, order: 'a0', props: { content: 'Body copy' }, style: { base: {} } },
            glyph: { id: 'glyph', type: 'icon', parent: null, order: 'a1', props: { name: 'accessibility', decorative: true }, style: { base: { fontSize: { value: 24, unit: 'px' } } } },
            'preview-image': { id: 'preview-image', type: 'image', parent: null, order: 'a2', props: { asset: 'receipt-hero', alt: 'Technical preview pixels', loading: 'eager' },
                style: { base: { width: { value: 160, unit: 'px' }, height: { value: 100, unit: 'px' } } } } } } }, events: [] });

async function fixture(noSocket = false, queued = false, socketUrl = undefined, fontMode = undefined) {
    const page = await browser.newPage({ viewport: { width: 1400, height: 1100 } });
    page.setDefaultTimeout(8000);
    const state = initial();
    if(fontMode){
        state.page.doc.theme={font:{body:{family:'Inter',source:'bundled',weights:[400],styles:['normal']}}};
        state.page.fonts=fontMode==='missing'?{}:structuredClone(fontAssets);
    }
    if (queued) { state.page = null; state.lane.status = "queued"; }
    const log = { writes: [], reads: 0, auth: 0, activeWrites: 0, maxWrites: 0, errors: [], console: [], mode: 'accept', seq: 0, readDelay: 0, fontMode };
    activeFixture = { page, log };
    const mutate = (text, actor = 'agent') => {
        state.page.doc.nodes.body.props.content = text;
        state.page.doc.seq++; state.page.revision = `r${++log.seq}`;
        state.events.push({ id: log.seq, revision: state.page.revision, kind: 'changed', actor, op_count: 1, delivery: 'delivered', attempts: 1, failure_code: null, created_at: '2026-10-23 12:00:00' });
    };
    page.on('pageerror', (e) => log.errors.push(e.message));
    page.on('console', (e) => { if (e.type() === 'error') log.console.push(e.text()); });
    await page.route('http://site-live.test/**', async (route) => {
        const request = route.request(); const url = new URL(request.url());
        const answer = (body, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) });
        if (url.pathname === '/') return route.fulfill({ contentType: 'text/html', body: '<!doctype html><meta name="csrf-token" content="fixture-csrf"><div id="root"></div>' });
        if(url.pathname.startsWith('/site-fonts/')) return route.fulfill({status:log.fontMode==='withheld'?404:200,contentType:'font/woff2',body:log.fontMode==='corrupt'?Buffer.from('wOF2 corrupt control'):fontBytes});
        if (url.pathname.startsWith('/site-assets/')) {
            const file = url.pathname.split('/').pop();
            assert.ok(assetFixture.files[file]);
            return route.fulfill({ contentType: 'image/png', body: Buffer.from(assetFixture.files[file], 'base64') });
        }
        if (url.pathname.endsWith('/auth')) {
            log.auth++;
            assert.deepEqual(request.postDataJSON().channel_name, 'private-sites.7');
            assert.equal(request.headers()['x-csrf-token'], 'fixture-csrf');
            return answer({ auth: 'public-fixture:signature-fixture' });
        }
        if (request.method() === 'GET') { log.reads++; const copy = structuredClone(state); const delay = log.readDelay; log.readDelay = 0; await wait(delay); return answer(copy); }
        const body = request.postDataJSON();
        log.writes.push(body); log.activeWrites++; log.maxWrites = Math.max(log.maxWrites, log.activeWrites);
        assert.deepEqual(Object.keys(body).sort(), ['basedOn', 'ops']);
        assert.equal(body.ops.length, 1); assert.equal(body.ops[0].t, 'set_node_props');
        assert.equal(request.headers()['x-csrf-token'], 'fixture-csrf');
        const mode = log.mode; log.mode = 'accept';
        await wait(400);
        try {
            if (mode === 'conflict') mutate('Accepted agent edit');
            if (body.basedOn !== state.page.revision) return answer({ ...state, error: { code: 'surface_changed_under_you' } }, 409);
            mutate(body.ops[0].patch.content, 'human');
            if (mode === 'unknown') return answer({ message: 'Acknowledgement lost' }, 503);
            return answer(state);
        } finally { log.activeWrites--; }
    });
    await page.goto('http://site-live.test/');
    const boot = async () => {
    await page.evaluate(({ state, noSocket, socketUrl }) => { window.initial = state; window.noSocket = noSocket; window.socketUrl = socketUrl; }, { state, noSocket, socketUrl });
    // Include the actual built app CSS when available, for representative chrome.
    try {
        const manifest = JSON.parse(await readFile(path('../../public/build/manifest.json'), 'utf8'));
        await page.addStyleTag({ path: path(`../../public/build/${manifest['resources/css/app.css'].file}`) });
    } catch { /* The regression suite can also run before the full app build. */ }
    await page.addStyleTag({ path: path('../../storage/framework/testing/site-live-browser/site-live.css') });
    await page.addScriptTag({ path: path('../../storage/framework/testing/site-live-browser/site-live.js') });
    };
    await boot();
    const fontRefused=fontMode&&fontMode!=='loaded';
    if (!queued&&!fontRefused) try { await page.locator('[data-cms="body"]').click({ timeout: 8000 }); }
    catch (error) { console.error(JSON.stringify({ log, body: await page.locator('body').innerText() })); throw error; }
    const field = page.locator('[data-site-editor] textarea');
    if (!queued&&!fontRefused) {
        await field.waitFor();
        assert.equal(await page.locator('[data-cms="glyph"] svg').count(), 1, 'Arbitrary selected catalogue glyph is missing from the actual editor.');
        const image = page.locator('[data-cms="preview-image"] > img');
        await image.evaluate(image => image.decode());
        assert.equal(await image.getAttribute('width'), '1536');
        assert.equal(await image.getAttribute('height'), '1024');
        assert.ok(await image.evaluate(image => image.naturalWidth > 0), 'Live Editor must use the same host asset resolver.');
    }
    if (!noSocket && !socketUrl) await page.getByText('Live updates', { exact: true }).waitFor();
    const notify = async () => page.evaluate((id) => window.sockets.at(-1).message('site.changed', { id }, 'private-sites.7'), log.seq);
    const checked = async (name) => {
        assert.deepEqual(log.errors, []);
        const unexpected = log.console.filter((line) => !/^Failed to load resource: the server responded with a status of (409|503) /.test(line)
            && !(fontRefused&&(/Failed to load resource:.*404|Failed to decode downloaded font|OTS parsing error/.test(line))));
        assert.deepEqual(unexpected, []);
        results.push({ name, writes: log.writes.length, maxConcurrentWrites: log.maxWrites, reads: log.reads, auth: log.auth, errors: log.errors, expectedHttpConsoleMessages: log.console.length });
        await page.close();
    };
    return { page, state, log, field, mutate, notify, checked, boot };
}

try {
    for(const mode of fontLoadedOnly?['loaded']:fontRepairOnly?['withheld']:['loaded','missing','withheld','corrupt']){
        const f=await fixture(true,false,undefined,mode);
        if(mode==='loaded'){
            await f.page.evaluate(()=>document.fonts.ready);
            const cdp=await f.page.context().newCDPSession(f.page);await cdp.send('DOM.enable');await cdp.send('CSS.enable');const {root}=await cdp.send('DOM.getDocument');
            const {nodeId}=await cdp.send('DOM.querySelector',{nodeId:root.nodeId,selector:'[data-cms="body"]'});const {fonts}=await cdp.send('CSS.getPlatformFontsForNode',{nodeId});
            assert.ok(fonts.some(font=>font.isCustomFont&&font.glyphCount>0));await cdp.detach();
            assert.equal((await f.page.locator('[data-cms="body"]').evaluate(node=>getComputedStyle(node).fontFamily)).replace(/"/g,''),'cms-font-'+fontManifestSha,'The live page inherits its document body font without authored per-node overrides');
            assert.equal(await f.page.locator('[data-site-font-error]').count(),0);
        }else{
            await f.page.locator('[data-site-font-error]').waitFor();assert.equal(await f.page.locator('[data-site-editor]').count(),0);
            assert.ok((await f.page.locator('[data-site-font-error]').innerText()).includes('Required font unavailable'));
            assert.equal(f.log.writes.length,0);
            f.log.fontMode='loaded';f.state.page.fonts=structuredClone(fontAssets);
            const reloaded=f.page.waitForEvent('load');
            await f.page.getByRole('button',{name:'Reload view',exact:true}).click();
            await reloaded;await f.boot();
            await f.page.locator('[data-site-editor]').waitFor();
            await f.page.waitForFunction(()=>[...document.fonts].some(face=>face.status==='loaded'));
            assert.equal(await f.page.locator('[data-site-font-error]').count(),0,'Reload retries a repaired file at the same page revision');
            assert.equal((await f.page.locator('[data-cms="body"]').evaluate(node=>getComputedStyle(node).fontFamily)).replace(/"/g,''),'cms-font-'+fontManifestSha);
            assert.equal(f.state.page.revision,'r0');
            assert.equal(f.log.writes.length,0);
        }
        await f.checked('live font '+mode+' has deliberate state and no React crash');
    }
    if(!fontOnly){
    {
        const f = await fixture();
        await f.field.click(); await f.field.press('End');
        await f.field.pressSequentially('X', { delay: 60 });
        await f.page.waitForFunction(() => document.querySelector('[data-site-live]').textContent.includes('Saving…'));
        await f.field.pressSequentially('YZ', { delay: 60 });
        assert.equal(await f.field.inputValue(), 'Body copyXYZ');
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Body copyXYZ');
        assert.equal(await f.field.inputValue(), 'Body copyXYZ'); assert.equal(f.log.maxWrites, 1);
        assert.equal(f.log.writes.length, 2);
        await f.checked('typing survives a 400ms acknowledgement while more keys arrive');
    }
    {
        const f = await fixture();
        await f.field.click(); await f.field.press('End'); await f.field.pressSequentially('X', { delay: 30 });
        f.mutate('Accepted agent edit'); await f.notify();
        await f.page.locator('[data-cms-draft-conflict]').waitFor();
        assert.equal(await f.field.inputValue(), 'Body copyX'); assert.equal(f.log.writes.length, 0);
        assert.equal(await f.page.locator('[data-cms="body"]').textContent(), 'Accepted agent edit');
        assert.equal(await f.page.evaluate(() => window.activity.filter((e) => e.action === 'cms_changed').length), 1);
        await f.page.getByRole('button', { name: 'Keep draft', exact: true }).click();
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Body copyX');
        assert.equal(f.log.writes[0].basedOn, 'r1');
        await f.checked('remote edits refresh authority, retain the human draft and emit shared activity');
    }
    {
        const f = await fixture(); f.log.mode = 'conflict';
        await f.field.fill('Rejected stale draft'); await f.field.blur();
        await f.page.locator('[data-retained-site-op]').waitFor();
        await f.page.locator('[data-cms-draft-conflict]').waitFor();
        assert.equal(await f.field.inputValue(), 'Rejected stale draft');
        await f.page.waitForTimeout(700); assert.equal(f.log.writes.length, 1);
        assert.equal(await f.page.locator('[data-cms="body"]').textContent(), 'Accepted agent edit');
        await f.checked('409 retains proposal and never automatically replays');
    }
    {
        const f = await fixture(); f.log.mode = 'unknown';
        await f.field.fill('Committed despite missing acknowledgement'); await f.field.blur();
        await f.page.getByText('Save outcome unknown', { exact: true }).waitFor();
        await f.page.waitForTimeout(700); assert.equal(f.log.writes.length, 1);
        await f.page.getByRole('button', { name: 'Refresh state', exact: true }).click();
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Committed despite missing acknowledgement');
        assert.equal(f.log.writes.length, 1);
        assert.equal(await f.field.inputValue(), 'Committed despite missing acknowledgement');
        await f.checked('unknown save blocks editing until an authoritative read without resubmission');
    }
    {
        const f = await fixture(); const before = f.log.reads;
        f.mutate('Changed while disconnected');
        await f.page.evaluate(() => window.sockets.at(-1).lose());
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Changed while disconnected');
        assert.ok(f.log.reads > before); assert.equal(f.log.auth, 2);
        await f.checked('reconnection acknowledgement refetches even without a change notification');
    }
    {
        const f = await fixture(true);
        await f.page.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: true }); document.dispatchEvent(new Event('visibilitychange')); });
        await f.page.waitForTimeout(100); const before = f.log.reads;
        f.mutate('Changed while hidden');
        await f.page.waitForTimeout(5500); assert.equal(f.log.reads, before);
        await f.page.evaluate(() => { Object.defineProperty(document, 'hidden', { configurable: true, value: false }); document.dispatchEvent(new Event('visibilitychange')); });
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Changed while hidden');
        await f.checked('hidden views pause polling and visibility restoration refetches');
    }
    {
        const f = await fixture(); const before = f.log.reads;
        f.log.readDelay = 1500; await f.notify();
        await f.page.waitForFunction(() => document.querySelector('[data-site-live-metrics]').textContent.includes('Page reads'));
        await f.page.waitForTimeout(80);
        assert.ok(f.log.reads > before);
        await f.field.fill('Newer acknowledged edit'); await f.field.blur();
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'Newer acknowledged edit');
        await f.page.waitForTimeout(1700);
        assert.equal(await f.page.locator('[data-cms="body"]').textContent(), 'Newer acknowledged edit');
        assert.equal(f.log.writes.length, 1);
        await f.checked('an older GET cannot replace the acknowledged POST response');
    }
    {
        const f = await fixture(false, true);
        assert.equal(await f.page.locator('[data-site-editor]').count(), 0);
        assert.equal(f.log.writes.length, 0);
        f.state.page = initial().page; f.state.lane.status = 'running';
        f.mutate('Builder initialized while the view was open'); await f.notify();
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]')?.textContent === 'Builder initialized while the view was open');
        assert.equal(f.log.writes.length, 0);
        await f.checked('queued views initialize only when the server publishes a page');
    }
    {
        const f = await fixture(false, false, 'invalid endpoint');
        await f.page.getByText('Periodic refresh', { exact: true }).waitFor();
        await f.field.fill('HTTP remains usable'); await f.field.blur();
        await f.page.waitForFunction(() => document.querySelector('[data-cms="body"]').textContent === 'HTTP remains usable');
        assert.equal(f.log.auth, 0);
        await f.checked('invalid socket configuration falls back without unmounting the editor');
    }
    }
} catch (error) {
    console.error(JSON.stringify({ log: activeFixture?.log, body: await activeFixture?.page.locator('body').innerText(), fields: await activeFixture?.page.locator('textarea').evaluateAll((fields) => fields.map((field) => ({ value: field.value, disabled: field.disabled }))) }));
    throw error;
} finally { await browser.close(); }
console.log(JSON.stringify(results, null, 2));
