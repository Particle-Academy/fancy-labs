// The `passkeys` benchmark's Node host: a node:http app using
// @particle-academy/fancy-passkeys the way its README tells a consumer to.
//
// It is COPIED into the fixture project (App\Lab\Passkeys\PasskeysFixture)
// and run from there, so its bare imports resolve from the fixture's
// node_modules, where the candidate tarballs are installed.
//
//   PK_RP_ID=lab.localhost PK_ORIGINS=http://lab.localhost:5001 PK_EVENTS=events.log node node-host.mjs
//
// Prints {"listening": <port>} once it accepts connections, or
// {"refused": "<message>"} and exits 3 when the relying party refuses its
// configuration (an IP-literal RP ID, say). Closing stdin stops it cleanly, so
// NODE_V8_COVERAGE is written.
//
// The application half, which the package leaves to its consumer:
//   GET  /lab/session               sign the account holder in (an enrolment needs a signed-in user)
//   GET  /lab/logout                sign out
//   GET  /lab/me                    who is signed in
//   GET  /lab/passkeys              the signed-in user's passkeys (PasskeySummary[])
//   POST /lab/passkeys/{id}/revoke  delete one of them
//   POST /passkeys/*                the package's four handlers
import { createServer } from 'node:http';
import { randomBytes } from 'node:crypto';
import { appendFileSync } from 'node:fs';
import { InMemoryChallengeStore, InMemoryCredentialStore, PasskeyServer, RelyingParty, toBase64Url } from '@particle-academy/fancy-passkeys';
import { createPasskeyHandlers } from '@particle-academy/fancy-passkeys/http';

const env = process.env;
const log = (event) => {
  if (env.PK_EVENTS) appendFileSync(env.PK_EVENTS, JSON.stringify({ at: Date.now(), backend: 'node', ...event }) + '\n');
};

const credentials = new InMemoryCredentialStore();
let server;
try {
  server = new PasskeyServer({
    relyingParty: new RelyingParty({ id: env.PK_RP_ID, name: 'Fancy Passkeys Lab', origins: String(env.PK_ORIGINS ?? '').split(',').filter(Boolean) }),
    challenges: new InMemoryChallengeStore(),
    credentials,
  });
} catch (error) {
  const message = `${error?.name ?? 'Error'}: ${error?.message ?? String(error)}`;
  log({ type: 'boot_refused', error: message });
  process.stdout.write(JSON.stringify({ refused: message }) + '\n');
  process.exit(3);
}

// One account holder, as an app's users table would have.
const user = { email: 'ada@example.test', handle: toBase64Url(randomBytes(32)) };
const sessions = new Map();

const sessionOf = (req) => {
  const sid = /(?:^|;\s*)lab_sid=([A-Za-z0-9_-]+)/.exec(req.headers.cookie ?? '')?.[1];
  return sid && sessions.has(sid) ? { sid, ...sessions.get(sid) } : null;
};
const newSession = (res) => {
  const sid = toBase64Url(randomBytes(24));
  sessions.set(sid, { email: user.email });
  res.setHeader('Set-Cookie', `lab_sid=${sid}; Path=/; HttpOnly; SameSite=Lax`);
};

const handlers = createPasskeyHandlers(server, {
  async currentUser(ctx) {
    return sessionOf(ctx.req) ? { handle: user.handle, name: user.email, displayName: 'Ada' } : null;
  },
  async resolveUserByEmail(email) {
    return email === user.email ? { handle: user.handle, name: user.email, displayName: 'Ada' } : null;
  },
  async onAuthenticated(userHandle, credential, ctx) {
    if (userHandle !== user.handle) return null;
    newSession(ctx.res);
    return { email: user.email };
  },
});

const routes = {
  'register/options': handlers.registerOptions,
  register: handlers.register,
  'login/options': handlers.loginOptions,
  login: handlers.login,
};

const readBody = (req) => new Promise((resolve) => {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    const text = Buffer.concat(chunks).toString('utf8');
    try { resolve(text === '' ? undefined : JSON.parse(text)); } catch { resolve(Symbol.for('invalid')); }
  });
});

const send = (res, status, body) => {
  res.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store' });
  res.end(body === undefined ? '' : JSON.stringify(body));
};

const http = createServer(async (req, res) => {
  const path = new URL(req.url, 'http://host').pathname;
  let status = 500;
  let code = null;
  try {
    if (req.method === 'POST' && path.startsWith('/passkeys/') && routes[path.slice('/passkeys/'.length)]) {
      const body = await readBody(req);
      const out = await routes[path.slice('/passkeys/'.length)]({ body: typeof body === 'symbol' ? {} : body, ctx: { req, res } });
      status = out.status;
      code = out.body?.error?.code ?? null;
      return send(res, out.status, out.body);
    }
    if (req.method === 'GET' && path === '/lab/session') {
      newSession(res);
      status = 200;
      return send(res, 200, { user: { email: user.email } });
    }
    if (req.method === 'GET' && path === '/lab/logout') {
      const s = sessionOf(req);
      if (s) sessions.delete(s.sid);
      status = 200;
      return send(res, 200, { user: null });
    }
    if (req.method === 'GET' && path === '/lab/me') {
      status = 200;
      return send(res, 200, { user: sessionOf(req) ? { email: user.email } : null });
    }
    if (req.method === 'GET' && path === '/lab/health') {
      status = 200;
      return send(res, 200, { ok: true });
    }
    if (!sessionOf(req) && path.startsWith('/lab/passkeys')) {
      status = 401;
      return send(res, 401, { error: { code: 'unauthenticated' } });
    }
    if (req.method === 'GET' && path === '/lab/passkeys') {
      status = 200;
      return send(res, 200, { passkeys: await server.listPasskeys(user.handle) });
    }
    const revoke = /^\/lab\/passkeys\/([^/]+)\/revoke$/.exec(path);
    if (req.method === 'POST' && revoke) {
      const id = decodeURIComponent(revoke[1]);
      const found = await credentials.findById(id);
      if (!found || found.userHandle !== user.handle) {
        status = 404;
        return send(res, 404, { error: { code: 'not_found' } });
      }
      await credentials.delete(id);
      status = 200;
      return send(res, 200, { revoked: id });
    }
    status = 404;
    return send(res, 404, { error: { code: 'not_found' } });
  } catch (error) {
    code = 'exception';
    log({ type: 'exception', path, error: String(error?.message ?? error).slice(0, 300) });
    return send(res, 500, { error: { code: 'server_error' } });
  } finally {
    log({ type: 'request', method: req.method, path, status, code });
  }
});

http.listen(0, '127.0.0.1', () => {
  process.stdout.write(JSON.stringify({ listening: http.address().port }) + '\n');
});
process.stdin.on('end', () => http.close(() => process.exit(0)));
process.stdin.resume();
