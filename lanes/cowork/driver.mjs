// The `cowork` benchmark's driver (App\Lab\Cowork\CoworkRunner).
//
//   node driver.mjs <job.json> <result.json>
//
// Starts the Laravel host twice from the host's directory
// (once with nothing bound, CW_BIND=none; once with the lab's scenario
// bindings), puts a FRONT before the bound host (this process: the built
// browser app plus a reverse proxy), and runs every scenario in ONE headless
// browser, one context per peer. Input is real browser input (Playwright's
// keyboard and mouse are trusted events), which is what co-work control must
// block. Every websocket frame and every /cowork request body each peer sent
// or received is captured.
//
// The driver records FACTS; the lab judges them (App\Lab\Cowork\CoworkChecks).
// The socket server is Genie's WebSockets service (Pusher protocol), whose
// connection this process inherits as REVERB_* (job.pass_env names them;
// no value is ever written to the job, a log or the result).
// Nothing is downloaded: the browser is the one the sidecar's Playwright
// already has, or the channel the job names. Headless, always.
import { spawn } from 'node:child_process';
import { createServer, request as httpRequest } from 'node:http';
import { createServer as createNetServer } from 'node:net';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { extname, join, normalize } from 'node:path';
import { pathToFileURL } from 'node:url';
import { loadedPackages } from '../node/kit-site/loaded.mjs';

const [, , jobPath, resultPath] = process.argv;
const job = JSON.parse(readFileSync(jobPath, 'utf8'));
const { chromium } = await import(pathToFileURL(job.playwright).href);

const result = { scenarios: [], coverage: null, errors: [], browser: null, timing: {} };
const coverageEntries = [];
const started = Date.now();
const children = [];
mkdirSync(join(job.out, 'screenshots'), { recursive: true });
const write = () => writeFileSync(resultPath, JSON.stringify(result, null, 1));

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const freePort = () => new Promise((resolve, reject) => {
  const s = createNetServer();
  s.once('error', reject);
  s.listen(0, '127.0.0.1', () => { const { port } = s.address(); s.close(() => resolve(port)); });
});

// ------------------------------------------------------------ the processes

// Genie's socket connection, read BEFORE the cleared names are dropped.
const socketEnv = Object.fromEntries((job.pass_env ?? []).map((name) => [name, process.env[name] ?? '']));
const baseEnv = (() => {
  const env = { ...process.env };
  for (const name of job.clear_env ?? []) delete env[name];
  return { ...env, ...job.env, ...socketEnv };
})();

function spawnIn(command, port, extra) {
  const argv = command.map((part) => part.replace('{port}', String(port)));
  const child = spawn(argv[0], argv.slice(1), { cwd: job.host_dir, env: { ...baseEnv, ...extra }, stdio: ['pipe', 'pipe', 'pipe'], windowsHide: true });
  let log = '';
  child.stdout.on('data', (d) => { log = (log + d).slice(-4000); });
  child.stderr.on('data', (d) => { log = (log + d).slice(-4000); });
  children.push(child);
  return { child, logs: () => log };
}

function httpCall(port, method, path, { headers = {}, body } = {}) {
  return new Promise((resolve, reject) => {
    const req = httpRequest({ host: '127.0.0.1', port, path, method, headers: { Accept: 'application/json', ...(body === undefined ? {} : { 'Content-Type': 'application/json' }), ...headers } }, (res) => {
      let text = '';
      res.on('data', (d) => { text += d; });
      res.on('end', () => {
        let parsed = null;
        try { parsed = JSON.parse(text); } catch { parsed = null; }
        resolve({ status: res.statusCode, body: parsed, cookies: (res.headers['set-cookie'] ?? []).map((c) => c.split(';')[0]) });
      });
    });
    req.on('error', reject);
    req.setTimeout(15_000, () => req.destroy(new Error('timeout')));
    req.end(body === undefined ? undefined : JSON.stringify(body));
  });
}

async function startHost(extra) {
  const port = await freePort();
  const proc = spawnIn(job.backend.command, port, extra);
  const deadline = Date.now() + 60_000;
  while (Date.now() < deadline) {
    if (proc.child.exitCode !== null) throw new Error(`the host exited ${proc.child.exitCode}: ${proc.logs()}`);
    const health = await httpCall(port, 'GET', '/lab/health').catch(() => null);
    if (health?.status === 200) return port;
    await sleep(150);
  }
  throw new Error(`the host did not start: ${proc.logs()}`);
}

// ------------------------------------------------------------------ the front

const TYPES = { '.html': 'text/html; charset=utf-8', '.js': 'text/javascript', '.css': 'text/css', '.map': 'application/json', '.svg': 'image/svg+xml' };

function front(backendPort) {
  return createServer((req, res) => {
    const path = new URL(req.url, 'http://front').pathname;
    const isApp = req.method === 'GET' && !path.startsWith('/cowork/') && !path.startsWith('/lab/');
    if (isApp) {
      const file = path.startsWith('/assets/') ? normalize(join(job.dist, path)) : join(job.dist, 'index.html');
      if (!file.startsWith(normalize(job.dist)) || !existsSync(file)) {
        res.writeHead(404);
        return res.end();
      }
      res.writeHead(200, { 'Content-Type': TYPES[extname(file)] ?? 'application/octet-stream', 'Cache-Control': 'no-store' });
      return res.end(readFileSync(file));
    }
    const upstream = httpRequest({ host: '127.0.0.1', port: backendPort, path: req.url, method: req.method, headers: req.headers }, (up) => {
      res.writeHead(up.statusCode ?? 502, up.headers);
      up.pipe(res);
    });
    upstream.on('error', () => {
      res.writeHead(502, { 'Content-Type': 'application/json' });
      res.end('{"reason":"backend_unreachable"}');
    });
    req.pipe(upstream);
  });
}

// ---------------------------------------------------------------- the scenarios

const scenarioFile = job.env.CW_SCENARIO;
const writeScenario = (s) => writeFileSync(scenarioFile, JSON.stringify(s));
const all = (refs) => Object.fromEntries(refs.map((r) => [r, ['*']]));

let browser;
let frontUrl;
let wsUrl;
const peers = [];

async function openPeer(ref, query = '') {
  const context = await browser.newContext({ viewport: { width: 900, height: 700 } });
  const page = await context.newPage();
  const wire = { frames: [], bodies: [], intentsSent: [] };
  const socket = { client_sent: 0, client_received: 0, errors: [] };
  page.on('websocket', (ws) => {
    ws.on('framesent', (f) => {
      const payload = String(f.payload);
      wire.frames.push({ dir: 'sent', payload });
      if (payload.includes('"event":"client-')) socket.client_sent += 1;
    });
    ws.on('framereceived', (f) => {
      const payload = String(f.payload);
      wire.frames.push({ dir: 'received', payload });
      if (payload.includes('"event":"client-')) socket.client_received += 1;
      // The server's own refusals (e.g. client events not enabled for the app).
      if (payload.includes('pusher:error')) socket.errors.push(payload.slice(0, 300));
    });
  });
  page.on('request', (r) => {
    const url = new URL(r.url());
    if (!url.pathname.startsWith('/cowork/')) return;
    const body = r.postData() ?? '';
    wire.bodies.push({ path: url.pathname, body });
    wire.lastRequestAt = Date.now();
    if (url.pathname.endsWith('/intents')) {
      let kind = null;
      try { kind = JSON.parse(body)?.intent?.kind ?? null; } catch { kind = null; }
      wire.intentsSent.push({ at: Date.now(), kind });
    }
  });
  // The server's verdict on every intent, with the value it carried (field intents only).
  wire.answers = [];
  page.on('response', (r) => {
    const url = new URL(r.url());
    if (!url.pathname.endsWith('/intents')) return;
    let intent = null;
    try { intent = JSON.parse(r.request().postData() ?? 'null')?.intent ?? null; } catch { intent = null; }
    wire.answers.push({ at: Date.now(), status: r.status(), kind: intent?.kind ?? null, value: intent?.kind === 'field' ? intent.value : undefined });
  });
  page.on('pageerror', (e) => result.errors.push(`${ref} page error: ${String(e).slice(0, 300)}`));
  await page.coverage.startJSCoverage({ resetOnNavigation: false });
  await page.goto(`${frontUrl}/?peer=${ref}&ws=${encodeURIComponent(wsUrl)}${query}`);
  await page.waitForFunction(() => typeof window.lab === 'object');
  await page.evaluate(() => window.lab.health());
  const peer = { ref, context, page, wire, socket };
  peers.push(peer);
  return peer;
}

async function closeAll() {
  for (const p of peers.splice(0)) {
    coverageEntries.push(...(await p.page.coverage.stopJSCoverage().catch(() => [])));
    await p.context.close().catch(() => null);
  }
}

const lab = (peer, fn, arg) => peer.page.evaluate(fn, arg);
/** What the peers' websockets said about client events (whispers): counts and the server's errors. */
const socketFacts = (...list) => ({
  client_sent: list.reduce((n, p) => n + p.socket.client_sent, 0),
  client_received: list.reduce((n, p) => n + p.socket.client_received, 0),
  errors: [...new Set(list.flatMap((p) => p.socket.errors))].slice(0, 5),
});
const state = (peer) => lab(peer, () => window.lab.state());
const asAnswer = (d) => (d && typeof d === 'object' && 'allow' in d ? (d.allow ? { status: 200 } : { status: d.status, reason: d.reason }) : d);

async function until(check, ms = 5_000, every = 100) {
  const deadline = Date.now() + ms;
  for (;;) {
    const value = await check();
    if (value || Date.now() > deadline) return value;
    await sleep(every);
  }
}

/** Start a session as `subject`, join `others`, connect everyone; returns the id. */
async function session(scenario, subject, others, { join = true } = {}) {
  writeScenario(scenario);
  const start = await lab(subject, () => window.lab.start());
  const id = start.body?.id ?? start.body?.session?.id;
  if (!id) throw new Error(`the session did not start: ${JSON.stringify(start)}`);
  // presenceRouting: `server` on Genie's Sockudo, `direct` on fancy-sockets (SocketServer).
  const client = { config: scenario.config, grants: scenario.grants, starter: subject.ref, presenceRouting: job.presence_routing ?? 'server' };
  await lab(subject, ([i, c]) => window.lab.connect(i, c), [id, client]);
  const joins = [];
  for (const other of others) {
    if (join) joins.push(await lab(other, (i) => window.lab.join(i), id));
    await lab(other, ([i, c]) => window.lab.connect(i, c), [id, client]);
  }
  return { id, start, joins, client };
}

async function typeInto(peer, handle, text, delay = 40) {
  await lab(peer, (h) => document.querySelector(`[data-co-handle="${h}"]`)?.focus(), handle);
  await peer.page.keyboard.type(text, { delay });
}
const valueOf = async (peer, handle) => (await state(peer)).values[handle];
async function clickNav(peer, path) {
  await peer.page.click(`[data-lab-nav="${path}"]`);
}

async function scenario(name, run) {
  const row = { name };
  try {
    Object.assign(row, await run());
  } catch (error) {
    row.error = String(error?.stack ?? error).slice(0, 1200);
    await Promise.all(peers.map((p, i) => p.page.screenshot({ path: join(job.out, 'screenshots', `${name}-${i}.png`) }).catch(() => null)));
  } finally {
    await closeAll();
    result.scenarios.push(row);
    write();
  }
}

// ---------------------------------------------------------------- the run

try {
  const missing = (job.pass_env ?? []).filter((name) => !socketEnv[name]);
  if (missing.length) throw new Error(`no Genie WebSockets connection in this process (missing ${missing.join(', ')})`);
  const shared = {};
  // The browser connects to the same service the host publishes to.
  const wsScheme = socketEnv.REVERB_SCHEME === 'https' ? 'wss' : 'ws';
  wsUrl = `${wsScheme}://${socketEnv.REVERB_HOST}:${socketEnv.REVERB_PORT}/app/${socketEnv.REVERB_APP_KEY}`;

  // ---- 1. nothing works until configured: a host with nothing bound.
  const unboundPort = await startHost({ ...shared, CW_BIND: 'none' });
  await scenario('nothing-until-configured', async () => {
    const health = await httpCall(unboundPort, 'GET', '/lab/health');
    const xsrf = health.cookies.find((c) => c.startsWith('XSRF-TOKEN='));
    const headers = { Cookie: health.cookies.join('; '), 'X-Lab-Peer': 'ann', ...(xsrf ? { 'X-XSRF-TOKEN': decodeURIComponent(xsrf.slice(11)) } : {}) };
    const pick = (r) => ({ status: r.status, reason: r.body?.reason ?? null });
    const start = await httpCall(unboundPort, 'POST', '/cowork/sessions', { headers, body: { mode: 'start' } });
    const fake = '01JZ0000000000000000000000';
    return {
      start: pick(start),
      session_created: start.status === 201,
      join: pick(await httpCall(unboundPort, 'POST', `/cowork/sessions/${fake}/join`, { headers, body: {} })),
      intent: pick(await httpCall(unboundPort, 'POST', `/cowork/sessions/${fake}/intents`, { headers, body: { intent: { kind: 'scroll', y: 1 }, view: 'ann', revision: 0 } })),
      channel: pick(await httpCall(unboundPort, 'POST', '/cowork/auth', { headers, body: { socket_id: '1.2', channel_name: `presence-cowork.session.${fake}` } })),
    };
  });

  // ---- the bound host, behind the front.
  const boundPort = await startHost(shared);
  const server = front(boundPort);
  const frontPort = await freePort();
  await new Promise((r) => server.listen(frontPort, '127.0.0.1', r));
  frontUrl = `http://127.0.0.1:${frontPort}`;

  browser = await chromium.launch({
    headless: true,
    ...(job.channel ? { channel: job.channel } : {}),
    ...(job.executablePath ? { executablePath: job.executablePath } : {}),
  });
  result.browser = browser.version();

  // ---- 2. consent none / notify / accept.
  for (const mode of ['none', 'notify', 'accept']) {
    await scenario(`consent-${mode}`, async () => {
      const ann = await openPeer('ann');
      const ben = await openPeer('ben');
      const sc = { config: { consent: mode, control: { mode: 'free' } }, members: ['ann', 'ben'], grants: all(['ann', 'ben']) };
      const facts = {};
      if (mode === 'accept') {
        const s = await session(sc, ann, [], { join: false });
        facts.start = s.start;
        facts.join_before = await lab(ben, (i) => window.lab.join(i), s.id).then((r) => ({ status: r.status, reason: r.body?.reason ?? null }));
        facts.consent = await lab(ann, (i) => window.lab.consent(i), s.id);
        facts.join = await lab(ben, (i) => window.lab.join(i), s.id);
        await lab(ben, ([i, c]) => window.lab.connect(i, c), [s.id, s.client]);
      } else {
        const s = await session(sc, ann, [ben]);
        facts.start = s.start;
        facts.join = s.joins[0];
      }
      facts.peers_seen = await until(async () => ((await state(ann)).peers.length >= 2 ? (await state(ann)).peers.length : 0), 6_000);
      await sleep(400);
      facts.indicator = { subject: (await state(ann)).indicator, peer: (await state(ben)).indicator };
      for (const k of ['start', 'join', 'consent']) if (facts[k]) facts[k] = { status: facts[k].status, reason: facts[k].body?.reason ?? null };
      return facts;
    });
  }

  // ---- 3. ranked precedence, real input blocking, hand-back at idleMs.
  await scenario('ranked-precedence', async () => {
    const user = await openPeer('user');
    const admin = await openPeer('admin');
    const idleMs = 3000;
    const sc = {
      config: { consent: 'notify', control: { mode: 'ranked', rank: { admin: 10, user: 1 }, idleMs } },
      members: ['user', 'admin'],
      grants: { admin: ['*'], user: ['start', 'join', 'follow', 'intent:*', 'view:user'] },
    };
    await session(sc, user, [admin]);
    await until(async () => (await state(user)).peers.length >= 2, 6_000);

    const adminActedAt = await lab(admin, () => Date.now());
    await lab(admin, () => window.lab.send({ kind: 'field', handle: 'name', value: 'from-admin' }, { view: 'user' }));
    const landed = (await until(async () => (await valueOf(user, 'name')) === 'from-admin', 8_000)) === true;
    // idleMs counts from when the user's browser committed the admin's write,
    // which a remote socket service can deliver well after the click.
    const landedAt = await lab(user, () => Date.now());
    const blockedUntil = await until(async () => (await lab(user, () => window.lab.snapshot()?.blocked?.until ?? 0)) || 0, 3_000);
    const attribute = (await state(user)).blocked;

    // While blocked: real keys and a real click, and real pointer movement.
    const sentBefore = user.wire.intentsSent.length;
    await typeInto(user, 'email', 'zz');
    const typedWhile = (await valueOf(user, 'email')).includes('z');
    const clicksBefore = (await state(user)).clicks;
    const box = await user.page.locator('[data-lab-click]').boundingBox();
    await user.page.mouse.click(box.x + box.width / 2, box.y + box.height / 2);
    const clickLanded = (await state(user)).clicks !== clicksBefore;
    const movesBefore = (await state(user)).moves;
    await user.page.mouse.move(20, 20);
    await user.page.mouse.move(300, 220, { steps: 6 });
    const moved = (await state(user)).moves > movesBefore;
    // Movement stays free, and under server presence routing it is a `cursor`
    // intent: only the person's ACTIONS count as sent while blocked.
    const userIntentsSent = user.wire.intentsSent.slice(sentBefore).filter((i) => i.kind !== 'cursor' && i.kind !== 'activity').length;

    const nowIn = () => lab(user, () => Date.now());
    const waitUntil = async (t) => { const d = t - (await nowIn()); if (d > 0) await sleep(d); };
    await waitUntil(blockedUntil - job.margin_ms);
    await typeInto(user, 'email', 'b', 0);
    const justBefore = { typed_landed: (await valueOf(user, 'email')).includes('b'), at: await nowIn() };
    await waitUntil(blockedUntil + job.margin_ms);
    await typeInto(user, 'email', 'c', 0);
    const justAfter = { typed_landed: (await valueOf(user, 'email')).includes('c'), at: await nowIn(), attribute: (await state(user)).blocked };

    await lab(admin, () => window.lab.send({ kind: 'field', handle: 'name', value: 'again' }, { view: 'user' }));
    await until(async () => (await valueOf(user, 'name')) === 'again', 8_000);
    await typeInto(user, 'email', 'd', 0);
    const reblock = { typed_landed: (await valueOf(user, 'email')).includes('d') };

    return {
      landed, attribute, idle_ms: idleMs, admin_acted_at: adminActedAt, landed_at: landedAt, blocked_until: blockedUntil,
      while_blocked: { typed_landed: typedWhile, click_landed: clickLanded, moved, user_intents_sent: userIntentsSent },
      just_before: justBefore, just_after: justAfter, reblock,
    };
  });

  // ---- 4a. follow.
  await scenario('follow-leader', async () => {
    const lea = await openPeer('lea');
    const fol = await openPeer('fol');
    await session({ config: { consent: 'none', control: { mode: 'free' } }, members: ['lea', 'fol'], grants: all(['lea', 'fol']) }, lea, [fol]);
    await until(async () => (await state(fol)).peers.length >= 2, 6_000);
    const follow = asAnswer(await lab(fol, () => window.lab.follow('lea')));
    await sleep(300);
    await clickNav(lea, '/orders');
    await until(async () => (await state(fol)).route === '/orders', 5_000);
    const leaderRoute = (await state(lea)).route;
    const followerRoute = (await state(fol)).route;
    await lab(fol, () => window.lab.unfollow());
    await sleep(1_200); // the visit rate limit is one per second
    await clickNav(lea, '/elsewhere');
    await sleep(1_500);
    return { follow, visited: '/orders', leader_route: leaderRoute, follower_route: followerRoute, visited_after_unfollow: '/elsewhere', unfollowed_route: (await state(fol)).route };
  });

  // ---- 4b. drive needs drive + control.
  await scenario('drive-needs-control', async () => {
    const own = await openPeer('own');
    const drv = await openPeer('drv');
    const nod = await openPeer('nod');
    const s = await session({
      config: { consent: 'none', control: { mode: 'baton' } },
      members: ['own', 'drv', 'nod'],
      grants: { own: ['*'], drv: ['*'], nod: ['join', 'intent:*', 'view:*'] },
    }, own, [drv, nod]);
    await until(async () => (await state(own)).peers.length >= 3, 6_000);
    const body = { intent: { kind: 'field', handle: 'name', value: 'driven' }, view: 'own', revision: 0 };
    const pick = (r) => ({ status: r.status, reason: r.body?.reason ?? null });
    const beforeGrant = pick(await lab(drv, ([i, b]) => window.lab.raw(`/cowork/sessions/${i}/intents`, b), [s.id, body]));
    await sleep(800);
    const landedBefore = (await valueOf(own, 'name')) === 'driven';
    const withoutDrive = pick(await lab(nod, ([i, b]) => window.lab.raw(`/cowork/sessions/${i}/intents`, b), [s.id, body]));
    const grant = asAnswer(await lab(own, () => window.lab.grant('drv')));
    await until(async () => (await lab(drv, () => window.lab.snapshot()?.control?.own?.holder)) === 'drv', 5_000);
    const afterGrant = asAnswer(await lab(drv, () => window.lab.send({ kind: 'field', handle: 'name', value: 'driven' }, { view: 'own' })));
    const landedAfter = (await until(async () => (await valueOf(own, 'name')) === 'driven', 5_000)) === true;
    return { before_grant: beforeGrant, landed_before_grant: landedBefore, without_drive: withoutDrive, grant, after_grant: afterGrant, landed_after_grant: landedAfter };
  });

  // ---- 4c. independent views.
  await scenario('independent-views', async () => {
    const ivy = await openPeer('ivy');
    const jon = await openPeer('jon');
    await session({ config: { consent: 'none', control: { mode: 'free' } }, members: ['ivy', 'jon'], grants: all(['ivy', 'jon']) }, ivy, [jon]);
    await until(async () => (await state(jon)).peers.length >= 2, 6_000);
    // Navigation changes the DOM before its async report updates either session.
    // Judge cursors only once both mirrors (including their own view) agree.
    const waitRoutes = async (ivyRoute, jonRoute, ms) => {
      const ready = await until(async () => {
        const [left, right] = await Promise.all([state(ivy), state(jon)]);
        return left.route === ivyRoute && right.route === jonRoute
          && [left, right].every((s) => s.peers.find((p) => p.ref === 'ivy')?.route === ivyRoute
            && s.peers.find((p) => p.ref === 'jon')?.route === jonRoute);
      }, ms);
      if (!ready) throw new Error(`independent views: routes did not settle (${ivyRoute}, ${jonRoute})`);
    };
    await clickNav(ivy, '/a');
    await waitRoutes('/a', '/', job.cursor_wait_ms);
    await clickNav(jon, '/b');
    await waitRoutes('/a', '/b', job.cursor_wait_ms);
    const cursorOf = async (peer, ref) => (await state(peer)).peers.find((p) => p.ref === ref)?.cursor ?? null;
    // Three moves: each server-routed cursor is one publish (~1.25 s here, serial),
    // so a longer wiggle only builds a queue the next reading would wait behind.
    let wiggles = 0;
    const wiggle = async () => {
      wiggles += 1;
      for (let i = 0; i < 3; i++) {
        await ivy.page.mouse.move(100 + i * 30 + wiggles, 150 + i * 10);
        await sleep(120);
      }
      return { x: 160 + wiggles, y: 170 };
    };
    // Apart: wait as long as a delivery could take (job.cursor_wait_ms), or a
    // cursor still in flight would read as "not shown".
    await wiggle();
    let apart = null;
    const apartUntil = Date.now() + job.cursor_wait_ms;
    while (Date.now() < apartUntil && apart === null) {
      apart = await cursorOf(jon, 'ivy');
      await sleep(100);
    }
    const routes = [(await state(ivy)).route, (await state(jon)).route];
    await sleep(1_100);
    await clickNav(jon, '/a');
    await waitRoutes('/a', '/a', job.cursor_wait_ms);
    const last = await wiggle();
    const together = await until(() => cursorOf(jon, 'ivy'), job.cursor_wait_ms, 50);
    // Let the wiggle's queue drain before sampling, so no sample waits behind it.
    await until(async () => { const c = await cursorOf(jon, 'ivy'); return c && c.x === last.x && c.y === last.y; }, job.cursor_wait_ms * 2, 50);

    // Latency, one move at a time: from the sending page's move to the other
    // page showing exactly that position. Each sample waits for its own arrival,
    // so it measures one cursor's trip, not a queue.
    const samples = [];
    for (let i = 0; i < job.cursor_samples; i++) {
      const x = 400 + (i % 10) * 11 + Math.floor(i / 10) * 3;
      const y = 300 + i;
      await sleep(150);
      const t0 = Date.now();
      await ivy.page.mouse.move(x, y);
      const hit = await until(async () => { const c = await cursorOf(jon, 'ivy'); return c && c.x === x && c.y === y ? Date.now() : 0; }, job.cursor_wait_ms, 20);
      samples.push(hit ? hit - t0 : null);
    }
    // A burst: continuous movement for 2 s, then how long until the LAST
    // position shows. On a serial, single-threaded publisher this is the queue.
    const burstEnd = { x: 777, y: 555 };
    const burstStart = Date.now();
    for (let i = 0; i < 20; i++) {
      await ivy.page.mouse.move(500 + i * 9, 200 + i * 7);
      await sleep(100);
    }
    await ivy.page.mouse.move(burstEnd.x, burstEnd.y);
    const movedAt = Date.now();
    const drained = await until(async () => { const c = await cursorOf(jon, 'ivy'); return c && c.x === burstEnd.x && c.y === burstEnd.y ? Date.now() : 0; }, 60_000, 50);
    const sorted = samples.filter((s) => s !== null).sort((a, b) => a - b);
    const pct = (q) => (sorted.length ? sorted[Math.min(sorted.length - 1, Math.ceil(q * sorted.length) - 1)] : null);
    return {
      routes, cursor_seen_apart: apart !== null, cursor_seen_together: together !== null, client_events: socketFacts(ivy, jon),
      cursor_wait_ms: job.cursor_wait_ms,
      latency: { samples: samples.length, arrived: sorted.length, p50_ms: pct(0.5), p95_ms: pct(0.95), max_ms: sorted.at(-1) ?? null, all_ms: samples },
      burst: { moves: 21, burst_ms: movedAt - burstStart, last_shown_after_ms: drained ? drained - movedAt : null },
    };
  });

  // ---- 5. masked fields never leave the browser.
  await scenario('masked-fields', async () => {
    const mia = await openPeer('mia');
    const max = await openPeer('max');
    await session({ config: { consent: 'none', control: { mode: 'free' } }, members: ['mia', 'max'], grants: all(['mia', 'max']) }, mia, [max]);
    await until(async () => (await state(max)).peers.length >= 2, 6_000);
    const secrets = { pin: 'S3cret-PIN-4417', card: '4242424242424242' };
    const control = 'visible-name-8812';
    await typeInto(mia, 'name', control, 150);
    await typeInto(mia, 'pin', secrets.pin, 60);
    // The field-active indicator rides the same serial queue as everything else
    // the sender reports, so it is watched for during the whole drain below.
    let active = null;
    const watchActive = async () => {
      if (active === null) active = (await state(max)).peers.find((p) => p.ref === 'mia')?.activeField ?? null;
    };
    await typeInto(mia, 'card', secrets.card, 60);
    const captured = () => [mia, max].flatMap((p) => [
      ...p.wire.frames.map((f) => ({ where: `${p.ref} websocket ${f.dir}`, text: f.payload })),
      ...p.wire.bodies.map((b) => ({ where: `${p.ref} POST ${b.path}`, text: b.body })),
    ]);
    // Every report and activity is one serial publish (~1.25 s here), so the
    // sender is still sending long after the typing ends: judge only once its
    // network has been quiet for 3 s, so every queued frame is in the capture.
    const typedAt = Date.now();
    await until(async () => { await watchActive(); return Date.now() - (mia.wire.lastRequestAt ?? 0) > 3_000; }, job.masked_drain_ms, 250);
    await watchActive();
    const drainedAfterMs = Date.now() - typedAt;
    const everything = captured();
    const onWire = [];
    for (const [kind, secret] of Object.entries(secrets)) {
      for (const item of everything) if (item.text.includes(secret)) onWire.push(`${kind} in ${item.where}`);
    }
    const maxDom = await max.page.content();
    return {
      secrets_on_wire: [...new Set(onWire)],
      secret_in_peer_dom: Object.values(secrets).some((s) => maxDom.includes(s)),
      active_indicator: active !== null,
      control_on_wire: everything.some((item) => item.text.includes(control)),
      frames_captured: everything.filter((i) => i.where.includes('websocket')).length,
      client_events: socketFacts(mia, max),
      drained_after_ms: drainedAfterMs,
      intents_sent: mia.wire.intentsSent.reduce((n, i) => ({ ...n, [i.kind]: (n[i.kind] ?? 0) + 1 }), {}),
    };
  });

  // ---- 6. middleware denials, answered by the server.
  await scenario('middleware-denials', async () => {
    const zed = await openPeer('zed');
    // A configured limit on app intents per MINUTE: each publish to the remote
    // socket service costs about a second (TLS, measured), so no per-second
    // limit is reachable from one sender, while a per-minute one always is.
    const rateLimit = 2;
    const s = await session({ config: { consent: 'none', control: { mode: 'free' }, rate: { appPerMinute: rateLimit } }, members: ['zed'], grants: all(['zed']) }, zed, []);
    const post = async (body) => {
      const r = await lab(zed, ([i, b]) => window.lab.raw(`/cowork/sessions/${i}/intents`, b), [s.id, body]);
      return { status: r.status, reason: r.body?.reason ?? null };
    };
    const allowed = await post({ intent: { kind: 'scroll', y: 1 }, view: 'zed', revision: 0 });
    const offOrigin = await post({ intent: { kind: 'visit', url: 'https://evil.example/' }, view: 'zed', revision: 0 });
    const oversize = await post({ intent: { kind: 'field', handle: 'name', value: 'x'.repeat(9000) }, view: 'zed', revision: 0 });
    const host = await post({ intent: { kind: 'app', topic: 'lab.blocked', payload: 1 } });
    let rate = null;
    const burstStarted = Date.now();
    for (let i = 0; i < rateLimit + 2; i++) {
      const r = await post({ intent: { kind: 'app', topic: 'lab.note', payload: i } });
      if (r.status === 429) { rate = { ...r, nth: i + 1, after_ms: Date.now() - burstStarted }; break; }
    }
    return { allowed, off_origin: offOrigin, oversize, host, rate, rate_limit: rateLimit };
  });

  // ---- 7. Mirrored co-work (draft amendment): useCoworkSession with inline
  // objects, sharedFields, bindCoworkDom, session-scope ranking, mutual follow on one
  // route, presence through the server, a channel joined before the transport.
  const mirroredScenario = {
    config: { consent: 'notify', control: { mode: 'ranked', scope: 'session', rank: { admin: 2, bob: 1 }, idleMs: 3000 } },
    members: ['admin', 'bob'], grants: all(['admin', 'bob']), acting: { admin: 'bob' },
    presence: { idleMs: job.mirrored_presence_idle_ms, endWhenStarterLeaves: true },
  };
  const mirroredClient = { config: { consent: 'notify' }, ranks: { admin: 2, bob: 1 }, grants: all(['admin', 'bob']), starter: 'admin', heartbeatMs: job.mirrored_heartbeat_ms };
  const ms = (peer) => peer.page.evaluate(() => window.lab.mirrored.state());
  const unsubscribes = (...list) => list.reduce((n, p) => n + p.wire.frames.filter((f) => f.dir === 'sent' && f.payload.includes('pusher:unsubscribe')).length, 0);
  const removed = (...list) => list.reduce((n, p) => n + p.wire.frames.filter((f) => f.dir === 'received' && f.payload.includes('member_removed')).length, 0);

  /** Admin starts; Bob joins `bobDelay` ms later. Each joins its channel, and attaches its transport 1 s later. */
  async function mirroredPair(field, bobDelay) {
    writeScenario(mirroredScenario);
    const admin = await openPeer('admin', `&mode=mirrored&field=${field}`);
    const bob = await openPeer('bob', `&mode=mirrored&field=${field}`);
    const start = await lab(admin, () => window.lab.start());
    const id = start.body?.id ?? start.body?.session?.id;
    if (!id) throw new Error(`the session did not start: ${JSON.stringify(start)}`);
    await lab(admin, ([i, c]) => window.lab.mirrored.open(i, c), [id, mirroredClient]);
    const socket = { admin: await onChannel(admin) };
    await sleep(1_000);
    await lab(admin, () => window.lab.mirrored.attach());
    await sleep(bobDelay);
    const join = await lab(bob, (i) => window.lab.join(i), id);
    await lab(bob, ([i, c]) => window.lab.mirrored.open(i, c), [id, mirroredClient]);
    socket.bob = await onChannel(bob);
    const joinedChannelAt = Date.now();
    await sleep(1_000);
    await lab(bob, () => window.lab.mirrored.attach());
    const attachedAt = Date.now();
    await until(async () => (await ms(admin)).ready && (await ms(bob)).ready, 15_000);
    return { admin, bob, id, join: { status: join.status, reason: join.body?.reason ?? null }, attachedAt, channel_early_ms: attachedAt - joinedChannelAt, socket };
  }

  /**
   * Wait until `peer`'s presence channel is SUBSCRIBED, and say how long that took.
   * Nothing a check measures may start before it: a page off the channel hears no
   * join, no relayed intent and no member_added, and nothing replays them later.
   *
   * Genie's shared WebSockets service accepts about 20 new connections a minute and
   * closes the handshake of the rest (1006) until its window rolls over (measured
   * 2026-11-24). A run opens about 24 sockets, and the lane before it opens as many,
   * so a page past the budget is refused and fancy-query retries after 1, 2, 5, 10
   * and then every 30 s: 18 s late in runs 1291, 1293 and 1295, after the late-join
   * window had closed, and 78 s late when reproduced with a spent budget. The budget
   * covers a whole window plus one 30 s retry; a page still refused after it fails
   * the pair by name instead of cascading into every check after it. `retries`
   * counts the refused handshakes.
   */
  async function onChannel(peer, budgetMs = 100_000) {
    const from = Date.now();
    const on = await until(async () => (await ms(peer)).subscribed === true, budgetMs, 100);
    const waited_ms = Date.now() - from;
    const retries = (await ms(peer)).socket?.retries ?? null;
    if (!on) throw new Error(`${peer.ref}'s presence channel never subscribed within ${budgetMs} ms (${retries ?? '?'} refused connects): the WebSockets service refused its connection.`);
    return { waited_ms, retries };
  }
  const lists = async (peer, ref) => (await ms(peer)).peers.some((p) => p.ref === ref);
  /** Type at the END of the composer (after whatever a peer put there), with real keys. */
  async function typeComposer(peer, text, delay = 60) {
    await peer.page.click('[data-co-handle="composer"]');
    await peer.page.keyboard.press('End');
    await peer.page.keyboard.press('Control+End');
    await peer.page.keyboard.type(text, { delay });
    await peer.page.click('[data-lab-elsewhere]');
  }
  const accepted = (peer, value) => peer.wire.answers.some((a) => a.kind === 'field' && a.status === 202 && a.value === value);
  // WAIT for the sender's 202 rather than reading it the moment the peer shows the value:
  // the server publishes the relay inside the request, so on a slow or loaded host the
  // peer applies it seconds before the sender's own answer returns (runs 774, 776, 777:
  // the value reached the peer, the 202 came later, and a snapshot read "never accepted").
  const acceptedWithin = (peer, value) => until(async () => accepted(peer, value), job.mirrored_apply_ms, 100);

  /** Both ways through the composer; returns what each page ended with. */
  async function sharedBothWays(admin, bob) {
    await typeComposer(admin, 'alpha from admin');
    const adminFinal = (await ms(admin)).composer;
    const toBob = await until(async () => (await ms(bob)).composer === adminFinal, job.mirrored_apply_ms, 200);
    const one = { typed_final: adminFinal, final_accepted: await acceptedWithin(admin, adminFinal), applied: toBob === true, receiver_value: (await ms(bob)).composer, receiver_focused: (await ms(bob)).focused };
    await sleep(4_000); // past idleMs: the admin's rank no longer blocks Bob
    await typeComposer(bob, ' and beta from bob');
    const bobFinal = (await ms(bob)).composer;
    const toAdmin = await until(async () => (await ms(admin)).composer === bobFinal, job.mirrored_apply_ms, 200);
    const two = { typed_final: bobFinal, final_accepted: await acceptedWithin(bob, bobFinal), applied: toAdmin === true, receiver_value: (await ms(admin)).composer, receiver_focused: (await ms(admin)).focused };
    return { admin_to_bob: one, bob_to_admin: two };
  }

  await scenario('mirrored-textarea', async () => {
    const { admin, bob, join, attachedAt, channel_early_ms, socket } = await mirroredPair('textarea', 1_000);
    // Late join, and the early-joined channel: both pages show both people, no reload.
    let bothAt = null;
    await until(async () => {
      const a = await ms(admin);
      const b = await ms(bob);
      const both = a.peers.length >= 2 && b.peers.length >= 2 && /2 people/.test(a.indicator ?? '') && /2 people/.test(b.indicator ?? '');
      if (both && bothAt === null) bothAt = Date.now() - attachedAt;
      return both;
    }, 10_000, 250);
    const late = { join, seen_ms: bothAt, admin_indicator: (await ms(admin)).indicator, bob_indicator: (await ms(bob)).indicator,
      admin_peers: (await ms(admin)).peers.map((p) => p.ref), bob_peers: (await ms(bob)).peers.map((p) => p.ref), socket };
    const early = { channel_early_ms, later_peer_lists_first: await lists(bob, 'admin') };

    // Mutual follow on one route.
    const followA = asAnswer(await lab(admin, () => window.lab.mirrored.follow('bob')));
    const followB = asAnswer(await lab(bob, () => window.lab.mirrored.follow('admin')));
    await sleep(1_500);
    const view = async (peer, other) => (await ms(peer)).peers.find((p) => p.ref === other) ?? null;
    const mutual = { follow: { admin: followA, bob: followB }, admin_sees: await view(admin, 'bob'), bob_sees: await view(bob, 'admin'),
      admin_self: await view(admin, 'admin'), bob_self: await view(bob, 'bob') };

    const shared = await sharedBothWays(admin, bob);

    // Session-scope ranking, through the real client: Bob types within 1 s of the admin's write.
    await sleep(4_000);
    await typeComposer(admin, ' x', 40);
    const adminAt = Date.now();
    // Bob's browser can only hold him once it has HEARD the admin's write: measure from
    // when that write landed on his page (as check 3 does), not from the admin's key.
    // On this host one relay takes 1 to 2 s, so timing from the admin's key measured
    // the host's publish latency, not the client.
    const adminText = (await ms(admin)).composer;
    await until(async () => (await ms(bob)).composer === adminText, job.mirrored_apply_ms, 50);
    const landedAt = Date.now();
    const before = (await ms(bob)).composer;
    await bob.page.click('[data-co-handle="composer"]').catch(() => null);
    await bob.page.keyboard.press('End');
    await bob.page.keyboard.type('zz', { delay: 60 });
    const typedWithinMs = Date.now() - landedAt;
    const relayMs = landedAt - adminAt;
    const blockedAttr = (await ms(bob)).blocked;
    const landed = ((await ms(bob)).composer ?? '').replace(before ?? '', '').includes('zz');
    await sleep(4_000);
    const ranking = { typed_within_ms: typedWithinMs, relay_ms: relayMs, blocked_attr: blockedAttr, typed_landed: landed,
      bob_zz_accepted: bob.wire.answers.filter((a) => a.kind === 'field' && a.status === 202 && String(a.value ?? '').includes('zz')).length };

    const inline = { starts: { admin: (await ms(admin)).starts, bob: (await ms(bob)).starts }, renders: { admin: (await ms(admin)).renders, bob: (await ms(bob)).renders },
      unsubscribes: unsubscribes(admin, bob), member_removed: removed(admin, bob) };
    return { late, early, mutual, shared, ranking, inline };
  });

  await scenario('mirrored-contenteditable', async () => {
    const { admin, bob } = await mirroredPair('editable', 0);
    await until(async () => (await lists(admin, 'bob')) && (await lists(bob, 'admin')), 10_000);
    await lab(admin, () => window.lab.mirrored.follow('bob'));
    await lab(bob, () => window.lab.mirrored.follow('admin'));
    await sleep(1_500);
    return { shared: await sharedBothWays(admin, bob) };
  });

  await scenario('mirrored-expiry', async () => {
    const { admin, bob, id } = await mirroredPair('textarea', 0);
    await until(async () => (await lists(bob, 'admin')), 10_000);
    const closedAt = Date.now();
    await admin.context.close();
    peers.splice(peers.indexOf(admin), 1);
    let endedMs = null;
    let last = null;
    await until(async () => {
      const sync = await bob.page.evaluate((i) => window.lab.mirrored.sync(i), id);
      // The re-sync answers { session: { state, ... } } (fancy-cowork 0.3.0); the end reason
      // is the spec's (plan section 11), under whichever name the release gives it.
      const s = sync.body?.session ?? sync.body ?? {};
      last = { status: sync.status, state: s.state ?? null, reason: s.endReason ?? s.endedReason ?? s.reason ?? null };
      if (last.state === 'ended' && endedMs === null) endedMs = Date.now() - closedAt;
      return last.state === 'ended';
    }, job.mirrored_presence_idle_ms + 20_000, 1_000);
    return { presence_idle_ms: job.mirrored_presence_idle_ms, ended_after_ms: endedMs, last_sync: last, bob_still_lists_admin: await lists(bob, 'admin') };
  });
} catch (error) {
  result.errors.push(String(error?.stack ?? error).slice(0, 1500));
} finally {
  await closeAll();
  await browser?.close().catch(() => null);
  // The Node and Python hosts exit on stdin end, so the record of what they ran is
  // written; php -S has no such hook and is killed (its class log is per request).
  await Promise.all(children.map(async (child) => {
    if (job.backend.graceful && child.exitCode === null) {
      const exited = new Promise((r) => child.once('exit', r));
      child.stdin.end();
      if (await Promise.race([exited.then(() => true), sleep(15_000).then(() => false)])) return;
    }
    child.kill();
  }));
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
  process.exit(0);
}
