// The `sidecar-auth` benchmark's Node sidecar: a bare `node:http` app on
// loopback, verifying every call with @particle-academy/fancy-service-token's
// connect-style middleware, mounted before anything reads the body, exactly
// as the package's README tells a consumer to.
//
//   node sidecar.mjs
//
// Configuration comes from the environment, never from a file in the run
// directory, because two of the values are secrets (see sidecar.py for the
// variable list; this reads the same ones). It prints {"listening": <port>}
// once serving and stops when its stdin reaches EOF, so it exits normally and
// NODE_V8_COVERAGE is written.
//
// The instrument: when the response HEAD is written, the request's
// `readableDidRead` and its data/readable listener count are recorded. A
// refusal writes its head without anything having read the body; the valid
// call's handler reads every byte first (the positive control), and counts them.
import { appendFileSync } from 'node:fs';
import http from 'node:http';
import { URL } from 'node:url';
import { Verifier, currentRequestId, serviceTokenMiddleware } from '@particle-academy/fancy-service-token';

const env = process.env;
const logFile = env.SIDECAR_LOG;
const eventsFile = env.SIDECAR_EVENTS;

function log(level, message, requestId) {
  const rid = requestId ?? currentRequestId() ?? '-';
  appendFileSync(logFile, `${new Date().toISOString()} ${level.toUpperCase()} rid=${rid} ${message}\n`);
}

const verifier = new Verifier({
  keys: JSON.parse(env.FST_KEYS).map((k) => ({
    kid: k.kid,
    secret: Buffer.from(k.secret_hex, 'hex'),
    ...(k.accept_until == null ? {} : { acceptUntil: k.accept_until }),
  })),
  audience: env.FST_AUDIENCE,
  issuer: env.FST_ISSUER,
  clockSkew: Number(env.FST_CLOCK_SKEW ?? '10'),
});

// The package's own log events, into the sidecar's log. They carry a reason
// or a request id, never the token: that is one of the things the run checks.
const middleware = serviceTokenMiddleware({ verifier, log: (e) => log(e.level, e.message, e.requestId) });

async function ocr(req, res, stats) {
  stats.handler_entered = true;
  stats.handler_request_id = req.serviceToken.requestId;
  let body = '';
  for await (const chunk of req) {
    stats.body_bytes_to_app += chunk.length;
    body += chunk;
  }
  const job = JSON.parse(body);
  log('info', `ocr ${job.document}: ${job.pages.length} pages for request ${currentRequestId()}`);
  const out = JSON.stringify({ ok: true, request_id: req.serviceToken.requestId, pages: job.pages.length, kid: req.serviceToken.kid });
  res.writeHead(200, { 'content-type': 'application/json', 'content-length': Buffer.byteLength(out) });
  res.end(out);
}

const server = http.createServer((req, res) => {
  const url = new URL(req.url ?? '/', 'http://127.0.0.1');
  const stats = {
    at: Date.now() / 1000,
    method: req.method,
    path: url.pathname,
    scenario: url.searchParams.get('scenario') ?? '',
    content_length: Number(req.headers['content-length'] ?? 0),
    body_bytes_to_app: 0,
    handler_entered: false,
    handler_request_id: null,
  };

  const writeHead = res.writeHead;
  res.writeHead = function (status, ...rest) {
    stats.status = status;
    stats.at_response_start = {
      did_read: req.readableDidRead,
      body_listeners: req.listenerCount('data') + req.listenerCount('readable'),
      body_bytes_to_app: stats.body_bytes_to_app,
    };
    const result = writeHead.call(this, status, ...rest);
    const auth = res.getHeader('www-authenticate');
    if (auth !== undefined) stats.www_authenticate = String(auth);
    return result;
  };
  res.on('close', () => appendFileSync(eventsFile, `${JSON.stringify(stats)}\n`));

  middleware(req, res, () => {
    if (req.method === 'POST' && url.pathname === '/ocr') {
      ocr(req, res, stats).catch((err) => {
        stats.error = err?.constructor?.name ?? 'Error';
        if (!res.headersSent) res.writeHead(500);
        res.end();
      });

      return;
    }
    res.writeHead(404);
    res.end();
  });
});

server.listen(0, '127.0.0.1', () => {
  process.stdout.write(`${JSON.stringify({ listening: server.address().port })}\n`);
});

process.stdin.resume();
process.stdin.on('end', () => {
  server.close(() => process.exit(0));
  server.closeAllConnections();
});
