// The `sign` benchmark's driver (App\Lab\Sign\SignRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// One real envelope, end to end, in the sidecar's headless browser:
//
//   1. the org admin turns per-page initials on (OrgSigningSettings);
//   2. the sender sends a quote (EnvelopeSetup), to the starter-kit host
//      running the fancy-sign candidate, under the default web + auth
//      middleware, CSRF included;
//   3. the signer opens the mailed link in a fresh browser (no account), gets
//      a view code by email, tries a wrong one, enters the right one,
//      consents, reads every page, adopts a typed mark, completes the fields,
//      tries the VIEW code as the accept code, then signs with a fresh accept
//      code (SignerCeremony);
//   4. the sender reads the record (EnvelopeTimeline, CompletionCertificate)
//      and downloads the final PDF, the completion record and the events;
//   5. this process re-verifies them on its own, with node:crypto only: the
//      hash chain, the chain head, the token, the Ed25519 seal against the
//      host's published key, the final hash and the as-sent prefix;
//   6. the verifier screen (SignatureVerifier, through the host's public
//      /verify) is given the genuine set, a PDF with one byte appended, and
//      events with one IP changed.
//
// The browser reaches the front at http://sign.localhost:<port> (Chromium
// resolves *.localhost to loopback). The front serves the built app and
// proxies everything else to `php -S` on the host. The inbox is SIGN_MAIL,
// one JSON line per message the package sent through Laravel's mailer.
//
// The driver records FACTS; the lab judges them (App\Lab\Sign\SignChecks).
import { spawn } from 'node:child_process';
import { createHash, createPublicKey, verify as edVerify } from 'node:crypto';
import { createServer, request as httpRequest } from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';
import { recordExchanges } from '../node/exchanges.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { scenarios: [], coverage: null, errors: [], browser: null, origin: null, timing: {}, mail: [], codes: [] };
const coverageEntries = [];
const started = Date.now();
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((resolve, reject) => {
  const s = createNetServer();
  s.once('error', reject);
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
});

// --------------------------------------------------------------- the backend

async function startBackend(origin) {
  const port = await freePort();
  // Only the scrubbed environment the runner built (KitProcessEnv): nothing of the worker's own.
  const env = { ...job.start.env, FANCY_SIGN_SIGNER_URL: `${origin}/#/sign/{token}`, APP_URL: origin };
  const command = job.start.command.map((part) => part.replace('{port}', String(port)));
  const child = spawn(command[0], command.slice(1), { cwd: job.start.cwd, env, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true });
  let out = '';
  child.stdout.on('data', (d) => { out += d; });
  child.stderr.on('data', (d) => { out += d; });
  const exited = new Promise((r) => child.once('exit', (code) => r(code)));
  const deadline = Date.now() + 60_000;
  while (Date.now() < deadline) {
    if (child.exitCode !== null) throw new Error(`the host exited ${child.exitCode}: ${out.slice(-800)}`);
    const status = await fetchStatus(port, '/lab/health').catch(() => 0);
    if (status === 200) return { port, child, exited, logs: () => out };
    await sleep(150);
  }
  child.kill();
  throw new Error(`the host did not start: ${out.slice(-800)}`);
}

async function stopBackend(backend) {
  if (!backend?.child) return;
  backend.child.kill();
  await Promise.race([backend.exited, sleep(5_000)]);
}

function fetchStatus(port, path) {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path, method: 'GET', headers: { Accept: 'application/json' } }, (res) => { res.resume(); resolve(res.statusCode); });
    req.on('error', reject);
    req.setTimeout(5_000, () => req.destroy(new Error('timeout')));
    req.end();
  });
}

// ------------------------------------------------------------------ the front

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.map': 'application/json', '.svg': 'image/svg+xml' };

function frontHandler(getBackendPort) {
  return (req, res) => {
    const path = new URL(req.url, 'http://front').pathname;
    if (req.method === 'GET' && (path === '/' || path === '/index.html' || path.startsWith('/assets/'))) {
      const file = normalize(join(job.dist, path === '/' ? 'index.html' : path));
      if (!file.startsWith(normalize(job.dist)) || !existsSync(file)) {
        res.writeHead(404);
        return res.end();
      }
      res.writeHead(200, { 'Content-Type': TYPES[extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
      return res.end(readFileSync(file));
    }
    const upstream = httpRequest({ host: '127.0.0.1', port: getBackendPort(), path: req.url, method: req.method, headers: req.headers }, (up) => {
      res.writeHead(up.statusCode ?? 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', () => {
      res.writeHead(502, { 'Content-Type': 'application/json' });
      res.end('{"error":"backend_unreachable","message":"The lab host did not answer.","requestId":"lab"}');
    });
    req.pipe(upstream);
  };
}

// ------------------------------------------------------------------- the mail

function mail() {
  if (!existsSync(job.mail)) return [];
  return readFileSync(job.mail, 'utf8').split(/\r?\n/).filter(Boolean).map((l) => JSON.parse(l));
}

/** Wait for the n-th message to `to` whose subject starts with `prefix`; resolves it. */
async function nthMail(to, prefix, n) {
  const deadline = Date.now() + 15_000;
  while (Date.now() < deadline) {
    const found = mail().filter((m) => m.to.includes(to) && m.subject.startsWith(prefix));
    if (found.length >= n) return found[n - 1];
    await sleep(150);
  }
  throw new Error(`no message #${n} "${prefix}…" reached ${to}`);
}

const codeIn = (m) => /\b(\d{6})\b/.exec(m.text ?? '')?.[1] ?? null;
const tokenIn = (m) => /#\/sign\/([A-Za-z0-9_-]+)/.exec(m.text ?? '')?.[1] ?? null;

// ---------------------------------------------------------------- the browser

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
});
result.browser = browser.version();

async function openTab() {
  const context = await browser.newContext({ acceptDownloads: true });
  const page = await context.newPage();
  await page.coverage.startJSCoverage({ resetOnNavigation: false });
  const consoleErrors = [];
  page.on('console', (msg) => { if (msg.type() === 'error') consoleErrors.push(msg.text().slice(0, 300)); });
  page.on('pageerror', (err) => consoleErrors.push(String(err?.message ?? err).slice(0, 300)));
  const { exchanges, settled } = recordExchanges(page, async (response) => {
    const url = new URL(response.url());
    if (!url.pathname.startsWith('/fancy-sign/') && !url.pathname.startsWith('/lab/')) return null;
    let body = null;
    if ((response.headers()['content-type'] ?? '').includes('json')) {
      try { body = await response.json(); } catch { body = null; }
    }
    const top = typeof body?.error === 'string' ? body.error : null;
    return { method: response.request().method(), path: url.pathname, status: response.status(),
      code: top === 'validation_failed' ? body?.errors?.[0]?.error ?? null : top, request_id: response.headers()['x-request-id'] ?? null,
      envelope: body?.error === undefined && body !== null ? body : null };
  });
  return { context, page, exchanges, settled, consoleErrors };
}

async function closeTab(tab) {
  coverageEntries.push(...(await tab.page.coverage.stopJSCoverage().catch(() => [])));
  await tab.context.close();
}

async function shot(page, name) {
  const file = `screenshots/${name}.png`;
  await page.screenshot({ path: join(job.out, file), fullPage: true }).catch(() => null);
  return file;
}

const attr = (page, selector, name) => page.evaluate(({ selector, name }) => document.querySelector(selector)?.getAttribute(name) ?? null, { selector, name });
const exists = (page, selector) => page.evaluate((s) => document.querySelector(s) !== null, selector);

async function signInSender(page) {
  await page.click('[data-lab-action="session"]');
  await page.waitForFunction(() => document.querySelector('[data-lab-app]')?.getAttribute('data-lab-signed-in') === 'true', null, { timeout: 15_000 });
}

/** Type six digits into a react-fancy OtpInput inside `selector`. */
async function typeCode(page, selector, code) {
  const inputs = page.locator(`${selector} input`);
  await inputs.first().click();
  await page.keyboard.type(code, { delay: 20 });
}

/** The error the ceremony shows NOW (null when none). */
const ceremonyError = (page) => attr(page, '[data-fancy-sign-surface="lab-ceremony"] [data-fancy-sign-error]', 'data-fancy-sign-error');

async function waitIdle(page) {
  await page.waitForFunction(() => document.querySelector('[data-fancy-sign-surface="lab-ceremony"]')?.getAttribute('data-fancy-sign-status') !== 'busy', null, { timeout: 15_000 });
  await sleep(150);
}

/** Run one scenario; whatever it throws is recorded on it, never lost. */
async function scenario(name, fn) {
  const row = { name, started_at: Date.now() };
  try {
    Object.assign(row, await fn(row));
  } catch (error) {
    row.error = String(error?.message ?? error).slice(0, 800);
  }
  row.ms = Date.now() - row.started_at;
  result.scenarios.push(row);
  write();
  return row;
}

// -------------------------------------------------- independent verification

const sha256 = (data) => createHash('sha256').update(data).digest('hex');
const byteOrder = (a, b) => Buffer.compare(Buffer.from(a, 'utf8'), Buffer.from(b, 'utf8'));

/** fancy-conformance suites/sign/SPEC.md section 1, written here from the spec. */
function canonical(value) {
  if (typeof value === 'number') {
    if (!Number.isInteger(value)) throw new Error('canonical JSON refuses floats');
    return JSON.stringify(value);
  }
  if (value === null || typeof value === 'boolean' || typeof value === 'string') return JSON.stringify(value);
  if (Array.isArray(value)) return `[${value.map(canonical).join(',')}]`;
  const keys = Object.keys(value).sort(byteOrder);
  return `{${keys.map((k) => `${JSON.stringify(k)}:${canonical(value[k])}`).join(',')}}`;
}

function verifyChain(events) {
  let prev = '0'.repeat(64);
  for (const [i, e] of events.entries()) {
    if (e.seq !== i + 1) return { ok: false, seq: e.seq, problem: 'sequence_gap' };
    if (e.prev_hash !== prev) return { ok: false, seq: e.seq, problem: 'broken_link' };
    const data = Array.isArray(e.data) && e.data.length === 0 ? {} : e.data;
    const hash = sha256(`${prev}\n${canonical({ seq: e.seq, envelope_id: e.envelope_id, at: e.at, type: e.type, actor: e.actor, source: e.source, ip: e.ip ?? null, user_agent: e.user_agent ?? null, data })}`);
    if (hash !== e.hash) return { ok: false, seq: e.seq, problem: 'hash_mismatch' };
    prev = e.hash;
  }
  return { ok: true, checked: events.length, head: prev };
}

const COMPLETION_KEYS = ['type', 'version', 'envelope_id', 'as_sent_sha256', 'as_sent_bytes', 'final_sha256', 'signers', 'chain_head', 'nonce', 'key_id'];

function independentVerify(pdf, completion, events, publicKey) {
  const picked = Object.fromEntries(COMPLETION_KEYS.filter((k) => k in completion).map((k) => [k, completion[k]]));
  const bytes = canonical(picked);
  const spki = Buffer.concat([Buffer.from('302a300506032b6570032100', 'hex'), Buffer.from(publicKey.public_key, 'base64')]);
  const chain = verifyChain(events);
  return {
    token: `fsig_v1_${sha256(bytes)}` === completion.token,
    key_id: sha256(Buffer.from(publicKey.public_key, 'base64')).slice(0, 16) === completion.key_id,
    seal: edVerify(null, Buffer.from(bytes), createPublicKey({ key: spki, format: 'der', type: 'spki' }), Buffer.from(completion.seal, 'base64')),
    final_hash: sha256(pdf) === completion.final_sha256,
    prefix: pdf.length >= completion.as_sent_bytes && sha256(pdf.subarray(0, completion.as_sent_bytes)) === completion.as_sent_sha256,
    chain,
    chain_head: chain.ok && events.some((e) => e.hash === completion.chain_head),
    // The record seals the chain at envelope.completed; seal.applied comes after it and names the token.
    head_is_completion: chain.ok && events.find((e) => e.type === 'envelope.completed')?.hash === completion.chain_head,
    seal_event_names_token: events.find((e) => e.type === 'seal.applied')?.data?.token === completion.token,
  };
}

// ------------------------------------------------------------------ the run

let backend = null;
const front = createServer(frontHandler(() => backend?.port ?? 0));
await new Promise((r) => front.listen(0, '127.0.0.1', r));
const origin = `http://${job.host}:${front.address().port}`;
result.origin = origin;

const state = { envelope: null, token: null, codes: [] };
try {
  backend = await startBackend(origin);
  const sender = await openTab();

  await scenario('org-admin-turns-on-initials', async () => {
    const { page } = sender;
    await page.goto(`${origin}/#/admin`);
    await signInSender(page);
    await page.waitForSelector('[data-fancy-sign-surface="lab-org"]', { timeout: 15_000 });
    const before = await attr(page, '[data-fancy-sign-org-setting="per_page"] select', 'value') ?? await page.$eval('[data-fancy-sign-org-setting="per_page"] select', (s) => s.value);
    await page.selectOption('[data-fancy-sign-org-setting="per_page"] select', 'initials');
    await page.click('[data-fancy-sign-action="save-org-settings"]');
    await page.waitForFunction(() => document.querySelector('[data-lab-app]')?.getAttribute('data-lab-org-per-page') !== '', null, { timeout: 15_000 });
    await sender.settled();
    const put = sender.exchanges.filter((x) => x.method === 'PUT' && x.path === '/fancy-sign/org/settings').at(-1);
    return { before, saved: await attr(page, '[data-lab-app]', 'data-lab-org-per-page'), put: put ? { status: put.status, code: put.code, body: put.envelope } : null,
      screenshot: await shot(page, 'org-admin') };
  });

  await scenario('sender-sends-quote', async () => {
    const { page } = sender;
    await page.goto(`${origin}/#/send`);
    await page.reload();
    await signInSender(page);
    await page.waitForSelector('[data-fancy-sign-surface="lab-setup"]', { timeout: 15_000 });
    await sleep(300);
    const locked = await attr(page, '[data-fancy-sign-setting-wrap="per_page"]', 'data-fancy-sign-locked');
    await page.click('[data-fancy-sign-action="send"]');
    const staged = await exists(page, '[data-fancy-sign-confirm="send"]');
    await sender.settled();
    const sentBeforeConfirm = sender.exchanges.some((x) => x.path.endsWith('/send'));
    await page.click('[data-fancy-sign-action="confirm-send"]');
    await page.waitForFunction(() => document.querySelector('[data-lab-app]')?.getAttribute('data-lab-envelope') !== '' || document.querySelector('[data-fancy-sign-surface="lab-setup"] [data-fancy-sign-error]') !== null, null, { timeout: 30_000 });
    await sender.settled();
    const send = sender.exchanges.filter((x) => x.method === 'POST' && x.path.endsWith('/send')).at(-1);
    const create = sender.exchanges.filter((x) => x.method === 'POST' && x.path === '/fancy-sign/envelopes').at(-1);
    const env = send?.envelope ?? null;
    state.envelope = env;
    return {
      locked_by_org: locked, staged_before_send: staged, sent_before_confirm: sentBeforeConfirm,
      create: create ? { status: create.status, code: create.code } : null,
      send: send ? { status: send.status, code: send.code } : null,
      ui_error: await attr(page, '[data-fancy-sign-surface="lab-setup"] [data-fancy-sign-error]', 'data-fancy-sign-error'),
      envelope: env ? { id: env.id, status: env.status, pages: env.document?.pages, as_sent_sha256: env.document?.as_sent_sha256, settings: env.settings,
        fields: env.fields.map((f) => ({ id: f.id, kind: f.kind, signer_id: f.signer_id, anchor: f.anchor, required: f.required, pages: (f.placement ?? []).map((p) => p.page) })) } : null,
      screenshot: await shot(page, 'sender-sent'),
    };
  });
  if (!state.envelope) throw new Error('the envelope was not sent, so nothing else can run');

  await scenario('signer-ceremony', async (row) => {
    const link = await nthMail('casey@example.test', 'Please sign', 1);
    state.token = tokenIn(link);
    if (!state.token) throw new Error('the link mail carries no #/sign/<token> URL');
    const signer = await openTab();
    const { page } = signer;
    // Facts go straight onto the scenario's row, so a later step failing keeps them.
    row.link_subject = link.subject;
    try {
      await page.goto(`${origin}/#/sign/${state.token}`);
      await page.waitForSelector('[data-fancy-sign-action="request-view-code"]', { timeout: 15_000 });
      row.sender_session_in_signer_tab = await page.evaluate(async () => (await (await fetch('/lab/me', { headers: { Accept: 'application/json' } })).json()).user);
      await page.click('[data-fancy-sign-action="request-view-code"]');
      const viewMail = await nthMail('casey@example.test', 'Your code to view', 1);
      const viewCode = codeIn(viewMail);
      state.codes.push(viewCode);
      await page.waitForSelector('[data-fancy-sign-code="view"] input', { timeout: 15_000 });

      // A wrong code first: refused, redacted, and the right code still works.
      const wrong = viewCode === '000000' ? '111111' : '000000';
      await typeCode(page, '[data-fancy-sign-code="view"]', wrong);
      await page.click('[data-fancy-sign-action="verify-view-code"]');
      await waitIdle(page);
      await signer.settled();
      row.wrong_view_code = { ui_error: await ceremonyError(page), exchange: signer.exchanges.filter((x) => x.path.endsWith('/otp/verify')).at(-1) ?? null };

      await typeCode(page, '[data-fancy-sign-code="view"]', viewCode);
      await page.click('[data-fancy-sign-action="verify-view-code"]');
      await page.waitForSelector('[data-fancy-sign-panel="consent"]', { timeout: 15_000 });
      row.right_view_code = { step: await attr(page, '[data-fancy-sign-surface="lab-ceremony"]', 'data-fancy-sign-step') };

      await page.locator('[data-fancy-sign-consent-check] input, [data-fancy-sign-consent-check] button').first().click();
      await page.click('[data-fancy-sign-action="accept-consent"]');
      await page.waitForSelector('[data-fancy-sign-panel="document"]', { timeout: 15_000 });
      await page.waitForFunction(() => Number(document.querySelector('[data-lab-document-bytes]')?.getAttribute('data-lab-document-bytes')) > 0, null, { timeout: 15_000 });
      row.document_bytes = Number(await attr(page, '[data-lab-document-bytes]', 'data-lab-document-bytes'));

      // Read every page: into view, past the dwell, then away.
      const pages = Number(state.envelope.document?.pages ?? 0);
      for (let n = 1; n <= pages; n++) {
        await page.locator(`[data-fancy-sign-page="${n}"]`).scrollIntoViewIfNeeded();
        await sleep(700);
      }
      await page.locator('[data-fancy-sign-panel="mark"]').scrollIntoViewIfNeeded();
      await sleep(400);
      row.pages_marked_viewed = await page.$$eval('[data-fancy-sign-page]', (els) => els.filter((e) => e.getAttribute('data-fancy-sign-page-viewed') === 'true').map((e) => Number(e.getAttribute('data-fancy-sign-page'))));

      // Request changes once (fancy-sign 0.3.0): the envelope must stay open.
      if (await exists(page, '[data-fancy-sign-action="start-request-changes"]')) {
        const text = 'Please itemise the delivery on the second batch.';
        await page.click('[data-fancy-sign-action="start-request-changes"]');
        await page.fill('[data-fancy-sign-changes-text]', text);
        await page.click('[data-fancy-sign-action="confirm-request-changes"]');
        await page.waitForSelector('[data-fancy-sign-changes-sent], [data-fancy-sign-surface="lab-ceremony"] [data-fancy-sign-error]', { timeout: 15_000 });
        await signer.settled();
        const ask = signer.exchanges.filter((x) => x.path.endsWith('/request-changes')).at(-1) ?? null;
        row.request_changes = { text, sent: await attr(page, '[data-fancy-sign-changes-sent]', 'data-fancy-sign-changes-sent'),
          ui_error: await ceremonyError(page), status: ask?.status ?? null, code: ask?.code ?? null,
          step_after: await attr(page, '[data-fancy-sign-surface="lab-ceremony"]', 'data-fancy-sign-step'),
          sign_button: await exists(page, '[data-fancy-sign-action="sign"]') };
      } else {
        row.request_changes = null;
      }

      // The mark, typed, then every field.
      await page.click('[data-fancy-sign-action="mark-mode-typed"]');
      await page.fill('[data-fancy-sign-pad-typed="lab-ceremony-pad"]', 'Casey Customer');
      // A completed field drops its button, so take the first enabled one each time.
      for (let i = 0; i < 50; i++) {
        const next = page.locator('[data-fancy-sign-action="complete-field"]:not([disabled])').first();
        if ((await next.count()) === 0) break;
        await next.click();
        await sleep(100);
      }
      await sleep(200);
      row.fields = await page.$$eval('[data-fancy-sign-field]', (els) => els.map((e) => ({ id: e.getAttribute('data-fancy-sign-field'), completed: e.getAttribute('data-fancy-sign-field-completed'), required: e.getAttribute('data-fancy-sign-field-required') })));

      await page.click('[data-fancy-sign-action="request-accept-code"]');
      const acceptMail = await nthMail('casey@example.test', 'Your code to sign', 1);
      const acceptCode = codeIn(acceptMail);
      state.codes.push(acceptCode);
      await page.waitForSelector('[data-fancy-sign-code="accept"] input', { timeout: 15_000 });

      // The VIEW code as the accept code: purpose binding must refuse it.
      await typeCode(page, '[data-fancy-sign-code="accept"]', viewCode);
      await page.click('[data-fancy-sign-action="sign"]');
      await waitIdle(page);
      await signer.settled();
      row.view_code_as_accept = { ui_error: await ceremonyError(page), step: await attr(page, '[data-fancy-sign-surface="lab-ceremony"]', 'data-fancy-sign-step'),
        exchange: signer.exchanges.filter((x) => x.path.endsWith('/sign')).at(-1) ?? null };

      await typeCode(page, '[data-fancy-sign-code="accept"]', acceptCode);
      await page.click('[data-fancy-sign-action="sign"]');
      await page.waitForSelector('[data-fancy-sign-panel="signed"]', { timeout: 30_000 });
      await signer.settled();
      row.signed = { step: await attr(page, '[data-fancy-sign-surface="lab-ceremony"]', 'data-fancy-sign-step'), exchange: signer.exchanges.filter((x) => x.path.endsWith('/sign')).at(-1) ?? null };
      row.page_view_beacons = signer.exchanges.filter((x) => x.path.endsWith('/events')).map((x) => x.status);
      row.request_ids_on_errors = signer.exchanges.filter((x) => x.status >= 400).map((x) => x.request_id);
      row.console_errors = signer.consoleErrors.filter((e) => !/status of (4\d\d)/.test(e));
      row.screenshot = await shot(page, 'signer-signed');
    } finally {
      await closeTab(signer);
    }
    return row;
  });

  let artifacts = null;
  await scenario('sender-record', async () => {
    const { page } = sender;
    const id = state.envelope.id;
    await page.goto(`${origin}/#/record/${id}`);
    await page.reload();
    await signInSender(page);
    await page.waitForSelector('[data-lab-record]', { timeout: 15_000 });
    const timeline = await page.$$eval('[data-fancy-sign-surface="lab-timeline"] [data-fancy-sign-event]', (els) => els.map((e) => ({
      seq: Number(e.getAttribute('data-fancy-sign-event')), type: e.getAttribute('data-fancy-sign-event-type'), source: e.getAttribute('data-fancy-sign-event-source'),
      claim: e.querySelector('[data-fancy-sign-event-claim]')?.textContent ?? null })));
    const certificateShown = await exists(page, '[data-fancy-sign-surface="lab-certificate"]');
    // What a sender downloads: the record, the final PDF and the public key.
    artifacts = await page.evaluate(async (id) => {
      const json = async (p) => (await fetch(p, { headers: { Accept: 'application/json' } })).json();
      const cert = await json(`/fancy-sign/envelopes/${id}/certificate?format=json`);
      const pdf = await (await fetch(`/fancy-sign/envelopes/${id}/document`)).arrayBuffer();
      const certPdf = await fetch(`/fancy-sign/envelopes/${id}/certificate`);
      const bytes = new Uint8Array(pdf);
      let bin = '';
      for (let i = 0; i < bytes.length; i++) bin += String.fromCharCode(bytes[i]);
      return { cert, pdf_b64: btoa(bin), public_key: await json('/fancy-sign/public-key'), certificate_pdf: { status: certPdf.status, type: certPdf.headers.get('content-type'), bytes: (await certPdf.arrayBuffer()).byteLength } };
    }, id);
    writeFileSync(join(job.out, 'final.pdf'), Buffer.from(artifacts.pdf_b64, 'base64'));
    writeFileSync(join(job.out, 'completion.json'), JSON.stringify(artifacts.cert.completion, null, 1));
    writeFileSync(join(job.out, 'events.json'), JSON.stringify(artifacts.cert.events, null, 1));
    return { status: await attr(page, '[data-lab-record]', 'data-lab-record'), timeline, certificate_shown: certificateShown, certificate_pdf: artifacts.certificate_pdf,
      envelope: { status: artifacts.cert.envelope?.status, final_sha256: artifacts.cert.envelope?.document?.final_sha256 },
      completion: artifacts.cert.completion, events: artifacts.cert.events, screenshot: await shot(page, 'sender-record') };
  });

  await scenario('independent-verification', async () => {
    if (!artifacts) throw new Error('nothing was downloaded');
    const pdf = Buffer.from(artifacts.pdf_b64, 'base64');
    const genuine = independentVerify(pdf, artifacts.cert.completion, artifacts.cert.events, artifacts.public_key);
    const tamperedPdf = independentVerify(Buffer.concat([pdf, Buffer.from('%x\n')]), artifacts.cert.completion, artifacts.cert.events, artifacts.public_key);
    const events = structuredClone(artifacts.cert.events);
    const victim = events.find((e) => e.ip);
    if (victim) victim.ip = '198.51.100.66';
    const tamperedEvents = independentVerify(pdf, artifacts.cert.completion, events, artifacts.public_key);
    const record = { ...artifacts.cert.completion, signers: artifacts.cert.completion.signers.map((s) => ({ ...s, name: 'Mallory' })) };
    const tamperedRecord = independentVerify(pdf, record, artifacts.cert.events, artifacts.public_key);
    // The secrets never reach the record: no code, no link token.
    const recordText = JSON.stringify(artifacts.cert);
    return { genuine, tampered_pdf: tamperedPdf, tampered_events: tamperedEvents, tampered_record: tamperedRecord,
      secrets_in_record: { codes: state.codes.filter((c) => c && recordText.includes(c)).length, token: state.token ? recordText.includes(state.token) : null },
      pdf_bytes: pdf.length };
  });

  await scenario('ui-verifier', async () => {
    if (!artifacts) throw new Error('nothing was downloaded');
    const tab = await openTab();
    try {
      const pdf = Buffer.from(artifacts.pdf_b64, 'base64');
      const events = structuredClone(artifacts.cert.events);
      const victim = events.find((e) => e.ip);
      if (victim) victim.ip = '198.51.100.66';
      const runs = {};
      for (const [name, files] of Object.entries({
        genuine: { pdf, events: artifacts.cert.events },
        tampered_pdf: { pdf: Buffer.concat([pdf, Buffer.from('%x\n')]), events: artifacts.cert.events },
        tampered_events: { pdf, events },
      })) {
        await tab.page.goto(`${origin}/#/verify`);
        await tab.page.reload();
        await tab.page.waitForSelector('[data-fancy-sign-surface="lab-verifier"]', { timeout: 15_000 });
        await tab.page.setInputFiles('[data-fancy-sign-verify-file="pdf"] input[type=file]', { name: 'final.pdf', mimeType: 'application/pdf', buffer: files.pdf });
        await tab.page.setInputFiles('[data-fancy-sign-verify-file="completion"] input[type=file]', { name: 'completion.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(artifacts.cert.completion)) });
        if (await exists(tab.page, '[data-fancy-sign-verify-file="events"] input[type=file]')) {
          await tab.page.setInputFiles('[data-fancy-sign-verify-file="events"] input[type=file]', { name: 'events.json', mimeType: 'application/json', buffer: Buffer.from(JSON.stringify(files.events)) });
        }
        await tab.page.click('[data-fancy-sign-action="verify"]');
        await tab.page.waitForSelector('[data-fancy-sign-verify-ok], [data-fancy-sign-surface="lab-verifier"] [data-fancy-sign-error]', { timeout: 20_000 });
        runs[name] = {
          ok: await attr(tab.page, '[data-fancy-sign-verify-ok]', 'data-fancy-sign-verify-ok'),
          reason: await attr(tab.page, '[data-fancy-sign-verify-reason]', 'data-fancy-sign-verify-reason'),
          error: await attr(tab.page, '[data-fancy-sign-surface="lab-verifier"] [data-fancy-sign-error]', 'data-fancy-sign-error'),
          screenshot: await shot(tab.page, `verifier-${name}`),
        };
      }
      return { runs };
    } finally {
      await closeTab(tab);
    }
  });

  await closeTab(sender);
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  await stopBackend(backend);
  result.mail = mail().map((m) => ({ to: m.to, subject: m.subject }));
  await browser.close().catch(() => null);
  front.close();
  result.coverage = loadedPackages(coverageEntries, {
    resolveScript: (url) => {
      try {
        const path = new URL(url).pathname;
        return path.startsWith('/assets/') ? join(job.dist, path) : null;
      } catch {
        return null;
      }
    },
  });
  result.timing.total_ms = Date.now() - started;
  write();
}
