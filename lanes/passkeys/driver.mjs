// The `passkeys` benchmark's driver (App\Lab\Passkeys\PasskeysRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// For each phase it starts the backend (the Laravel host under `php -S`, the
// Node host or the Python host) with that phase's relying party, puts a FRONT in front of it
// (this process: the built browser app, plus a reverse proxy to the backend,
// over http on one port and https on another), and drives the app in the
// sidecar's headless browser with Chromium's virtual WebAuthn authenticator
// (CDP `WebAuthn.*`). Nothing is downloaded: the browser is the one the
// sidecar's Playwright already has, or the channel the job names.
//
// The browser reaches the front under real host names: `*.localhost` resolves
// to loopback in Chromium itself; `passkeys.test` (RFC 2606) is mapped to
// 127.0.0.1 with --host-resolver-rules, and its self-signed certificate is
// trusted by SPKI pin (--ignore-certificate-errors-spki-list), because
// WebAuthn refuses a page with a certificate error.
//
// The driver records FACTS (statuses, codes, what the UI showed, what the
// authenticator holds); the lab judges them (App\Lab\Passkeys\PasskeysChecks).
// Private keys read from the authenticator for the clone scenario never leave
// this process.
import { spawn } from 'node:child_process';
import { createServer, request as httpRequest } from 'node:http';
import { createServer as createHttpsServer } from 'node:https';
import { createServer as createNetServer } from 'node:net';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';
import { recordExchanges } from '../node/exchanges.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { backend: job.backend, scenarios: [], phases: [], coverage: null, errors: [], browser: null, timing: {} };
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

/** Start the backend for a relying party; resolves {port, process} or {refused}. */
async function startBackend(rpId, origins, phase) {
  const port = job.backend === 'laravel' ? await freePort() : 0;
  // Each phase gets its own state (job.phase_env: a database per phase).
  const env = { ...process.env, ...job.start.env, ...(job.phase_env?.[phase] ?? {}), [job.start.rp_env]: rpId, [job.start.origins_env]: origins.join(',') };
  const command = job.start.command.map((part) => part.replace('{port}', String(port)));
  const child = spawn(command[0], command.slice(1), { cwd: job.start.cwd, env, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true });
  let out = '';
  let err = '';
  child.stdout.on('data', (d) => { out += d; });
  child.stderr.on('data', (d) => { err += d; });
  const exited = new Promise((r) => child.once('exit', (code) => r(code)));
  const deadline = Date.now() + 60_000;
  while (Date.now() < deadline) {
    const refused = /\{"refused":\s*("(?:[^"\\]|\\.)*")\}/.exec(out);
    if (refused) {
      await exited;
      return { refused: JSON.parse(refused[1]), exit: child.exitCode, booted: false };
    }
    if (child.exitCode !== null) {
      return { refused: (err || out).slice(-600), exit: child.exitCode, booted: false };
    }
    if (job.backend !== 'laravel') {
      const m = /\{"listening":\s*(\d+)\}/.exec(out);
      if (m) return { port: Number(m[1]), child, exited, logs: () => out + err };
    } else {
      // php -S prints nothing machine-readable: the app answering is the signal.
      const health = await fetchStatus(port, '/lab/health').catch(() => 0);
      if (health === 200) return { port, child, exited, logs: () => out + err };
    }
    await sleep(150);
  }
  child.kill();
  throw new Error(`the ${job.backend} backend did not start: ${(err || out).slice(-800)}`);
}

async function stopBackend(backend) {
  if (!backend?.child) return;
  // The Node and Python hosts exit on stdin end (so what they ran is written); php -S
  // has no such hook and is killed (its class log is written per request).
  backend.child.stdin.end();
  const done = await Promise.race([backend.exited.then(() => true), sleep(job.backend === 'laravel' ? 1_000 : 15_000).then(() => false)]);
  if (!done) {
    backend.child.kill();
    await Promise.race([backend.exited, sleep(5_000)]);
  }
}

function fetchStatus(port, path) {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path, method: 'GET', headers: { Accept: 'application/json' } }, (res) => { res.resume(); resolve(res.statusCode); });
    req.on('error', reject);
    req.setTimeout(5_000, () => req.destroy(new Error('timeout')));
    req.end();
  });
}

/** A GET straight to the backend; resolves the cookies it set (name=value). */
function backendCookies(port, path, host) {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path, method: 'GET', headers: { Accept: 'application/json', Host: host } }, (res) => {
      res.resume();
      resolve((res.headers['set-cookie'] ?? []).map((c) => c.split(';')[0]));
    });
    req.on('error', reject);
    req.end();
  });
}

/**
 * One request straight to the backend (no browser), for the IP-literal boot
 * scenario: with the session cookie and CSRF token a page would carry, so a
 * refusal is the relying party's and not the CSRF check's.
 */
async function backendPost(port, path, host) {
  const cookies = await backendCookies(port, '/lab/health', host);
  const xsrf = cookies.find((c) => c.startsWith('XSRF-TOKEN='));
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path, method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', Host: host,
      ...(cookies.length ? { Cookie: cookies.join('; ') } : {}), ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf.slice('XSRF-TOKEN='.length)) } : {}) } }, (res) => {
      let body = '';
      res.on('data', (d) => { body += d; });
      res.on('end', () => resolve({ status: res.statusCode, body: body.slice(0, 2000) }));
    });
    req.on('error', reject);
    req.end('{}');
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
      res.end('{"error":{"code":"backend_unreachable"}}');
    });
    req.pipe(upstream);
  };
}

// ---------------------------------------------------------------- the browser

const browser = await chromium.launch({
  headless: true,
  ...(job.channel ? { channel: job.channel } : {}),
  ...(job.executablePath ? { executablePath: job.executablePath } : {}),
  args: [`--host-resolver-rules=MAP ${job.https_host} 127.0.0.1`, `--ignore-certificate-errors-spki-list=${job.cert.spki}`],
});
result.browser = browser.version();

/** A fresh context and tab with one virtual platform authenticator. */
async function openTab() {
  const context = await browser.newContext();
  const page = await context.newPage();
  const cdp = await context.newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const authenticator = await addAuthenticator(cdp);
  await page.coverage.startJSCoverage({ resetOnNavigation: false });
  const { exchanges, settled } = recordExchanges(page, async (response) => {
    const url = new URL(response.url());
    if (!url.pathname.startsWith('/passkeys/') && !url.pathname.startsWith('/lab/')) return null;
    const request = response.request();
    let body = null;
    try { body = await response.json(); } catch { body = null; }
    return { origin: url.origin, method: request.method(), path: url.pathname, status: response.status(), code: body?.error?.code ?? null, request: request.postData() ?? null, body };
  });
  return { context, page, cdp, authenticator, exchanges, settled };
}

async function addAuthenticator(cdp) {
  const { authenticatorId } = await cdp.send('WebAuthn.addVirtualAuthenticator', {
    options: { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true },
  });
  return authenticatorId;
}

async function closeTab(tab) {
  coverageEntries.push(...(await tab.page.coverage.stopJSCoverage().catch(() => [])));
  await tab.context.close();
}

/** What the authenticator holds, without key material. */
async function heldBy(cdp, authenticatorId) {
  const { credentials } = await cdp.send('WebAuthn.getCredentials', { authenticatorId });
  return credentials.map((c) => ({ id: b64urlFromB64(c.credentialId), rpId: c.rpId, signCount: c.signCount, resident: c.isResidentCredential }));
}
const b64urlFromB64 = (s) => s.replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');

/** clientDataJSON.origin of a captured ceremony request body, or null. */
function clientOrigin(requestBody) {
  try {
    const parsed = JSON.parse(requestBody);
    const data = parsed?.response?.response?.clientDataJSON;
    return JSON.parse(Buffer.from(data, 'base64url').toString('utf8')).origin ?? null;
  } catch {
    return null;
  }
}

const ui = {
  items: (page) => page.locator('[data-fancy-passkey-item]').evaluateAll((els) => els.map((e) => ({ id: e.getAttribute('data-fancy-passkey-item'), cloned: e.querySelector('[data-fancy-passkey-cloned]') !== null }))),
  // Read now, never waited for: an absent error is the normal case.
  signInError: (page) => page.evaluate(() => document.querySelector('[data-fancy-passkey-surface="lab-sign-in"] [data-fancy-passkey-error]')?.getAttribute('data-fancy-passkey-error') ?? null),
  signInStatus: (page) => page.evaluate(() => document.querySelector('[data-fancy-passkey-surface="lab-sign-in"]')?.getAttribute('data-fancy-passkey-status') ?? null),
  managerError: (page) => page.evaluate(() => document.querySelector('[data-fancy-passkey-surface="lab-manager"] [data-fancy-passkey-error]')?.getAttribute('data-fancy-passkey-error') ?? null),
  attr: (page, name) => page.evaluate((n) => document.querySelector('[data-lab-app]')?.getAttribute(n) ?? null, name),
};

/** What the manager surface shows once React has settled (after an enrolment, say). */
async function settledItems(page) {
  await sleep(500);
  return ui.items(page);
}

/** What the SERVER lists: the app's refresh button re-reads /lab/passkeys into the surface. */
async function serverItems(page) {
  const listed = Number(await ui.attr(page, 'data-lab-listed'));
  await page.click('[data-lab-action="refresh"]');
  await page.waitForFunction((n) => Number(document.querySelector('[data-lab-app]')?.getAttribute('data-lab-listed')) > n, listed, { timeout: 10_000 });
  await sleep(200);
  return ui.items(page);
}

async function shot(page, name) {
  const file = `screenshots/${name}.png`;
  await page.screenshot({ path: join(job.out, file), fullPage: true }).catch(() => null);
  return file;
}

/** Sign the account holder in (an enrolment needs a signed-in user). */
async function session(page) {
  const listed = Number(await ui.attr(page, 'data-lab-listed'));
  await page.click('[data-lab-action="session"]');
  await page.waitForFunction((n) => Number(document.querySelector('[data-lab-app]')?.getAttribute('data-lab-listed')) > n, listed, { timeout: 15_000 });
}

async function enrol(page) {
  const before = Number(await ui.attr(page, 'data-lab-enrolled'));
  await page.click('[data-fancy-passkey-action="enroll"]');
  await page.waitForFunction((n) => {
    const app = document.querySelector('[data-lab-app]');
    const manager = document.querySelector('[data-fancy-passkey-surface="lab-manager"]');
    return Number(app?.getAttribute('data-lab-enrolled')) > n || manager?.querySelector('[data-fancy-passkey-error]') !== null;
  }, before, { timeout: 20_000 });
}

/** Click the sign-in surface and wait until it settles. */
async function signInWithPasskey(page) {
  // Every status the surface passes through after THIS click, so a terminal
  // status left over from the previous attempt is never read as this one's.
  await page.evaluate(() => {
    window.__labStatuses = [];
    window.__labObserver?.disconnect();
    const surface = document.querySelector('[data-fancy-passkey-surface="lab-sign-in"]');
    window.__labObserver = new MutationObserver(() => window.__labStatuses.push(surface.getAttribute('data-fancy-passkey-status')));
    window.__labObserver.observe(surface, { attributes: true, attributeFilter: ['data-fancy-passkey-status'] });
  });
  await page.click('[data-fancy-passkey-action="authenticate"]');
  await page.waitForFunction(() => {
    const seen = window.__labStatuses ?? [];
    const s = document.querySelector('[data-fancy-passkey-surface="lab-sign-in"]')?.getAttribute('data-fancy-passkey-status');
    return seen.length > 0 && (s === 'success' || s === 'error' || s === 'cancelled' || s === 'unsupported');
  }, null, { timeout: 20_000 });
  await sleep(200);
  return { status: await ui.signInStatus(page), error: await ui.signInError(page), signed_in: await ui.attr(page, 'data-lab-signed-in') };
}

async function signOut(page) {
  await page.click('[data-lab-action="sign-out"]');
  await page.waitForFunction(() => document.querySelector('[data-lab-app]')?.getAttribute('data-lab-account') === '', null, { timeout: 10_000 });
}

/** A POST from inside the page, so cookies and the CSRF token apply as for the app. */
const pagePost = (page, path, body) => page.evaluate(async ({ path, body }) => {
  const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
  const res = await fetch(path, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
    ...(cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) } : {}) }, body: JSON.stringify(body) });
  let json = null;
  try { json = await res.json(); } catch { json = null; }
  return { status: res.status, code: json?.error?.code ?? null, body: json };
}, { path, body });

const me = (page) => page.evaluate(async () => (await (await fetch('/lab/me', { credentials: 'same-origin', headers: { Accept: 'application/json' } })).json()).user?.email ?? null);

/** Run one scenario; whatever it throws is recorded on it, never lost. */
async function scenario(name, phase, fn) {
  const row = { name, phase, started_at: Date.now() };
  try {
    Object.assign(row, await fn(row));
  } catch (error) {
    row.error = String(error?.message ?? error).slice(0, 600);
  }
  row.ms = Date.now() - row.started_at;
  result.scenarios.push(row);
  write();
  return row;
}

// ----------------------------------------------------------------- the phases

let backendPort = 0;
const front = { http: createServer(frontHandler(() => backendPort)), https: createHttpsServer({ key: readFileSync(job.cert.key), cert: readFileSync(job.cert.cert) }, frontHandler(() => backendPort)) };
await new Promise((r) => front.http.listen(0, '127.0.0.1', r));
await new Promise((r) => front.https.listen(0, '127.0.0.1', r));
const HP = front.http.address().port;
const SP = front.https.address().port;
const origins = {
  https: `https://${job.https_host}:${SP}`,
  localhost: `http://${job.localhost_host}:${HP}`,
  wrong: `http://${job.wrong_host}:${HP}`,
  ip: `http://127.0.0.1:${HP}`,
};
result.origins = origins;

/** The register-then-sign-in story at one origin; returns the tab for more. */
async function registerThenSignIn(phase, origin, label) {
  const tab = await openTab();
  const row = await scenario(`register-then-sign-in-${label}`, phase, async () => {
    await tab.page.goto(origin + '/');
    await session(tab.page);
    await enrol(tab.page);
    const surface = await settledItems(tab.page);
    const items = await serverItems(tab.page);
    await tab.settled();
    const register = tab.exchanges.find((x) => x.path === '/passkeys/register');
    const held = await heldBy(tab.cdp, tab.authenticator);
    await signOut(tab.page);
    const signIn = await signInWithPasskey(tab.page);
    await tab.settled();
    const login = tab.exchanges.filter((x) => x.path === '/passkeys/login').at(-1);
    return {
      origin,
      register: register ? { status: register.status, code: register.code, client_origin: clientOrigin(register.request), credential: register.body?.credential?.id ?? null } : null,
      surface_after_enrol: surface,
      listed: items,
      authenticator: held,
      sign_in: { ...signIn, status_code: login?.status ?? null, code: login?.code ?? null, client_origin: login ? clientOrigin(login.request) : null, credential: login?.body?.credential?.id ?? null },
      session_after: await me(tab.page),
      screenshot: await shot(tab.page, `register-then-sign-in-${label}`),
    };
  });
  return { tab, row };
}

const phases = [];
try {
  // ---- phase 1: an https origin
  {
    const phase = 'https';
    const backend = await startBackend(job.https_host, [origins.https], phase);
    backendPort = backend.port;
    phases.push({ name: phase, rp_id: job.https_host, origins: [origins.https], booted: !backend.refused });
    if (backend.refused) throw new Error(`the ${phase} backend refused its configuration: ${backend.refused}`);
    const { tab } = await registerThenSignIn(phase, origins.https, 'https');
    await closeTab(tab);
    await stopBackend(backend);
  }

  // ---- phase 2: http on *.localhost, and every refusal
  {
    const phase = 'localhost';
    const backend = await startBackend(job.localhost_host, [origins.localhost], phase);
    backendPort = backend.port;
    phases.push({ name: phase, rp_id: job.localhost_host, origins: [origins.localhost], booted: !backend.refused });
    if (backend.refused) throw new Error(`the ${phase} backend refused its configuration: ${backend.refused}`);
    const { tab, row: first } = await registerThenSignIn(phase, origins.localhost, 'localhost');
    const { page, cdp } = tab;
    const credentialId = first.register?.credential ?? null;

    // A replayed assertion: the exact body the browser just sent, sent again.
    await scenario('replayed-assertion', phase, async () => {
      await tab.settled();
      const captured = tab.exchanges.filter((x) => x.path === '/passkeys/login' && x.status === 200).at(-1);
      if (!captured) throw new Error('no successful sign-in to replay');
      await signOut(page);
      const same = await pagePost(page, '/passkeys/login', JSON.parse(captured.request));
      const sessionAfterSame = await me(page);
      // The same assertion under a FRESH challenge: its signature covers the old one.
      const options = await pagePost(page, '/passkeys/login/options', {});
      const fresh = await pagePost(page, '/passkeys/login', { state: options.body?.state, response: JSON.parse(captured.request).response });
      return { same_state: { status: same.status, code: same.code }, fresh_state: { status: fresh.status, code: fresh.code }, session_after: sessionAfterSame ?? (await me(page)) };
    });

    // The same RP ID, another origin: the browser signs it, the server must refuse it.
    await scenario('wrong-origin-assertion', phase, async () => {
      await page.goto(origins.wrong + '/');
      const outcome = await signInWithPasskey(page);
      await tab.settled();
      const login = tab.exchanges.filter((x) => x.path === '/passkeys/login').at(-1);
      return { origin: origins.wrong, sign_in: outcome, status_code: login?.status ?? null, code: login?.code ?? null,
        client_origin: login ? clientOrigin(login.request) : null, reached_server: login?.origin === origins.wrong, session_after: await me(page),
        screenshot: await shot(page, 'wrong-origin-assertion') };
    });

    // A cloned authenticator: the same key with an older signature counter.
    await scenario('cloned-counter-assertion', phase, async () => {
      await page.goto(origins.localhost + '/');
      // One more good sign-in first, so the stored counter is well past zero.
      const warm = await signInWithPasskey(page);
      await signOut(page);
      const { credentials } = await cdp.send('WebAuthn.getCredentials', { authenticatorId: tab.authenticator });
      const original = credentials.find((c) => b64urlFromB64(c.credentialId) === credentialId);
      if (!original) throw new Error('the authenticator does not hold the enrolled credential');
      await cdp.send('WebAuthn.removeCredential', { authenticatorId: tab.authenticator, credentialId: original.credentialId });
      await cdp.send('WebAuthn.addCredential', { authenticatorId: tab.authenticator, credential: { ...original, signCount: 0 } });
      const outcome = await signInWithPasskey(page);
      await tab.settled();
      const login = tab.exchanges.filter((x) => x.path === '/passkeys/login').at(-1);
      // What the server recorded: the signed-in owner's list must flag it.
      await session(page);
      const items = await ui.items(page);
      return { warm_up: warm, counter_before_clone: original.signCount, counter_cloned_to: 0, sign_in: outcome, status_code: login?.status ?? null, code: login?.code ?? null,
        flagged: items.find((i) => i.id === credentialId)?.cloned ?? null, listed: items, screenshot: await shot(page, 'cloned-counter-assertion') };
    });

    // Management: enrol a second authenticator, list both, revoke the flagged one.
    await scenario('manage-list-and-revoke', phase, async () => {
      // A second device ("a phone"), one authenticator present at a time so
      // the browser never has to choose. The laptop's credential is kept
      // (in this process only) to try it again after it is revoked.
      const laptop = (await cdp.send('WebAuthn.getCredentials', { authenticatorId: tab.authenticator })).credentials;
      await cdp.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId: tab.authenticator });
      tab.authenticator = await addAuthenticator(cdp);
      await enrol(page);
      const phoneHeld = (await cdp.send('WebAuthn.getCredentials', { authenticatorId: tab.authenticator })).credentials;
      const surfaceAfterEnrol = await settledItems(page);
      const both = await serverItems(page);
      const enrolError = await ui.managerError(page);
      await page.click(`[data-fancy-passkey-action="revoke"][data-fancy-passkey-id="${credentialId}"]`);
      const staged = await page.locator(`[data-fancy-passkey-confirm="${credentialId}"]`).count();
      await page.click(`[data-fancy-passkey-action="confirm-revoke"][data-fancy-passkey-id="${credentialId}"]`);
      await page.waitForFunction((id) => document.querySelector(`[data-fancy-passkey-item="${id}"]`) === null, credentialId, { timeout: 10_000 });
      // The server's list, not the surface's optimistic one.
      await page.click('[data-lab-action="refresh"]');
      await sleep(500);
      const afterRevoke = await ui.items(page);
      await tab.settled();
      const revoke = tab.exchanges.filter((x) => x.path.endsWith('/revoke')).at(-1);
      // The revoked credential can no longer sign in; the phone still can.
      await signOut(page);
      const swapTo = async (held) => {
        await cdp.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId: tab.authenticator });
        tab.authenticator = await addAuthenticator(cdp);
        for (const credential of held) await cdp.send('WebAuthn.addCredential', { authenticatorId: tab.authenticator, credential });
      };
      await swapTo(laptop);
      const revokedTry = await signInWithPasskey(page);
      await tab.settled();
      const revokedLogin = tab.exchanges.filter((x) => x.path === '/passkeys/login').at(-1);
      await page.reload();
      await swapTo(phoneHeld);
      const phoneTry = await signInWithPasskey(page);
      await tab.settled();
      const phoneLogin = tab.exchanges.filter((x) => x.path === '/passkeys/login').at(-1);
      const phoneCredential = phoneHeld[0] ? b64urlFromB64(phoneHeld[0].credentialId) : null;
      return { surface_after_enrol: surfaceAfterEnrol, listed_both: both, enrol_error: enrolError, staged_confirm: staged === 1, revoke: revoke ? { status: revoke.status, code: revoke.code } : null,
        listed_after_revoke: afterRevoke, phone_credential: phoneCredential,
        revoked_sign_in: { ...revokedTry, status_code: revokedLogin?.status ?? null, code: revokedLogin?.code ?? null },
        phone_sign_in: { ...phoneTry, status_code: phoneLogin?.status ?? null, code: phoneLogin?.code ?? null, credential: phoneLogin?.body?.credential?.id ?? null },
        screenshot: await shot(page, 'manage-list-and-revoke') };
    });

    // An IP-literal origin in the browser: WebAuthn refuses it before any assertion exists.
    await scenario('ip-literal-origin-browser', phase, async () => {
      const ipTab = await openTab();
      try {
        await ipTab.page.goto(origins.ip + '/');
        const outcome = await signInWithPasskey(ipTab.page);
        await ipTab.settled();
        return { origin: origins.ip, sign_in: outcome, paths: ipTab.exchanges.map((x) => `${x.method} ${x.path} ${x.status}`),
          assertion_sent: ipTab.exchanges.some((x) => x.path === '/passkeys/login'), screenshot: await shot(ipTab.page, 'ip-literal-origin-browser') };
      } finally {
        await closeTab(ipTab);
      }
    });

    await closeTab(tab);
    await stopBackend(backend);
  }

  // ---- phase 3: an IP-literal relying party, configured on the backend
  {
    const phase = 'ip-literal-config';
    await scenario('ip-literal-config-refused', phase, async () => {
      const backend = await startBackend('127.0.0.1', [origins.ip], phase);
      phases.push({ name: phase, rp_id: '127.0.0.1', origins: [origins.ip], booted: !backend.refused });
      if (backend.refused) return { booted: false, refused_at: 'boot', message: backend.refused, exit: backend.exit };
      try {
        backendPort = backend.port;
        const health = await fetchStatus(backend.port, '/lab/health');
        const options = await backendPost(backend.port, '/passkeys/login/options', `127.0.0.1:${HP}`);
        let issued = false;
        try { issued = typeof JSON.parse(options.body)?.publicKey?.challenge === 'string'; } catch { issued = false; }
        return { booted: true, refused_at: issued ? null : 'first use', health, options_status: options.status, options_issued: issued, message: options.body.slice(0, 600) };
      } finally {
        await stopBackend(backend);
      }
    });
  }
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  result.phases = phases;
  await browser.close().catch(() => null);
  front.http.close();
  front.https.close();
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
