// Retained owner/passkey browser controls, without the retired voting pages.
// Built assets, one private SQLite database and one finite loopback PHP server.
import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { closeSync, existsSync, mkdirSync, mkdtempSync, openSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { fileURLToPath, pathToFileURL } from 'node:url';

const root = fileURLToPath(new URL('../../', import.meta.url));
mkdirSync(`${root}storage/framework/testing`, { recursive: true });
const out = mkdtempSync(`${root}storage/framework/testing/owner-step-up-`);
const playwright = process.env.FLABS_KIT_SITE_PLAYWRIGHT ?? `${root}vendor/particle-academy/prism-browser/sidecar/node_modules/playwright/index.mjs`;
const { chromium } = await import(pathToFileURL(playwright).href);
assert.ok(existsSync(`${root}public/build/manifest.json`), 'Build the app before this browser control.');
assert.ok(!existsSync(`${root}public/hot`), 'The browser control requires built assets.');
const port = await new Promise((resolve) => { const s = createServer(); s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => resolve(p)); }); });
const origin = `http://localhost:${port}`;
writeFileSync(`${out}/lab.sqlite`, '');
const env = { ...process.env };
for (const [, key] of readFileSync(`${root}tests/Support/ProviderKeys.php`, 'utf8').matchAll(/'([A-Z][A-Z0-9_]+)'/g)) env[key] = '';
Object.assign(env, {
  APP_ENV: 'testing', APP_DEBUG: 'true', APP_URL: origin, APP_KEY: 'base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=',
  DB_CONNECTION: 'sqlite', DB_DATABASE: `${out}/lab.sqlite`, DB_URL: '', DATABASE_URL: '', FLABS_DB_DATABASE: `${out}/lab.sqlite`,
  CACHE_STORE: 'database', SESSION_DRIVER: 'database', QUEUE_CONNECTION: 'sync', BROADCAST_CONNECTION: 'null',
  COUNCIL_OWNERS: 'owner@example.test', COUNCIL_NOTIFY_GENIE: 'false', FLABS_SITE_LIVE_ENABLED: 'false', FLABS_STEP_UP: 'true',
  FLABS_LOCAL_CONFIG: `${out}/absent-local.json`, FLABS_REPORT_LAB_ERRORS: 'false', FLABS_FILE_LEARNINGS: 'false',
  PASSKEYS_RP_ID: 'localhost', PASSKEYS_ORIGINS: origin, LOG_CHANNEL: 'single',
});
const php = (args) => {
  const r = spawnSync('php', args, { cwd: root, env, encoding: 'utf8', windowsHide: true });
  assert.equal(r.status, 0, r.stdout + r.stderr);
  return r.stdout;
};
php(['artisan', 'migrate', '--force', '--no-interaction']);
const serverLog = openSync(`${out}/server.log`, 'wx');
const server = spawn('php', ['-S', `127.0.0.1:${port}`, '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'], { cwd: `${root}public`, env, stdio: ['ignore', serverLog, serverLog], windowsHide: true });
closeSync(serverLog);
let browser;
let page;
const results = [];
const step = (name) => { results.push(name); console.log(`ok  ${name}`); };
try {
  let ready = false;
  for (let i = 0; i < 100; i++) {
    const code = await fetch(`http://127.0.0.1:${port}/owner/passkeys`).then(async (r) => { await r.text(); return r.status; }).catch(() => 0);
    if (code === 200) { ready = true; break; }
    await new Promise((resolve) => setTimeout(resolve, 200));
  }
  assert.ok(ready, 'Private PHP server did not become ready.');
  browser = await chromium.launch({ headless: true });
  const context = await browser.newContext();
  page = await context.newPage();
  page.setDefaultTimeout(20_000);
  const errors = [];
  page.on('pageerror', (error) => errors.push(error.message));
  const cdp = await context.newCDPSession(page);
  await cdp.send('WebAuthn.enable');
  const authenticatorOptions = { protocol: 'ctap2', transport: 'internal', hasResidentKey: true, hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true };
  const { authenticatorId: firstDevice } = await cdp.send('WebAuthn.addVirtualAuthenticator', { options: authenticatorOptions });
  const post = (path, body = {}) => page.evaluate(async ({ path, body }) => {
    const token = document.querySelector('meta[name=csrf-token]')?.content;
    const cookie = document.cookie.split('; ').find((value) => value.startsWith('XSRF-TOKEN='));
    const res = await fetch(path, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', Accept: 'application/json',
      ...(token ? { 'X-CSRF-TOKEN': token } : cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice(11)) } : {}) }, body: JSON.stringify(body) });
    return { status: res.status, body: await res.json().catch(() => null) };
  }, { path, body });
  const proofFor = (challenge) => page.evaluate(async (challenge) => {
    const b64 = (value) => Uint8Array.from(atob(value.replace(/-/g, '+').replace(/_/g, '/') + '==='.slice((value.length + 3) % 4)), (c) => c.charCodeAt(0));
    const enc = (value) => btoa(String.fromCharCode(...new Uint8Array(value))).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
    const pk = challenge.publicKey;
    const credential = await navigator.credentials.get({ publicKey: { challenge: b64(pk.challenge), rpId: pk.rpId, userVerification: pk.userVerification,
      allowCredentials: (pk.allowCredentials ?? []).map((c) => ({ type: 'public-key', id: b64(c.id) })) } });
    return { state: challenge.state, response: { id: credential.id, rawId: enc(credential.rawId), type: 'public-key', clientExtensionResults: {}, response: {
      clientDataJSON: enc(credential.response.clientDataJSON), authenticatorData: enc(credential.response.authenticatorData), signature: enc(credential.response.signature),
      userHandle: credential.response.userHandle ? enc(credential.response.userHandle) : null } } };
  }, challenge);
  await page.goto(`${origin}/owner/passkeys`);
  await page.locator('[data-testid="break-glass-open"]').waitFor();
  await page.click('[data-fancy-passkey-action="enroll"]');
  await page.locator('[data-fancy-passkey-item]').first().waitFor();
  assert.equal(await page.locator('[data-testid="break-glass-open"]').count(), 0);
  step('first-enrolment-is-the-audited-break-glass');

  const denied = await post('/owner/passkeys/register/options');
  assert.equal(denied.status, 428);
  assert.equal(denied.body.error.step_up.method, 'passkey');
  step('a-second-enrolment-requires-an-authenticator');
  // Chromium supports one internal authenticator; the second device is a USB key.
  // Enrol the second credential on a different device. The first device must
  // answer the existing-key step-up; then the second handles creation, because
  // excludeCredentials correctly prevents reenrolling the first device.
  const { authenticatorId: secondDevice } = await cdp.send('WebAuthn.addVirtualAuthenticator', { options: { ...authenticatorOptions, transport: 'usb', automaticPresenceSimulation: false } });
  const switchDevice = async (route) => {
    const response = await route.fetch();
    if (response.status() === 200) {
      await cdp.send('WebAuthn.setAutomaticPresenceSimulation', { authenticatorId: firstDevice, enabled: false });
      await cdp.send('WebAuthn.setAutomaticPresenceSimulation', { authenticatorId: secondDevice, enabled: true });
    }
    await route.fulfill({ response });
  };
  await page.route('**/owner/passkeys/register/options', switchDevice);
  await page.click('[data-fancy-passkey-action="enroll"]');
  await page.waitForFunction(() => document.querySelectorAll('[data-fancy-passkey-item]').length === 2);
  await page.unroute('**/owner/passkeys/register/options', switchDevice);
  step('a-second-passkey-enrols-with-a-fresh-step-up');

  const id = await page.locator('[data-fancy-passkey-item]').first().getAttribute('data-fancy-passkey-item');
  assert.ok(id);
  const asked = await post('/owner/passkeys/register/options');
  assert.equal(asked.status, 428);
  const proof = await proofFor(asked.body.error.step_up);
  const misused = await post(`/owner/passkeys/${id}/revoke`, { step_up: proof });
  assert.equal(misused.status, 403);
  assert.equal(misused.body.error.reason, 'action_mismatch');
  const spent = await post('/owner/passkeys/register/options', { step_up: proof });
  assert.equal(spent.status, 403);
  assert.equal(spent.body.error.reason, 'challenge_not_found');
  step('a-proof-for-another-action-is-refused-and-spent');

  await page.locator('[data-fancy-passkey-action="revoke"]').first().click();
  await page.click('[data-fancy-passkey-action="confirm-revoke"]');
  await page.waitForFunction(() => document.querySelectorAll('[data-fancy-passkey-item]').length === 1);
  step('revocation-uses-a-fresh-step-up');
  await page.click('[data-fancy-passkey-action="revoke"]');
  await page.click('[data-fancy-passkey-action="confirm-revoke"]');
  const last = page.locator('[data-fancy-passkey-surface="owner-passkeys"] [data-fancy-passkey-error]');
  await last.waitFor();
  assert.equal(await last.getAttribute('data-fancy-passkey-error'), 'last_passkey');
  step('the-last-passkey-cannot-be-revoked');

  const inspect = JSON.parse(php(['tests/browser/owner-step-up.php']));
  assert.equal(inspect.events.filter((event) => event.type === 'owner.passkey_enrolled').length, 2);
  assert.equal(inspect.events.filter((event) => event.type === 'owner.passkey_revoked').length, 1);
  assert.equal(inspect.events.find((event) => event.type === 'owner.passkey_enrolled').break_glass, true);
  assert.deepEqual(inspect.events.filter((event) => event.type === 'owner.step_up_refused').map((event) => event.reason), ['action_mismatch', 'challenge_not_found']);
  assert.ok(inspect.trail.length >= 3 && inspect.trail.every((event) => event.ok), JSON.stringify(inspect.trail));
  assert.equal(inspect.chain.ok, true);
  php(['artisan', 'lab:step-up-verify']);
  assert.deepEqual(errors, []);
  step('the-audit-chain-and-every-retained-step-up-verify');
  await page.screenshot({ path: `${out}/owner-passkeys.png`, fullPage: true });
  writeFileSync(`${out}/result.json`, JSON.stringify({ success: true, results, pageErrors: errors }, null, 2) + '\n');
} catch (error) {
  if (page) await page.screenshot({ path: `${out}/failure.png`, fullPage: true }).catch(() => null);
  throw error;
} finally {
  if (browser) await browser.close();
  if (server.exitCode === null) {
    const closed = new Promise((resolve) => server.once('close', resolve));
    server.kill();
    await closed;
  }
  await assert.rejects(fetch(`http://127.0.0.1:${port}/owner/passkeys`), 'Owned PHP server must be stopped.');
}
