// Drives the `map` benchmark's consumer page in a real headless browser and
// records what it shows. Facts only: App\Lab\Map\MapChecks holds every
// expectation. A wait that runs out is noted and the facts are read anyway, so
// a broken package fails the checks it breaks and no others.
//
//   node lanes/map/driver.mjs <job.json> <result.json>
import { readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { join, resolve, sep } from 'node:path';
import { pathToFileURL } from 'node:url';
import { spawnSync } from 'node:child_process';
import { serveBuilt } from '../screens/static-server.mjs';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, output] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const o = {};
const result = { version: null, engine: null, observations: o, waits: [], page_errors: [], console_errors: [], blocked: [], errors: [],
    coverage: null, browser: null, origin: null, closed: false };
const installed = (name) => JSON.parse(readFileSync(join(job.fixture, 'node_modules', name, 'package.json'), 'utf8')).version;

/** Every tile is drawn here, on loopback: no public tile server is ever asked. */
async function serveTiles(asked) {
    const server = createServer((request, response) => {
        asked.push(request.url);
        response.writeHead(200, { 'content-type': 'image/svg+xml', 'cache-control': 'no-store' });
        response.end(`<svg xmlns="http://www.w3.org/2000/svg" width="256" height="256"><rect width="256" height="256" fill="#dbeafe" stroke="#64748b"/><text x="16" y="32" fill="#64748b" font-family="sans-serif">${request.url.replace(/[^0-9/]/g, '')}</text></svg>`);
    });
    await new Promise((accept, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', accept); });
    return { origin: `http://127.0.0.1:${server.address().port}`, close: () => new Promise((accept) => { server.close(accept); server.closeAllConnections(); }) };
}

const tiles = [];
let site, tileServer, browser, page;
try {
    result.version = installed('@particle-academy/fancy-map');
    result.engine = installed('leaflet');
    o.server = {};
    for (const format of ['esm', 'commonjs']) {
        const ran = spawnSync(job.node, [join(job.fixture, 'ssr.mjs'), format], { cwd: job.fixture, encoding: 'utf8', timeout: job.wait_ms * 6, windowsHide: true });
        try { o.server[format] = JSON.parse(ran.stdout); } catch { o.server[format] = { error: `no result: ${ran.error?.message ?? ran.stderr}` }; }
    }

    site = await serveBuilt(join(job.fixture, 'dist'));
    tileServer = await serveTiles(tiles);
    result.origin = site.origin;
    const { chromium } = await import(pathToFileURL(job.playwright).href);
    browser = await chromium.launch({ headless: true, ...(job.channel ? { channel: job.channel } : {}), ...(job.executablePath ? { executablePath: job.executablePath } : {}) });
    result.browser = browser.version();
    const context = await browser.newContext({ viewport: { width: 1000, height: 620 }, permissions: ['geolocation'], geolocation: { latitude: 0, longitude: 0, accuracy: 12 } });
    page = await context.newPage();
    page.setDefaultTimeout(job.wait_ms);
    page.on('pageerror', (error) => result.page_errors.push(error.message));
    page.on('console', (message) => { if (message.type() === 'error') result.console_errors.push(message.text()); });
    await page.route('**/*', (route) => {
        const { origin } = new URL(route.request().url());
        if (origin === site.origin || origin === tileServer.origin) return route.continue();
        result.blocked.push(route.request().url());
        return route.abort();
    });
    // Counts what the page leaves behind: position watches, and listeners on window and document.
    await page.addInitScript(() => {
        window.__open = { watches: [], started: 0, listeners: 0 };
        const geo = navigator.geolocation;
        const [watch, clear] = [geo.watchPosition.bind(geo), geo.clearWatch.bind(geo)];
        geo.watchPosition = (...args) => { const id = watch(...args); window.__open.started++; window.__open.watches.push(id); return id; };
        geo.clearWatch = (id) => { window.__open.watches = window.__open.watches.filter((w) => w !== id); return clear(id); };
        for (const target of [window, document]) {
            const seen = [];
            const key = (type, fn, options) => seen.findIndex((s) => s[0] === type && s[1] === fn && s[2] === !!(options?.capture ?? options === true));
            const { addEventListener: add, removeEventListener: remove } = target;
            target.addEventListener = function (type, fn, options) {
                if (key(type, fn, options) < 0) { seen.push([type, fn, !!(options?.capture ?? options === true)]); window.__open.listeners++; }
                return add.call(target, type, fn, options);
            };
            target.removeEventListener = function (type, fn, options) {
                const at = key(type, fn, options);
                if (at >= 0) { seen.splice(at, 1); window.__open.listeners--; }
                return remove.call(target, type, fn, options);
            };
        }
    });
    await page.coverage.startJSCoverage({ resetOnNavigation: false });

    // ---- helpers
    const until = async (what, condition, arg) => {
        try { await page.waitForFunction(condition, arg, { timeout: job.wait_ms, polling: 'raf' }); } catch { result.waits.push(what); }
    };
    /** Wait until nothing on the map has moved for ten frames in a row. */
    const settled = (what) => page.evaluate(async (limit) => {
        const facts = () => JSON.stringify([window.__lab.look(), window.__lab.look('#server').pins, window.__lab.track ?? null]);
        const end = performance.now() + limit;
        for (let last = facts(), same = 0; performance.now() < end;) {
            await new Promise(requestAnimationFrame);
            const now = facts();
            same = now === last ? same + 1 : 0;
            last = now;
            if (same === 10) return true;
        }
        return false;
    }, job.wait_ms).then((still) => { if (!still) result.waits.push(`${what}: still moving`); });
    const look = async (what) => { await settled(what); return page.evaluate(() => window.__lab.look()); };
    const set = (patch) => page.evaluate((p) => window.__lab.set(p), patch);
    const cameraAt = (what, lat, lng, zoom) => until(what, ([a, b, z]) => {
        const { camera } = window.__lab.look();
        return camera && Math.abs(camera.center.lat - a) < 0.1 && Math.abs(camera.center.lng - b) < 0.1 && camera.zoom === z;
    }, [lat, lng, zoom]);
    /** A point of the map, in the page. The map box starts 20 px in from the corner. */
    const at = (x, y) => [20 + x, 20 + y];
    const drag = async (from, to) => {
        await page.mouse.move(...from);
        await page.mouse.down();
        await page.mouse.move(...to, { steps: 8 });
        await page.mouse.up();
    };
    const middle = async (id) => page.evaluate((wanted) => {
        const pin = [...document.querySelectorAll('#map [data-map-marker-id]')].find((el) => el.getAttribute('data-map-marker-id') === wanted);
        const rect = pin?.getBoundingClientRect();
        return rect ? [Math.round((rect.left + rect.right) / 2), Math.round((rect.top + rect.bottom) / 2)] : [0, 0];
    }, id);
    /** The tooltip a person sees on hovering a pin. */
    const hover = async (id) => {
        await page.mouse.move(2, 2);
        await until(`${id}: no tooltip`, () => !document.querySelector('#map [role="tooltip"]'));
        await page.mouse.move(...await middle(id));
        await until(`${id}: tooltip`, () => document.querySelector('#map [role="tooltip"]'));
        return page.evaluate(() => [...document.querySelectorAll('#map [role="tooltip"]')].map((el) => el.textContent));
    };
    const shot = (name) => page.screenshot({ path: join(job.out, 'screenshots', `${name}.png`) });
    /** Each scenario starts on a fresh page, so one failure cannot reach the next. */
    const scenario = async (name, start, run) => {
        tiles.length = 0;
        try {
            await page.goto(`${site.origin}/?tiles=${encodeURIComponent(tileServer.origin)}&start=${start}`);
            if (start === 'full') {
                await until(`${name}: map ready`, () => window.__lab?.look().pins.length === 4 && window.__lab.handle());
                await settled(name);
            } else {
                await until(`${name}: page ready`, () => window.__lab?.set);
            }
            o[name] = await run();
        } catch (error) {
            o[name] = null;
            result.errors.push(`${name}: ${error?.message ?? error}`);
        }
    };

    // ---- scenarios
    await scenario('first', 'full', async () => {
        await until('tiles', () => [...document.querySelectorAll('#map img')].filter((img) => img.complete).length >= 8);
        await shot('map');
        return { ...await look('first'), asked: [...tiles].sort(), ...await page.evaluate(() => {
            const root = document.querySelector('#map [data-fancy-map]');
            const box = document.querySelector('#map').getBoundingClientRect();
            return { engine: root.getAttribute('data-fancy-map'), role: root.getAttribute('role'), name: root.getAttribute('aria-label'),
                attribution: root.textContent.includes('Lab tiles'),
                tiles: [...root.querySelectorAll('img')].map((img) => { const r = img.getBoundingClientRect();
                    return { path: new URL(img.src).pathname, left: r.left - box.left, top: r.top - box.top, width: r.width, height: r.height, loaded: img.complete && img.naturalWidth > 0 }; }) };
        }) };
    });

    await scenario('theme', 'full', async () => {
        await set({ selectedId: 'mill' });
        await until('theme: selected', () => window.__lab.look().pins.some((pin) => pin.ring));
        await page.evaluate(() => { window.__elements = [...document.querySelectorAll('#map [data-map-marker-id]')]; });
        const seen = {};
        const before = (await look('theme')).events.length;
        // Only the page's own attributes change here: the map is not told anything.
        for (const [name, data] of Object.entries({ plain: {}, site_light: { palette: 'site' }, site_dark: { palette: 'site', theme: 'dark' },
            own_light: { palette: 'site', pins: 'own' }, own_dark: { palette: 'site', pins: 'own', theme: 'dark' }, plain_again: {} })) {
            await page.evaluate((wanted) => { for (const key of ['palette', 'pins', 'theme']) {
                if (wanted[key]) document.documentElement.dataset[key] = wanted[key]; else delete document.documentElement.dataset[key];
            } }, data);
            seen[name] = (await look(`theme ${name}`)).pins;
            await shot(`theme-${name}`);
        }
        return { seen, told: (await look('theme')).events.length - before,
            same_elements: await page.evaluate(() => window.__elements.length === 4 && window.__elements.every((el) => el.isConnected)) };
    });

    await scenario('pan', 'full', async () => {
        await drag(at(600, 300), at(472, 428));
        await cameraAt('pan', 11.178401873711785, 11.25, 4);
        const panned = await look('pan');
        // A camera the consumer has already seen must still be settable after a pan.
        await set({ view: { center: { lat: 0, lng: 0 }, zoom: 4 } });
        await cameraAt('pan back', 0, 0, 4);
        return { panned, back: await look('pan back') };
    });

    await scenario('zoom', 'full', async () => {
        await page.getByRole('button', { name: 'Zoom in' }).click();
        await cameraAt('zoom', 0, 0, 5);
        return look('zoom');
    });

    await scenario('steer', 'full', async () => {
        await set({ view: { center: { lat: 0, lng: 22.5 }, zoom: 4 } });
        await cameraAt('steer', 0, 22.5, 4);
        const moved = await look('steer');
        await set({ view: { center: { lat: 0, lng: 0 }, zoom: 5 } });
        await cameraAt('steer zoom', 0, 0, 5);
        return { moved, zoomed: await look('steer zoom') };
    });

    await scenario('interrupt', 'full', async () => {
        // Each asks for another camera while the engine is still gliding to zoom 5.
        const seen = {};
        const during = async (name, patch, lat, lng, zoom) => {
            const gliding = await page.evaluate(async ([next, limit]) => {
                window.__lab.set({ view: { center: { lat: 0, lng: 0 }, zoom: 5 } });
                const end = performance.now() + limit;
                while (!document.querySelector('.leaflet-zoom-anim') && performance.now() < end) await new Promise(requestAnimationFrame);
                const found = document.querySelector('.leaflet-zoom-anim') !== null;
                if (next.harbour === undefined) window.__lab.set(next);
                else window.__lab.markers((all) => all.map((m) => (m.id === 'harbour' ? { ...m, position: { lat: 0, lng: next.harbour } } : m)));
                return found;
            }, [patch, job.wait_ms]);
            await cameraAt(`interrupt ${name}`, lat, lng, zoom);
            seen[name] = { gliding, ...await look(`interrupt ${name}`) };
            await set({ fitTo: undefined, view: { center: { lat: 0, lng: 0 }, zoom: 4 } });
            await cameraAt(`interrupt ${name}: back`, 0, 0, 4);
            await settled(`interrupt ${name}: back`);
        };
        await during('view', { view: { center: { lat: 0, lng: 22.5 }, zoom: 4 } }, 0, 22.5, 4);
        await during('fit', { fitTo: [{ lat: 0, lng: 0 }, { lat: 0, lng: 45 }] }, 0, 22.5, 4);
        await set({ follow: 'harbour' });
        await settled('interrupt: following');
        await during('follow', { harbour: 5.625 }, 0, 5.625, 5);
        return seen;
    });

    await scenario('select', 'full', async () => {
        await page.mouse.click(...await middle('mill'));
        await until('select: click', () => window.__lab.look().selected === 'mill');
        const clicked = await look('select click');
        await shot('selected');
        await set({ selectedId: 'lighthouse' });
        await until('select: set', () => window.__lab.look().pins.find((pin) => pin.id === 'lighthouse')?.ring);
        const chosen = await look('select set');
        await page.evaluate(() => window.__lab.markers((all) => all.map((m) => (m.id === 'lighthouse' ? { ...m, icon: 'Z' } : m))));
        await until('select: redrawn', () => window.__lab.look().pins.find((pin) => pin.id === 'lighthouse')?.text === 'Z');
        const redrawn = await look('select redrawn');
        await set({ selectedId: null });
        await until('select: cleared', () => window.__lab.look().pins.every((pin) => !pin.ring));
        return { clicked, chosen, redrawn, cleared: await look('select cleared') };
    });

    await scenario('click', 'full', async () => {
        await page.mouse.click(...at(528, 240));
        await until('click', () => window.__lab.look().events.some(([name]) => name === 'click'));
        return look('click');
    });

    await scenario('drag', 'full', async () => {
        await page.evaluate(() => window.__lab.markers((all) => all.map((m) => (m.id === 'mill' ? { ...m, draggable: true } : m))));
        await settled('drag: made draggable');
        const [x, y] = await middle('mill');
        await drag([x, y], [x + 64, y]);
        await until('drag', () => window.__lab.look().events.some(([name]) => name === 'drag'));
        await page.mouse.move(2, 2); // a hovered pin is drawn larger
        return look('drag');
    });

    await scenario('update', 'full', async () => {
        await page.evaluate(() => window.__lab.markers((all) => [
            ...all.filter((m) => m.id !== 'quarry').map((m) => ({ harbour: { ...m, position: { lat: 0, lng: -22.5 } },
                mill: { ...m, color: '#0f766e' }, lighthouse: { ...m, icon: '7' } })[m.id]),
            { id: 'orchard', position: { lat: 0, lng: 11.25 }, label: 'New Orchard', icon: 'O' },
        ]));
        await until('update', () => window.__lab.look().pins.some((pin) => pin.id === 'orchard'));
        return look('update');
    });

    await scenario('label', 'full', async () => {
        const first = { tooltip: await hover('mill'), pins: (await look('label')).pins };
        await page.evaluate(() => window.__lab.markers((all) => all.map((m) => (m.id === 'mill' ? { ...m, label: 'Blue Mill' } : m))));
        await settled('label: changed');
        return { first, changed: { tooltip: await hover('mill'), pins: (await look('label changed')).pins } };
    });

    await scenario('follow', 'full', async () => {
        await set({ follow: 'harbour' });
        await settled('follow: on');
        const move = (lng) => page.evaluate((to) => window.__lab.markers((all) => all.map((m) => (m.id === 'harbour' ? { ...m, position: { lat: 0, lng: to } } : m))), lng);
        const steps = [];
        for (const lng of [5.625, 11.25]) {
            await move(lng);
            await cameraAt(`follow ${lng}`, 0, lng, 4);
            steps.push(await look(`follow ${lng}`));
        }
        // Positions arriving faster than the camera can glide.
        await page.evaluate(async () => {
            for (const lng of [14.0625, 16.875, 19.6875, 22.5]) {
                window.__lab.markers((all) => all.map((m) => (m.id === 'harbour' ? { ...m, position: { lat: 0, lng } } : m)));
                await new Promise(requestAnimationFrame);
            }
        });
        await cameraAt('follow burst', 0, 22.5, 4);
        steps.push(await look('follow burst'));
        return steps;
    });

    await scenario('position', 'tracked', async () => {
        const read = async (what, lng) => {
            await until(what, (to) => Math.abs((window.__lab.track.position?.lng ?? 999) - to) < 0.001, lng);
            await cameraAt(`${what}: camera`, 0, lng, 4);
            const { pins, camera } = await look(what);
            return page.evaluate((facts) => ({ ...facts, track: window.__lab.track }), { pins, camera });
        };
        const first = await read('position: first', 0);
        await context.setGeolocation({ latitude: 0, longitude: 11.25, accuracy: 7 });
        const moved = await read('position: moved', 11.25);
        const watching = await page.evaluate(() => ({ started: window.__open.started, open: window.__open.watches.length }));
        await set({ mounted: false });
        await until('position: stopped', () => window.__open.watches.length === 0);
        return { first, moved, watching, left_open: await page.evaluate(() => window.__open.watches.length) };
    });

    await scenario('refused', 'empty', async () => {
        await context.clearPermissions();
        await set({ mounted: true, tracked: true });
        await until('refused', () => window.__lab.track?.error);
        const { position, error } = await page.evaluate(() => window.__lab.track);
        return { position, error };
    });

    await scenario('fit', 'full', async () => {
        await set({ view: { center: { lat: 0, lng: 90 }, zoom: 2 } });
        await cameraAt('fit: start', 0, 90, 2);
        await settled('fit: start');
        await set({ fitTo: [{ lat: 0, lng: -22.5 }, { lat: 0, lng: 22.5 }] });
        await cameraAt('fit', 0, 0, 4);
        const fitted = await look('fit');
        await set({ view: { center: { lat: 0, lng: 11.25 }, zoom: 4 } });
        await cameraAt('fit: after', 0, 11.25, 4);
        return { fitted, after: await look('fit after') };
    });

    await scenario('handle', 'full', async () => {
        const start = await page.evaluate(() => {
            window.__heard = 0;
            window.__stop = window.__lab.handle().on('viewchange', () => { window.__heard++; });
            return window.__lab.handle().getView();
        });
        await page.evaluate(() => window.__lab.handle().setView({ center: { lat: 0, lng: 11.25 } }));
        await cameraAt('handle: centre only', 0, 11.25, 4);
        const centred = await look('handle centre');
        const heard = await page.evaluate(() => { window.__stop(); const n = window.__heard; window.__heard = 0; return n; });
        await page.evaluate(() => window.__lab.handle().fitBounds([{ lat: 0, lng: -45 }, { lat: 0, lng: 45 }]));
        await cameraAt('handle: fit', 0, 0, 3);
        return { start, centred, heard, fitted: await look('handle fit'), heard_after_stop: await page.evaluate(() => window.__heard) };
    });

    await scenario('hostile', 'full', async () => {
        const hostile = (n) => ({ id: `x${n}"><img src=x onerror="window.__ran=1">`, position: { lat: 0, lng: 11.25 },
            label: `<img src=x onerror="window.__ran=1"> & "quoted" ${n}`, icon: '<b>' });
        const seen = [];
        for (const n of [1, 2]) {
            const marker = hostile(n);
            await page.evaluate((m) => window.__lab.markers((all) => [...all.slice(0, 4), m]), marker);
            await until(`hostile ${n}`, (id) => window.__lab.look().pins.some((pin) => pin.id === id), marker.id);
            const tooltip = await hover(marker.id);
            await page.mouse.click(...await middle(marker.id));
            await until(`hostile ${n}: selected`, (id) => window.__lab.look().selected === id, marker.id);
            const { pins, selected } = await look(`hostile ${n}`);
            seen.push({ marker, tooltip, selected, pin: pins.find((pin) => pin.id === marker.id) ?? null, pins: pins.length,
                ...await page.evaluate(() => ({ ran: window.__ran ?? null, elements: document.querySelectorAll('#map b, #map img[src="x"], #map script, #map [onerror]').length })) });
        }
        await shot('hostile');
        return seen;
    });

    await scenario('leave', 'empty', async () => {
        const facts = async (what) => {
            const { maps, pins, events } = await look(what);
            return page.evaluate((f) => ({ ...f, engine: document.querySelectorAll('.leaflet-container').length, listeners: window.__open.listeners }),
                { maps, pins: pins.length, events: events.length, failed: events.filter(([name]) => name === 'error') });
        };
        const cycle = async (what) => {
            await set({ mounted: true });
            await until(`${what}: shown`, () => window.__lab.look().pins.length === 4);
            const shown = await facts(`${what} shown`);
            await set({ mounted: false });
            await until(`${what}: gone`, () => !document.querySelector('#map'));
            return { shown, gone: await facts(`${what} gone`) };
        };
        const first = await cycle('leave first');
        // Nothing may still be listening: poke the page as a visitor would.
        await page.setViewportSize({ width: 900, height: 600 });
        await page.mouse.move(...at(300, 200));
        await page.mouse.click(...at(400, 240));
        await page.keyboard.press('+');
        const poked = await facts('leave poked');
        await page.setViewportSize({ width: 1000, height: 620 });
        const second = await cycle('leave second');
        await page.evaluate(() => window.__lab.mountThenLeave());
        const early = await facts('leave early');
        await set({ mounted: true });
        await until('leave: back', () => window.__lab.look().pins.length === 4);
        const back = await facts('leave back');
        // The engine ends a zoom 250 ms after it began; the timer set after it fires after it.
        const zooming = await page.evaluate(async (limit) => {
            const errors = [];
            const heard = (event) => errors.push(event.message);
            window.addEventListener('error', heard);
            window.__lab.set({ view: { center: { lat: 0, lng: 0 }, zoom: 5 } });
            const end = performance.now() + limit;
            while (!document.querySelector('.leaflet-zoom-anim') && performance.now() < end) await new Promise(requestAnimationFrame);
            const gliding = document.querySelector('.leaflet-zoom-anim') !== null;
            window.__lab.set({ mounted: false });
            await new Promise((done) => setTimeout(done, 300));
            window.removeEventListener('error', heard);
            return { gliding, errors };
        }, job.wait_ms);
        return { first, poked, second, early, back, zooming: { ...zooming, ...await facts('leave zooming') } };
    });

    const swapped = async (what) => {
        await until(what, () => window.__lab.look().pins.length === 4);
        const seen = await look(what);
        return page.evaluate((facts) => ({ ...facts, engine: document.querySelectorAll('.leaflet-container').length }), seen);
    };
    await scenario('swap', 'full', async () => {
        await set({ view: { center: { lat: 0, lng: 22.5 }, zoom: 4 } });
        await cameraAt('swap: moved', 0, 22.5, 4);
        await settled('swap: moved');
        await page.evaluate(() => { window.__old = document.querySelector('#map [data-map-marker-id]'); window.__lab.swap(); });
        await until('swap: replaced', () => !window.__old.isConnected);
        await until('swap: camera', () => window.__lab.look().events.filter(([name]) => name === 'ready').length === 2);
        return swapped('swap');
    });
    await scenario('swap_early', 'empty', async () => {
        // Once as the page's first map, once when the engine has already run.
        await page.evaluate(() => window.__lab.mountThenSwap());
        const loading = await swapped('swap early: loading');
        await set({ mounted: false });
        await until('swap early: gone', () => !document.querySelector('#map'));
        await page.evaluate(() => window.__lab.mountThenSwap());
        return { loading, loaded: await swapped('swap early: loaded') };
    });

    await scenario('hydrate', 'empty', async () => {
        await page.evaluate((html) => window.__lab.hydrate(html), o.server.esm.html ?? '');
        await until('hydrate', () => window.__lab.look('#server').pins.length === 4);
        await settled('hydrate');
        return page.evaluate(() => ({ ...window.__lab.hydrated(), pins: window.__lab.look('#server').pins }));
    });
} catch (error) {
    result.errors.push(String(error?.stack ?? error));
} finally {
    if (page) {
        try {
            const dist = resolve(job.fixture, 'dist');
            result.coverage = loadedPackages(await page.coverage.stopJSCoverage(), { resolveScript: (url) => {
                const file = resolve(dist, '.' + new URL(url).pathname);
                return file.startsWith(dist + sep) ? file : null;
            } });
        } catch (error) { result.errors.push(`coverage: ${error.message}`); }
    }
    try {
        await browser?.close();
        await site?.close();
        await tileServer?.close();
        result.closed = Boolean(browser && !browser.isConnected() && site && tileServer);
    } catch (error) { result.errors.push(`close: ${error.message}`); }
    writeFileSync(output, JSON.stringify(result, null, 1));
}
