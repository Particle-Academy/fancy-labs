import {readFile, writeFile, stat} from 'node:fs/promises';
import {createServer} from 'node:http';
import {createConnection} from 'node:net';
import {createHash} from 'node:crypto';
import path from 'node:path';
import {pathToFileURL} from 'node:url';

const job = JSON.parse(await readFile(process.argv[2], 'utf8'));
const spec = JSON.parse(await readFile(job.scenarios, 'utf8'));
const result = {schema: 'flabs.pwa-lifecycle.v1', console_errors: [], external_requests: [], request_failures: [], errors: []};
const directory = path.resolve(job.fixture.dir);
let active = 'build-a', holdWorker = true, pending = [], browser, server, origin, port;
let requests = 0;
const hash = (bytes) => createHash('sha256').update(bytes).digest('hex');
const pause = () => new Promise((resolve) => setTimeout(resolve, job.settle_ms));
const bounded = (list, value, maximum) => {
  if (list.length < maximum) list.push(value);
  else if (!result.errors.includes('Evidence collection bound exceeded')) result.errors.push('Evidence collection bound exceeded');
};
async function serve(request, response) {
  try {
    const pathname = decodeURIComponent(new URL(request.url, 'http://127.0.0.1').pathname);
    if (pathname === '/sw.js' && holdWorker) { pending.push([request, response]); return; }
    if (pathname === '/favicon.ico') { response.writeHead(204); response.end(); return; }
    const base = path.join(directory, active);
    const file = path.resolve(base, pathname === '/' ? 'index.html' : '.' + pathname);
    if (!file.startsWith(base + path.sep) || !(await stat(file)).isFile()) { response.writeHead(404); response.end(); return; }
    const body = await readFile(file);
    const contentType = {'.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.json': 'application/json', '.webmanifest': 'application/manifest+json'}[path.extname(file)] ?? 'application/octet-stream';
    response.writeHead(200, {'Content-Type': contentType, 'Cache-Control': 'no-store', ETag: '"' + hash(body) + '"'});
    response.end(request.method === 'HEAD' ? undefined : body);
  } catch { response.writeHead(404); response.end(); }
}
function releaseWorker() {
  holdWorker = false;
  const queued = pending;
  pending = [];
  for (const [request, response] of queued) void serve(request, response);
}
async function newContext() {
  const context = await browser.newContext({viewport: {width: job.width, height: job.height}, serviceWorkers: 'allow'});
  context.on('request', (request) => {
    requests++;
    if (requests > job.max_requests && !result.errors.includes('Request bound exceeded')) result.errors.push('Request bound exceeded');
    const url = request.url();
    if (!url.startsWith(origin + '/') && !/^(data:|about:)/.test(url)) bounded(result.external_requests, url, job.max_console_entries);
  });
  context.on('requestfailed', (request) => bounded(result.request_failures,
    {url: request.url(), error: request.failure()?.errorText}, job.max_console_entries));
  context.on('page', (page) => {
    page.on('pageerror', (error) => bounded(result.console_errors, error.message, job.max_console_entries));
    page.on('console', (message) => { if (message.type() === 'error') bounded(result.console_errors, message.text(), job.max_console_entries); });
    page.setDefaultTimeout(job.ready_timeout);
  });
  // Refuse candidate-initiated external traffic; the host needs only its own origin.
  await context.route('**/*', async (route) => {
    const url = route.request().url();
    if (url.startsWith(origin + '/') || /^(data:|about:)/.test(url)) await route.continue();
    else await route.abort('blockedbyclient');
  });
  return context;
}
async function open(context) {
  const page = await context.newPage();
  let navigations = -1;
  page.on('framenavigated', (frame) => { if (frame === page.mainFrame()) navigations++; });
  await page.goto(origin + '/');
  await page.waitForFunction(() => window.__pwa?.ready === true);
  return {page, count: () => navigations};
}
async function controlled(page) {
  await page.waitForFunction(() => navigator.serviceWorker.controller !== null && window.__pwa?.registered === true);
  await pause();
}
async function read(page) {
  return page.evaluate(() => ({build: window.__pwa?.build, controlled: navigator.serviceWorker.controller !== null,
    worker_waiting: window.__pwa?.waiting, update_available: window.__pwa?.updateAvailable,
    input_after: document.querySelector('#draft')?.value}));
}
try {
  for (const key of ['ready_timeout', 'settle_ms', 'width', 'height', 'max_console_entries', 'max_requests']) {
    if (!Number.isSafeInteger(job[key]) || job[key] < 1) throw new Error('Invalid PWA driver bound: ' + key);
  }
  const aWorker = await readFile(path.join(directory, 'build-a', 'sw.js'));
  const bWorker = await readFile(path.join(directory, 'build-b', 'sw.js'));
  const manifests = await Promise.all(['build-a', 'build-b'].map(async (build) => JSON.parse(await readFile(path.join(directory, build, 'manifest.webmanifest'), 'utf8'))));
  result.plugin = {manifest: manifests.every((m) => m.name === 'PWA lifecycle consumer'), worker: aWorker.length > 0 && bWorker.length > 0,
    distinct_workers: hash(aWorker) !== hash(bWorker), worker_hashes: [hash(aWorker), hash(bWorker)]};
  server = createServer((request, response) => { void serve(request, response); });
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
  port = server.address().port;
  origin = 'http://127.0.0.1:' + port;
  const {chromium} = await import(pathToFileURL(job.playwright).href);
  browser = await chromium.launch({headless: true, ...(job.executablePath ? {executablePath: job.executablePath} : {})});

  // A controlled response barrier, not a race with initial service-worker installation.
  const firstContext = await newContext();
  const first = await open(firstContext);
  await first.page.locator('#draft').fill(spec.draft);
  releaseWorker();
  await controlled(first.page);
  result.first = {...await read(first.page), navigations: first.count()};
  let before = first.count();
  active = 'build-b';
  await first.page.evaluate(() => window.__pwa.check());
  await first.page.waitForFunction(() => window.__pwa?.waiting === true && window.__pwa.updateAvailable === true);
  await pause();
  result.waiting = {...await read(first.page), navigations: first.count() - before};
  before = first.count();
  await first.page.locator('#accept').click();
  await first.page.waitForFunction(() => window.__pwa?.build === 'build-b');
  await controlled(first.page);
  result.accepted = {...await read(first.page), navigations: first.count() - before};

  await firstContext.setOffline(true);
  const offline = await open(firstContext);
  await controlled(offline.page);
  result.offline = {...await read(offline.page), opened: true};
  await firstContext.setOffline(false);
  await firstContext.close();

  active = 'build-a';
  const tabsContext = await newContext();
  const one = await open(tabsContext);
  await controlled(one.page);
  const two = await open(tabsContext);
  await controlled(two.page);
  const tabs = [one, two];
  const starts = tabs.map((tab) => tab.count());
  const beforeBuilds = await Promise.all(tabs.map(async (tab) => (await read(tab.page)).build));
  active = 'build-b';
  await one.page.evaluate(() => window.__pwa.check());
  await Promise.all(tabs.map((tab) => tab.page.waitForFunction(() => window.__pwa?.waiting === true && window.__pwa.updateAvailable === true)));
  await pause();
  const waiting = await Promise.all(tabs.map(async (tab) => (await read(tab.page)).worker_waiting));
  const beforeNavigations = tabs.map((tab, index) => tab.count() - starts[index]);
  const acceptedStarts = tabs.map((tab) => tab.count());
  await one.page.locator('#accept').click();
  await Promise.all(tabs.map((tab) => tab.page.waitForFunction(() => window.__pwa?.build === 'build-b')));
  await Promise.all(tabs.map((tab) => controlled(tab.page)));
  result.tabs = {before: beforeBuilds, after: await Promise.all(tabs.map(async (tab) => (await read(tab.page)).build)),
    before_navigations: beforeNavigations, waiting, navigations: tabs.map((tab, index) => tab.count() - acceptedStarts[index])};
  await tabsContext.close();
} catch (error) { result.errors.push(error.message); }
finally {
  try { if (browser) await browser.close(); } catch { result.errors.push('Owned browser did not close'); }
  if (server) {
    try {
      releaseWorker();
      const closed = new Promise((resolve, reject) => server.close((error) => error ? reject(error) : resolve()));
      server.closeAllConnections();
      await closed;
      const refused = await new Promise((resolve) => {
        const socket = createConnection({host: '127.0.0.1', port});
        socket.once('connect', () => { socket.destroy(); resolve(false); });
        socket.once('error', (error) => resolve(error.code === 'ECONNREFUSED'));
      });
      if (!refused) result.errors.push('Owned loopback port did not close');
      result.cleanup = {server_closed: refused, browser_closed: true};
    } catch { result.errors.push('Owned loopback server did not close'); }
  }
  await writeFile(process.argv[3], JSON.stringify(result, null, 2) + '\n');
}
if (result.errors.length) process.exitCode = 1;
