import fs from 'node:fs';
import http from 'node:http';
import net from 'node:net';
import path from 'node:path';
import { createHash } from 'node:crypto';
import { pathToFileURL, fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';

const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
const closed = (port, timeout) => new Promise(resolve => {
    const socket = net.createConnection({ host: '127.0.0.1', port });
    socket.setTimeout(timeout, () => { socket.destroy(); resolve(false); });
    socket.once('connect', () => { socket.destroy(); resolve(false); });
    socket.once('error', error => { socket.destroy(); resolve(error.code === 'ECONNREFUSED'); });
});

export async function capture(job, resultFile) {
    for (const key of ['step_timeout_ms', 'total_timeout_ms', 'stop_timeout_ms', 'poll_ms', 'max_error_chars', 'max_coverage_bytes', 'max_requests', 'max_response_bytes']) {
        if (!Number.isSafeInteger(job.bounds?.[key]) || job.bounds[key] < 1) throw new Error('Invalid audio consumer bound: ' + key);
    }
    const run = path.resolve(job.run_dir), project = path.resolve(job.fixture.dir);
    for (const folder of [run, project]) {
        if (fs.realpathSync(folder).toLowerCase() !== folder.toLowerCase()) throw new Error('The audio consumer needs its own physical directories.');
    }
    if (fs.existsSync(resultFile)) throw new Error('Original audio evidence is preserved.');
    const packageDir = path.join(project, 'node_modules/@particle-academy/fancy-audio');
    const result = { schema: 'flabs.audio-consumer.v1', errors: [], requests: [], cleanup: { browser_closed: false, server_closed: false } };
    let server, browserServer, browser, page, timer, address;
    const cleanupBound = async task => {
        let stop;
        try {
            return await Promise.race([task(), new Promise((_, reject) => { stop = setTimeout(() => reject(new Error('The configured audio cleanup deadline was reached.')), job.bounds.stop_timeout_ms); })]);
        } finally { clearTimeout(stop); }
    };
    const until = async (label, probe) => {
        const end = Date.now() + job.bounds.step_timeout_ms;
        while (Date.now() < end) {
            if (await probe()) return;
            await delay(job.bounds.poll_ms);
        }
        throw new Error('The audio consumer deadline was reached waiting for ' + label + '.');
    };
    try {
        const { chromium } = await import(pathToFileURL(job.playwright).href);
        result.ssr = { browser_globals: ['window', 'document', 'AudioContext', 'AudioWorkletNode'].filter(name => name in globalThis), imports: [] };
        for (const [name, file] of [['core', 'index.js'], ['analysis', 'analysis.js'], ['modulate', 'modulate.js']]) {
            await import(pathToFileURL(path.join(packageDir, 'dist', file)).href);
            result.ssr.imports.push(name);
        }
        server = http.createServer((request, response) => {
            try {
                if (result.requests.length >= job.bounds.max_requests) throw new Error('The audio host request bound was exceeded.');
                const pathname = new URL(request.url, 'http://127.0.0.1').pathname;
                let bytes, type = 'text/javascript', expected;
                if (pathname === '/') {
                    bytes = Buffer.from('<!doctype html><meta charset="utf-8"><title>Generated audio consumer</title><button id="active">Start generated tone</button><button id="late">Check late stream</button><script type="module" src="/page.mjs"></script>');
                    type = 'text/html';
                } else if (pathname === '/favicon.ico') { response.writeHead(204).end(); return; }
                else if (pathname === '/page.mjs') {
                    bytes = fs.readFileSync(path.join(project, 'page.mjs')); expected = job.fixture.page_sha256;
                } else if (pathname.startsWith('/dist/') && Object.hasOwn(job.fixture.modules, pathname.slice(1))) {
                    bytes = fs.readFileSync(path.join(packageDir, pathname.slice(1))); expected = job.fixture.modules[pathname.slice(1)];
                } else { response.writeHead(404).end(); return; }
                if (bytes.length > job.bounds.max_response_bytes || (expected && sha256(bytes) !== expected)) throw new Error('Served audio bytes differ from the verified candidate or exceed the configured bound.');
                result.requests.push({ path: pathname, sha256: sha256(bytes), bytes: bytes.length });
                response.writeHead(200, { 'Content-Type': type + '; charset=utf-8', 'Cache-Control': 'no-store',
                    'Content-Security-Policy': "default-src 'none'; script-src 'self'; worker-src 'self'; connect-src 'self'; media-src 'self' blob:; style-src 'self'" });
                response.end(bytes);
            } catch (error) { result.errors.push(error.message.slice(0, job.bounds.max_error_chars)); response.writeHead(500).end(); }
        });
        await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
        address = server.address();
        result.origin = 'http://127.0.0.1:' + address.port;
        const main = async () => {
            browserServer = await chromium.launchServer({ headless: true, timeout: job.bounds.step_timeout_ms, args: ['--disable-dev-shm-usage'] });
            result.browser_pid = browserServer.process().pid;
            browser = await chromium.connect(browserServer.wsEndpoint(), { timeout: job.bounds.step_timeout_ms });
            const context = await browser.newContext();
            await context.route('**/*', async route => {
                if (new URL(route.request().url()).origin !== result.origin) {
                    result.errors.push('The generated audio host attempted an external request.'); await route.abort();
                } else await route.continue();
            });
            page = await context.newPage();
            page.setDefaultTimeout(job.bounds.step_timeout_ms);
            page.on('pageerror', error => result.errors.push(error.message.slice(0, job.bounds.max_error_chars)));
            page.on('console', message => { if (message.type() === 'error') result.errors.push(message.text().slice(0, job.bounds.max_error_chars)); });
            const cdp = await context.newCDPSession(page);
            await cdp.send('Profiler.enable');
            await cdp.send('Profiler.startPreciseCoverage', { callCount: true, detailed: true });
            await page.goto(result.origin, { waitUntil: 'load' });
            await page.waitForFunction(() => window.ready === true);
            await page.click('#active');
            await page.evaluate(() => window.pending);
            await until('worklet frames', () => page.evaluate(() => window.audioConsumer.readActive().frames >= 20));
            result.worklet = await page.evaluate(() => window.audioConsumer.readActive());
            const stopped = await page.evaluate(() => window.audioConsumer.stopActive());
            result.worklet.bands_after = stopped.bands_after;
            delete stopped.bands_after;
            result.tracks = [stopped];
            await page.click('#late');
            await page.evaluate(() => window.pending);
            await until('late track release', () => page.evaluate(() => window.audioConsumer.readLate().after.every(track => track.state === 'ended')));
            result.tracks.push(await page.evaluate(() => window.audioConsumer.readLate()));
            Object.assign(result, await page.evaluate(() => window.audioConsumer.offline()));
            result.errors.push(...await page.evaluate(() => window.audioConsumer.errors));
            const coverage = await cdp.send('Profiler.takePreciseCoverage');
            await cdp.send('Profiler.stopPreciseCoverage');
            const bytes = JSON.stringify(coverage);
            if (Buffer.byteLength(bytes) > job.bounds.max_coverage_bytes) throw new Error('The audio coverage exceeds its configured bound.');
            fs.writeFileSync(path.join(run, 'audio-coverage.json'), bytes, { flag: 'wx' });
        };
        await Promise.race([main(), new Promise((_, reject) => { timer = setTimeout(() => reject(new Error('The configured total audio deadline was reached.')), job.bounds.total_timeout_ms); })]);
    } catch (error) { result.errors.push(error.message.slice(0, job.bounds.max_error_chars)); }
    finally {
        clearTimeout(timer);
        try { if (page && !page.isClosed()) await cleanupBound(() => page.evaluate(() => window.audioConsumer?.cleanup())); }
        catch (error) { result.errors.push('Audio page cleanup: ' + error.message.slice(0, job.bounds.max_error_chars)); }
        try {
            if (browser) await cleanupBound(() => browser.close());
            if (browserServer) {
                await cleanupBound(() => browserServer.close());
            }
            result.cleanup.browser_closed = !browserServer || browserServer.process().exitCode !== null;
        } catch (error) {
            result.errors.push(error.message.slice(0, job.bounds.max_error_chars));
            if (browserServer) await browserServer.kill();
        }
        if (server) {
            server.closeAllConnections();
            await new Promise(resolve => server.close(resolve));
            result.cleanup.server_closed = address ? await closed(address.port, job.bounds.stop_timeout_ms) : true;
        } else result.cleanup.server_closed = true;
        fs.writeFileSync(resultFile, JSON.stringify(result), { flag: 'wx' });
    }
    return result.errors.length === 0 ? 0 : 1;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try { process.exitCode = await capture(JSON.parse(fs.readFileSync(process.argv[2], 'utf8')), process.argv[3]); }
    catch (error) { process.stderr.write(error.stack + '\n'); process.exitCode = 1; }
}
