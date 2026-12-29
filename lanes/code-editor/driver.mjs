import {readFile, writeFile, stat} from 'node:fs/promises';
import {createServer} from 'node:http';
import {createHash} from 'node:crypto';
import {execFile} from 'node:child_process';
import {promisify} from 'node:util';
import path from 'node:path';
import {pathToFileURL} from 'node:url';

const job = JSON.parse(await readFile(process.argv[2], 'utf8'));
const spec = JSON.parse(await readFile(job.scenarios, 'utf8'));
const result = {nonce: job.nonce, candidate: job.fixture.candidate, driver_sha256: createHash('sha256').update(await readFile(new URL(import.meta.url))).digest('hex'), browsers: {}, not_tested: spec.not_tested, console_errors: [], external_requests: [], errors: []};
function diagnostic(key, message) {
  if (result[key].length < job.max_console_entries) result[key].push(message);
  else if (!result.errors.includes('Browser diagnostics exceeded the configured entry bound.')) result.errors.push('Browser diagnostics exceeded the configured entry bound.');
}
let server;
const browserHandles = [];
const root = path.resolve(job.fixture.dir, 'dist');
const frames = page => page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
const snapshot = page => page.locator('textarea').evaluate(ta => ({text: ta.value, selection: [ta.selectionStart, ta.selectionEnd]}));
const compact = value => ({bytes: Buffer.byteLength(value.text), sha256: createHash('sha256').update(value.text).digest('hex'), selection: value.selection});
try {
  server = createServer(async (req, res) => {
    try {
      const pathname = decodeURIComponent(new URL(req.url, 'http://127.0.0.1').pathname);
      if (pathname === '/favicon.ico') { res.writeHead(204); res.end(); return; }
      const file = path.resolve(root, pathname === '/' ? 'index.html' : '.' + pathname);
      if (!file.startsWith(root + path.sep) || !(await stat(file)).isFile()) { res.writeHead(404); res.end(); return; }
      res.writeHead(200, {'Content-Type': {'.html':'text/html', '.js':'text/javascript', '.css':'text/css', '.json':'application/json'}[path.extname(file)] ?? 'application/octet-stream', 'Cache-Control':'no-store'});
      res.end(await readFile(file));
    } catch { res.writeHead(404); res.end(); }
  });
  await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
  const origin = 'http://127.0.0.1:' + server.address().port;
  const playwright = await import(pathToFileURL(job.playwright).href);
  for (const engine of spec.browsers) {
    const browser = await playwright[engine].launch({headless: true});
    browserHandles.push(browser);
    const context = await browser.newContext({viewport: {width: job.width, height: job.height}});
    const observed = result.browsers[engine] = {edits: {}, caret: {}, large: {}};
    try {
      await context.route('**/*', async route => {
        if (new URL(route.request().url()).origin === origin) await route.continue();
        else { diagnostic('external_requests', route.request().url()); await route.abort(); }
      });
      const page = await context.newPage();
      page.setDefaultTimeout(job.ready_timeout);
      page.on('pageerror', error => diagnostic('console_errors', engine + ': ' + error.message));
      page.on('console', msg => { if (msg.type() === 'error') diagnostic('console_errors', engine + ': ' + msg.text()); });
      await page.goto(origin);
      await page.waitForFunction(() => window.__editor);
      async function open(text, wrap = false, height = 400) {
        const stamp = await page.evaluate(input => window.__editor.open(input), {text, wrap, height});
        await page.waitForFunction(({text, stamp}) => document.querySelector('[data-editor-generation]')?.dataset.editorGeneration === String(stamp) && document.querySelector('textarea')?.value === text, {text, stamp});
        await frames(page);
      }
      for (const item of spec.edits) {
        await open(item.text.slice(0, -1));
        await page.locator('textarea').focus();
        await page.keyboard.press('Control+End');
        await page.keyboard.type(item.text.slice(-1));
        await frames(page);
        await page.locator('textarea').evaluate((ta, selection) => { ta.focus(); ta.setSelectionRange(...selection); }, item.selection);
        const states = {before: await snapshot(page)};
        await page.keyboard.press(item.key); await frames(page); states.after = await snapshot(page);
        await page.keyboard.press('Control+z'); await frames(page); states.undo = await snapshot(page);
        await page.keyboard.press(engine === 'webkit' ? 'Control+Shift+Z' : 'Control+y'); await frames(page); states.redo = await snapshot(page);
        observed.edits[item.id] = states;
      }
      const long = Array.from({length: job.long_lines}, (_, i) => 'line ' + i + ' ' + 'a long tail '.repeat(25)).join('\n');
      for (const wrap of [false, true]) for (const operation of ['enter', 'tab']) {
        await open(long, wrap);
        await page.locator('textarea').focus();
        await page.keyboard.press('Control+End');
        await page.keyboard.type('x');
        for (let i = 0; i < (operation === 'enter' ? 6 : 2); i++) await page.keyboard.press(operation === 'enter' ? 'Enter' : 'Tab');
        await frames(page);
        observed.caret[(wrap ? 'wrap' : 'nowrap') + '-' + operation] = await page.locator('textarea').evaluate(ta => {
          const panel = document.querySelector('[data-fancy-code-panel]');
          const gutter = document.querySelector('[data-fancy-code-gutter]');
          const cs = getComputedStyle(ta), mirror = document.createElement('div'), marker = document.createElement('span');
          for (const key of ['font', 'lineHeight', 'padding', 'whiteSpace', 'overflowWrap', 'letterSpacing', 'tabSize']) mirror.style[key] = cs[key];
          Object.assign(mirror.style, {position:'absolute', top:'0', left:'0', width:ta.offsetWidth+'px', visibility:'hidden', boxSizing:'border-box'});
          mirror.append(ta.value.slice(0, ta.selectionEnd)); marker.textContent = '\u200b'; mirror.append(marker, ta.value.slice(ta.selectionEnd) + '\n');
          ta.parentNode.append(mirror);
          const r = marker.getBoundingClientRect(), b = panel.getBoundingClientRect(); mirror.remove();
          return {marker:{top:r.top,bottom:r.bottom,left:r.left}, visible:{top:Math.max(0,b.top),bottom:Math.min(innerHeight,b.bottom),left:b.left+(gutter?.offsetWidth??0),right:Math.min(innerWidth,b.right)},
            selection:[ta.selectionStart,ta.selectionEnd], scroll:{top:panel.scrollTop,left:panel.scrollLeft}, wrap:cs.whiteSpace, scroll_height:panel.scrollHeight, client_height:panel.clientHeight};
        });
        observed.caret[(wrap ? 'wrap' : 'nowrap') + '-' + operation].edit = compact(await snapshot(page));
      }
      const block = 'plain text line 0123456789\n';
      const text = block.repeat(Math.ceil(spec.large_bytes / block.length)).slice(0, spec.large_bytes);
      let start = performance.now(); await open(text); observed.large.timings_ms = {open: performance.now() - start};
      await page.locator('textarea').focus(); await page.keyboard.press('Control+End'); await frames(page);
      observed.large.before = compact(await snapshot(page));
      start = performance.now(); await page.keyboard.press('Enter'); await frames(page); observed.large.after = compact(await snapshot(page)); observed.large.timings_ms.enter = performance.now() - start;
      start = performance.now(); await page.keyboard.press('Control+z'); await frames(page); observed.large.undo = compact(await snapshot(page)); observed.large.timings_ms.undo = performance.now() - start;
      observed.renderer_memory = {status: 'not_supported', reason: 'Renderer process memory is observed through Chromium CDP; WebKit has no equivalent here.'};
      if (engine === 'chromium') {
        let cdp, browserCdp;
        try {
          cdp = await context.newCDPSession(page);
          browserCdp = await browser.newBrowserCDPSession();
          async function memory() {
            await cdp.send('HeapProfiler.collectGarbage');
            const processes = (await browserCdp.send('SystemInfo.getProcessInfo')).processInfo.filter(item => item.type === 'renderer');
            if (!processes.length || processes.some(item => !Number.isSafeInteger(item.id) || item.id <= 0)) throw new Error('Renderer process ids unavailable.');
            const ids = processes.map(item => item.id);
            let values, metric;
            if (process.platform === 'win32') {
              const shell = path.join(process.env.SystemRoot, 'System32/WindowsPowerShell/v1.0/powershell.exe');
              const output = await promisify(execFile)(shell, ['-NoProfile', '-NonInteractive', '-Command', '(Get-Process -Id ' + ids.join(',') + ' -ErrorAction Stop).PrivateMemorySize64'], {windowsHide: true, timeout: job.ready_timeout});
              values = output.stdout.trim().split(/\s+/).map(Number); metric = 'private_bytes';
            } else if (process.platform === 'linux') {
              values = await Promise.all(ids.map(async id => {
                const status = await readFile('/proc/' + id + '/status', 'utf8');
                return Number(status.match(/^VmRSS:\s+(\d+) kB$/m)?.[1]) * 1024;
              })); metric = 'resident_bytes';
            } else throw new Error('Renderer process metric unavailable on this platform.');
            if (values.length !== ids.length || values.some(value => !Number.isFinite(value) || value <= 0)) throw new Error('Renderer process metric unavailable.');
            return {metric, bytes: values.reduce((sum, value) => sum + value, 0), processes: ids.map((pid, i) => ({pid, bytes: values[i]}))};
          }
          const line = ' '.repeat(40) + 'const value = compute(one, two, three);\n';
          const text = line.repeat(Math.ceil(spec.large_bytes / line.length)).slice(0, spec.large_bytes);
          await open(text);
          await page.locator('textarea').evaluate(ta => { ta.focus(); ta.setSelectionRange(60, 60); });
          await page.keyboard.type('q'); await frames(page);
          const before = await memory(), started = performance.now();
          for (let i = 0; i < 100; i++) await page.keyboard.press('Enter');
          await frames(page);
          const elapsed = performance.now() - started, after = await memory();
          observed.renderer_memory = {status: 'recorded', source_bytes: spec.large_bytes, indent_spaces: 40, edits: 100, key: 'Enter', metric: before.metric,
            before_bytes: before.bytes, after_bytes: after.bytes, delta_bytes: after.bytes - before.bytes, before_processes: before.processes, after_processes: after.processes, elapsed_ms: elapsed};
        } catch {
          observed.renderer_memory = {status: 'unavailable', reason: 'Renderer process measurement was unavailable; this observation does not decide the verdict.'};
        } finally { if (cdp) await cdp.detach().catch(() => {}); if (browserCdp) await browserCdp.detach().catch(() => {}); }
      }
      observed.gutter = {};
      await page.setViewportSize({width: job.width, height: job.gutter_viewport_height});
      for (const zoom of spec.gutter.zooms) {
        const lines = engine === 'webkit' && zoom !== 1 ? spec.gutter.webkit_zoom_lines : spec.gutter.lines;
        const id = zoom === 1 ? 'normal' : 'zoom-' + zoom;
        await page.evaluate(zoom => { document.documentElement.style.zoom = String(zoom); }, zoom);
        await open('a\n'.repeat(lines - 1) + 'a', false, spec.gutter.panel_height);
        const text = compact(await snapshot(page));
        const geometry = await page.locator('textarea').evaluate(ta => {
          const panel = document.querySelector('[data-fancy-code-panel]'), cs = getComputedStyle(ta);
          const height = ta.style.height, minimum = ta.style.minHeight;
          let extent;
          try { ta.style.minHeight = '0'; ta.style.height = '0'; extent = ta.scrollHeight; }
          finally { ta.style.height = height; ta.style.minHeight = minimum; }
          const zoom = Number(getComputedStyle(document.documentElement).zoom);
          return {zoom, panel_height: panel.getBoundingClientRect().height / zoom,
            padding_top: parseFloat(cs.paddingTop), padding_bottom: parseFloat(cs.paddingBottom), extent_at_zero_height: extent,
            wrap: cs.whiteSpace, lines: ta.value.split('\n').length};
        });
        const row = (geometry.extent_at_zero_height - geometry.padding_top - geometry.padding_bottom) / lines;
        const stops = [];
        for (const target of [1, lines / 4, lines / 2 - 100, 3 * lines / 4, lines]) {
          await page.evaluate(({target, lines, row}) => {
            const panel = document.querySelector('[data-fancy-code-panel]');
            panel.scrollTop = target === lines ? panel.scrollHeight : Math.max(0, (target - 17) * row);
          }, {target, lines, row});
          await frames(page);
          stops.push(await page.locator('textarea').evaluate((ta, {target, limit}) => {
            const panel = document.querySelector('[data-fancy-code-panel]'), rect = panel.getBoundingClientRect();
            const zoom = Number(getComputedStyle(document.documentElement).zoom), style = getComputedStyle(panel);
            const cells = [...document.querySelectorAll('[data-fancy-code-gutter-line]')];
            if (cells.length > limit) throw new Error('Gutter diagnostics exceed the configured row bound.');
            return {target, textarea_top: ta.getBoundingClientRect().top,
              visible_top: Math.max(0, rect.top + parseFloat(style.borderTopWidth) * zoom),
              visible_bottom: Math.min(innerHeight, rect.bottom - parseFloat(style.borderBottomWidth) * zoom),
              numbers: cells.map(cell => ({line: cell.getAttribute('data-fancy-code-gutter-line'), text: cell.textContent.trim(), top: cell.getBoundingClientRect().top}))};
          }, {target, limit: job.max_gutter_rows}));
        }
        observed.gutter[id] = {...geometry, text_bytes: text.bytes, text_sha256: text.sha256, stops};
        process.stdout.write(JSON.stringify({browser: engine, phase: 'gutter', case: id, lines, stops: stops.length}) + '\n');
      }
      observed.browser_version = browser.version();
    } finally { await context.close(); await browser.close(); browserHandles.pop(); }
  }
} catch (error) { result.errors.push(error.stack ?? String(error)); process.exitCode = 1; }
finally {
  for (const browser of browserHandles) await browser.close().catch(error => { result.errors.push('Browser shutdown: ' + error.message); process.exitCode = 1; });
  if (server) await new Promise(resolve => server.close(resolve));
  await writeFile(process.argv[3], JSON.stringify(result, null, 2), {flag:'wx'});
}

