import { createHash } from 'node:crypto';
import { createServer } from 'node:http';
import { Session } from 'node:inspector';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { dirname, extname, resolve, sep } from 'node:path';
import { pathToFileURL, fileURLToPath } from 'node:url';

const job = JSON.parse(await readFile(process.argv[2], 'utf8'));
const directory = dirname(process.argv[2]);
const result = { php: JSON.parse(await readFile(resolve(directory, 'php-result.json'), 'utf8')), node: {}, browser: {}, console_errors: [], external_requests: [], errors: [] };
let browser, server;
try {
  const spec = JSON.parse(await readFile(job.saved, 'utf8'));
  const moduleFile = resolve(job.fixture.dir, 'source/dist/index.js');
  const session = new Session();
  session.connect();
  const post = (method, params = {}) => new Promise((accept, reject) => session.post(method, params, (error, result) => error ? reject(error) : accept(result)));
  await post('Profiler.enable');
  await post('Profiler.startPreciseCoverage', { callCount: true, detailed: false });
  const { render, TemplateError } = await import(pathToFileURL(moduleFile).href);
  await post('Profiler.takePreciseCoverage'); // Imports alone earn no expression credit.
  const document = render(spec.template, spec.data, spec.options);
  spec.template.document.children[0].props = { href: '{{ title }}' };
  let refused = null, renderedUnsafe = false;
  try { render(spec.template, spec.data, spec.options); renderedUnsafe = true; }
  catch (error) { if (!(error instanceof TemplateError)) throw error; refused = { code: error.code, path: error.path }; }
  const expression = [];
  const expressionRoot = resolve(job.fixture.dir, 'source/node_modules/@particle-academy/fancy-expr') + sep;
  for (const script of (await post('Profiler.takePreciseCoverage')).result) {
    if (!script.url.startsWith('file:')) continue;
    const file = fileURLToPath(script.url);
    const functions = script.functions.filter(fn => fn.functionName && fn.ranges.some(range => range.count > 0));
    if (file.startsWith(expressionRoot) && functions.length) expression.push({ file,
      sha256: createHash('sha256').update(await readFile(file)).digest('hex'), functions: functions.map(fn => fn.functionName) });
  }
  await post('Profiler.stopPreciseCoverage');
  session.disconnect();
  result.node = { document, refused, rendered_unsafe: renderedUnsafe,
    expression,
    loaded: { file: moduleFile, sha256: createHash('sha256').update(await readFile(moduleFile)).digest('hex') } };
  const dist = resolve(job.fixture.dir, 'browser/dist');
  server = createServer(async (request, response) => {
    try {
      const url = new URL(request.url, 'http://127.0.0.1');
      if (url.pathname === '/filled.json') { response.setHeader('Content-Type', 'application/json'); response.end(JSON.stringify({ php: result.php.document, node: result.node.document })); return; }
      const file = resolve(dist, '.' + (url.pathname === '/' ? '/index.html' : decodeURIComponent(url.pathname)));
      if (!file.startsWith(dist + sep)) { response.writeHead(403).end(); return; }
      response.setHeader('Content-Type', ({ '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.woff2': 'font/woff2', '.svg': 'image/svg+xml' })[extname(file)] ?? 'application/octet-stream');
      response.end(await readFile(file));
    } catch { response.writeHead(404).end(); }
  });
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
  const origin = `http://127.0.0.1:${server.address().port}`;
  const { chromium } = await import(pathToFileURL(resolve(job.playwright)).href);
  browser = await chromium.launch({ headless: true, ...(job.executablePath ? { executablePath: job.executablePath } : {}) });
  const context = await browser.newContext({ viewport: { width: job.width, height: job.height } });
  try {
    await context.route('**/*', route => { const url = route.request().url(); if (url.startsWith(origin + '/') || url.startsWith('data:')) return route.continue(); result.external_requests.push(url); return route.abort(); });
    const page = await context.newPage();
    page.setDefaultTimeout(job.ready_timeout);
    page.on('console', message => { if (message.type() === 'error' && result.console_errors.length < job.max_console_entries) result.console_errors.push(message.text()); });
    page.on('pageerror', error => { if (result.console_errors.length < job.max_console_entries) result.console_errors.push(error.message); });
    await page.goto(origin, { waitUntil: 'networkidle' });
    await page.locator('[data-runtime="node"] svg').waitFor();
    await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    for (const runtime of ['php', 'node']) {
      result.browser[runtime] = await page.locator(`[data-runtime="${runtime}"]`).evaluate((root, sampleCount) => {
        const svg = root.querySelector('[data-observed-chart] svg');
        const texts = [...svg.querySelectorAll('text')].filter(text => ['Alpha', 'Missing', 'Zero', 'Delta'].includes(text.textContent));
        const centre = element => { const box = element.getBoundingClientRect(); return { x: box.x + box.width / 2, y: box.y + box.height / 2 }; };
        const paths = [...svg.querySelectorAll('path[fill="none"]')];
        const samples = paths.flatMap(path => {
          const length = path.getTotalLength();
          return length > 0 ? Array.from({ length: sampleCount }, (_, index) => {
            const point = path.getPointAtLength(length * index / (sampleCount - 1));
            const screen = new DOMPoint(point.x, point.y).matrixTransform(path.getScreenCTM());
            return { x: screen.x, y: screen.y };
          }) : [];
        });
        return { title: root.querySelector('[data-observed-title]')?.textContent,
          strong: [...root.querySelectorAll('[data-observed-markdown] strong')].map(node => node.textContent),
          markdown_text: root.querySelector('[data-observed-markdown]')?.textContent.trim(),
          unsafe_elements: root.querySelectorAll('[data-observed-markdown] not, [data-observed-markdown] script, [data-observed-markdown] img').length,
          chart: { labels: texts.map(text => text.textContent), label_x: texts.map(text => new DOMPoint(Number(text.getAttribute('x') ?? 0), Number(text.getAttribute('y') ?? 0)).matrixTransform(text.getScreenCTM()).x),
            dots: [...svg.querySelectorAll('circle')].map(centre), paths: paths.map(path => path.getAttribute('d')), path_samples: samples,
            text: svg.textContent, accessible: svg.getAttribute('aria-label') ?? root.querySelector('[data-observed-chart]')?.textContent } };
      }, job.path_samples);
      result.browser[runtime].chart.accessible = await page.locator(`[data-runtime="${runtime}"] [data-observed-chart]`).ariaSnapshot();
    }
    await mkdir(resolve(directory, 'screenshots'), { recursive: true });
    await page.screenshot({ path: resolve(directory, 'screenshots', `saved-${job.width}.png`), fullPage: true });
  } finally { await context.close(); }
} catch (error) { result.errors.push(error.stack ?? String(error)); process.exitCode = 1; }
finally {
  try { await browser?.close(); } catch (error) { result.errors.push('Browser shutdown: ' + error.message); process.exitCode = 1; }
  if (server) await new Promise(resolve => server.close(resolve));
  await writeFile(process.argv[3], JSON.stringify(result, null, 2));
}
