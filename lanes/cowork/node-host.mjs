// The `cowork` benchmark's NODE host (cowork-node-v1): a node:http app using
// @particle-academy/fancy-cowork the way its README tells a consumer to, plus the
// half the package leaves to its consumer: the HOST CONTRACTS, the routes, and a
// publisher for its Pusher-protocol socket server.
//
// It is COPIED into the node host project (App\Lab\Cowork\CoworkNodeHost) and run
// from there, so its bare import resolves from that project's node_modules, where
// the fancy-cowork-js candidate tarball is installed.
//
//   node --use-system-ca node-host.mjs --port <port>     serve
//   node node-host.mjs --doctor                          the package's doctor(), nothing bound
//
// --doctor prints the report and exits 1 when a contract is unbound: what
// `php artisan cowork:doctor` is to the Laravel host. Closing stdin stops the
// server cleanly, so NODE_V8_COVERAGE is written.
//
// CW_BIND=none binds nothing, which is a fresh install: every route must refuse
// with its named reason. Otherwise the contracts read the scenario the driver
// writes to CW_SCENARIO before each scenario (the same file the Laravel router reads):
//
//   { "config": {...}, "members": [...], "grants": {"a": ["*"]}, "acting": {...}, "presence": {...} }
//
// - identify: the `X-Lab-Peer` header the browser app sends (a lowercase name);
//   a real host would read its own auth here. actingFor from `acting`.
// - members: the scenario's list. authorize: the scenario's ability globs.
// - config: the scenario's session config. presence: the scenario's policy.
// - middleware: one HOST middleware in front of the defaults, refusing an `app`
//   intent whose topic is `lab.blocked` (403 lab.host-refused).
//
// The publisher. fancy-cowork-js hands the host a `broadcast(channel, event,
// payload, exceptSocketId)` callback and ships no client for it (the PHP leg
// ships its `fancy-pusher` driver). So this host implements one: the Pusher HTTP
// events API, one HMAC-SHA256 signed POST per event, with node:crypto and fetch.
// No SDK. The connection is Genie's WebSockets service, read from REVERB_* in
// this process's environment and never written anywhere: not to the events log,
// not to stdout.
//
// Every request is appended to CW_EVENTS as one JSON line, in the Laravel
// router's shape, plus each publish's outcome (status only).
import { createServer } from 'node:http';
import { createHash, createHmac } from 'node:crypto';
import { appendFileSync, existsSync, readFileSync } from 'node:fs';
import { createCowork, memoryStore, signPusherAuth } from '@particle-academy/fancy-cowork';

const env = process.env;
const args = process.argv.slice(2);
const log = (event) => {
  if (env.CW_EVENTS) appendFileSync(env.CW_EVENTS, JSON.stringify({ at: Date.now(), backend: 'node', ...event }) + '\n');
};

if (args.includes('--doctor')) {
  const report = createCowork({}).doctor();
  process.stdout.write(`${JSON.stringify(report)}\n`);
  process.stdout.write(report.ok ? 'cowork doctor: every contract is bound\n' : `cowork doctor: unbound contracts: ${report.unbound.join(', ')}\n`);
  process.exit(report.ok ? 0 : 1);
}

const scenario = () => {
  try {
    const file = env.CW_SCENARIO;
    const decoded = file && existsSync(file) ? JSON.parse(readFileSync(file, 'utf8')) : null;
    return decoded && typeof decoded === 'object' ? decoded : {};
  } catch {
    return {};
  }
};

const peerOf = (req) => {
  const ref = req.headers['x-lab-peer'];
  return typeof ref === 'string' && /^[a-z][a-z0-9-]{0,31}$/.test(ref) ? ref : null;
};

/** Laravel's Str::is: `*` matches anything, everything else literally. */
const globMatch = (glob, value) => {
  const pattern = String(glob).split('*').map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&')).join('.*');
  return new RegExp(`^${pattern}$`).test(value);
};

// ---------------------------------------------------------------- the publisher

const socket = {
  appId: env.REVERB_APP_ID ?? '',
  key: env.REVERB_APP_KEY ?? '',
  secret: env.REVERB_APP_SECRET ?? '',
  host: env.REVERB_HOST ?? '',
  port: env.REVERB_PORT ?? '',
  scheme: env.REVERB_SCHEME === 'http' ? 'http' : 'https',
};

/**
 * JSON with every non-ASCII character written as a JSON unicode escape, as PHP's json_encode
 * writes it: the body is then the same bytes whatever charset the server reads
 * it in. Measured: without this, Genie's service delivered a no-break space as
 * the two characters of its UTF-8 bytes read as Latin-1.
 */
const NON_ASCII = new RegExp(`[^${String.fromCharCode(0x20)}-${String.fromCharCode(0x7e)}]`, 'g');
const asciiJson = (value) => JSON.stringify(value).replace(NON_ASCII, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`);

/**
 * One publish at a time, in order: a 429 from the service is retried (its
 * Retry-After, else a growing back-off) before the next event goes, so a retried
 * field write can never land after a later one. Measured: Genie's service answers
 * 429 to bursts this host reaches easily (about 4 ms a publish, where the PHP
 * leg's fresh TLS handshake costs about a second and never meets the limit).
 */
let queue = Promise.resolve();
function publish(channel, event, payload, exceptSocketId) {
  const sent = queue.then(() => publishNow(channel, event, payload, exceptSocketId));
  queue = sent.catch(() => null);
  return sent;
}

const RETRIES = 8;

/**
 * Pusher's HTTP events API: POST /apps/{id}/events, signed with the app secret
 * over `POST\n<path>\n<sorted query>`, the body's MD5 among the query.
 */
async function publishNow(channel, event, payload, exceptSocketId) {
  const body = asciiJson({ name: event, channels: [channel], data: asciiJson(payload), ...(exceptSocketId ? { socket_id: exceptSocketId } : {}) });
  const t = Date.now();
  for (let attempt = 0; ; attempt++) {
    const res = await post(body).catch((error) => ({ error }));
    if (res.status === 429 && attempt < RETRIES) {
      const after = Number(res.headers?.get('retry-after'));
      const wait = Number.isFinite(after) && after > 0 ? Math.min(after * 1000, 5_000) : 100 * 2 ** attempt;
      log({ type: 'publish_retry', channel, event, status: 429, attempt: attempt + 1, wait_ms: wait });
      await new Promise((r) => setTimeout(r, wait));
      continue;
    }
    if (res.error) {
      log({ type: 'publish', channel, event, status: null, ms: Date.now() - t, attempts: attempt + 1, error: String(res.error?.cause?.code ?? res.error?.name ?? 'error') });
    } else {
      log({ type: 'publish', channel, event, status: res.status, ms: Date.now() - t, attempts: attempt + 1 });
    }
    return;
  }
}

async function post(body) {
  const path = `/apps/${socket.appId}/events`;
  const query = {
    auth_key: socket.key,
    auth_timestamp: String(Math.floor(Date.now() / 1000)),
    auth_version: '1.0',
    body_md5: createHash('md5').update(body).digest('hex'),
  };
  const sorted = Object.keys(query).sort().map((k) => `${k}=${query[k]}`).join('&');
  const signature = createHmac('sha256', socket.secret).update(`POST\n${path}\n${sorted}`).digest('hex');
  const url = `${socket.scheme}://${socket.host}:${socket.port}${path}?${sorted}&auth_signature=${signature}`;
  const res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json; charset=utf-8' }, body });
  await res.arrayBuffer().catch(() => null);
  return res;
}

// --------------------------------------------------------------- the contracts

const store = memoryStore();
const unbound = env.CW_BIND === 'none';

const hostRefusal = (ctx, intent, next) =>
  intent?.kind === 'app' && intent?.topic === 'lab.blocked' ? { allow: false, reason: 'lab.host-refused', status: 403 } : next();

/** One Cowork per request over ONE store: the scenario (and with it the presence policy) changes between scenarios. */
function cowork() {
  if (unbound) return createCowork({ store, broadcast: publish });
  const s = scenario();
  return createCowork({
    store,
    broadcast: publish,
    onEvent: (event) => log({ type: 'audit', event: event.type }),
    identify: (req) => {
      const ref = peerOf(req);
      if (ref === null) return null;
      const acting = s.acting?.[ref];
      return { ref, label: ref.toUpperCase(), ...(typeof acting === 'string' ? { actingFor: acting } : {}) };
    },
    members: (_session, p) => Array.isArray(s.members) && s.members.includes(p.ref),
    authorize: (p, ability) => (s.grants?.[p.ref] ?? []).some((glob) => typeof glob === 'string' && globMatch(glob, ability)),
    config: () => (s.config && typeof s.config === 'object' ? s.config : {}),
    middleware: (defaults) => [hostRefusal, ...defaults],
    ...(s.presence && typeof s.presence === 'object' ? { presence: s.presence } : {}),
  });
}

// ------------------------------------------------------------------- the routes

const MAX_BODY = 2 * 1024 * 1024;

function readBody(req) {
  return new Promise((resolve) => {
    let size = 0;
    const chunks = [];
    req.on('data', (c) => {
      size += c.length;
      if (size <= MAX_BODY) chunks.push(c);
    });
    req.on('end', () => {
      if (size > MAX_BODY) return resolve({ tooLarge: true });
      const text = Buffer.concat(chunks).toString('utf8');
      if (text === '') return resolve({ body: {} });
      try {
        resolve({ body: JSON.parse(text) });
      } catch {
        resolve({ invalid: true });
      }
    });
  });
}

const SESSION = /^\/cowork\/sessions\/([^/]+)(?:\/(activate|join|consent|leave|end|heartbeat|follow|intents))?$/;

async function route(req, body, path) {
  if (req.method === 'GET' && path === '/lab/health') return { status: 200, body: { ok: true } };
  const c = cowork();

  if (req.method === 'POST' && path === '/cowork/sessions') {
    const route = typeof body.route === 'string' ? { route: body.route } : {};
    return body.mode === 'request' ? c.request(req, route) : c.start(req, route);
  }
  if (req.method === 'POST' && path === '/cowork/auth') {
    const channel = String(body.channel_name ?? '');
    const answer = await c.authorizeChannel(req, channel);
    if (answer.status !== 200) return answer;
    const member = answer.body?.member;
    try {
      return { status: 200, body: signPusherAuth({ key: socket.key, secret: socket.secret, socketId: String(body.socket_id ?? ''), channel, ...(member ? { channelData: JSON.stringify(member) } : {}) }) };
    } catch {
      return { status: 422, body: { reason: 'lab.invalid-channel-auth' } };
    }
  }

  const m = SESSION.exec(path);
  if (m === null) return { status: 404, body: { reason: 'lab.not-found' } };
  const id = decodeURIComponent(m[1]);
  const action = m[2] ?? null;
  if (action === null) return req.method === 'GET' ? c.sync(req, id) : { status: 405, body: { reason: 'lab.method' } };
  if (req.method !== 'POST') return { status: 405, body: { reason: 'lab.method' } };
  const route = typeof body.route === 'string' ? { route: body.route } : {};
  switch (action) {
    case 'activate': return c.activate(req, id, route);
    case 'join': return c.join(req, id, route);
    case 'consent': return c.consent(req, id);
    case 'leave': return c.leave(req, id);
    case 'end': return c.end(req, id);
    case 'heartbeat': return c.heartbeat(req, id);
    case 'follow': return c.follow(req, id, { target: body.target ?? null });
    case 'intents': return c.intent(req, id, body);
    default: return { status: 404, body: { reason: 'lab.not-found' } };
  }
}

const http = createServer(async (req, res) => {
  const path = new URL(req.url ?? '/', 'http://host').pathname;
  const read = await readBody(req);
  let answer;
  if (read.tooLarge) answer = { status: 413, body: { reason: 'lab.body-too-large' } };
  else if (read.invalid) answer = { status: 400, body: { reason: 'lab.invalid-json' } };
  else {
    try {
      answer = await route(req, read.body && typeof read.body === 'object' ? read.body : {}, path);
    } catch (error) {
      answer = { status: 500, body: { reason: 'lab.host-error', message: String(error?.message ?? error).slice(0, 300) } };
    }
  }
  if (answer.status === 204) {
    res.writeHead(204);
    res.end();
  } else {
    res.writeHead(answer.status, { 'Content-Type': 'application/json' });
    res.end(JSON.stringify(answer.body ?? {}));
  }
  const sent = read.body ?? null;
  log({
    type: 'request',
    method: req.method,
    path,
    peer: peerOf(req),
    kind: sent && typeof sent.intent === 'object' && sent.intent !== null ? sent.intent.kind ?? null : null,
    status: answer.status,
    reason: answer.body?.reason ?? null,
    error: answer.status >= 500 ? String(answer.body?.message ?? '').slice(0, 300) : null,
  });
});

const portAt = args.indexOf('--port');
const port = portAt >= 0 ? Number(args[portAt + 1]) : 0;
http.listen(port, '127.0.0.1', () => {
  process.stdout.write(`${JSON.stringify({ listening: http.address().port })}\n`);
});
process.stdin.on('end', () => http.close(() => process.exit(0)));
process.stdin.resume();
