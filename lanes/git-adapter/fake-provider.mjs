// The `git-adapter` benchmark's fake provider: the lab's own HTTPS server that
// speaks just enough of GitHub's, GitLab's and Bitbucket's REST APIs to drive
// every operation the fancy-git adapters expose. It knows nothing about any
// adapter: each scenario in lanes/git-adapter/scenarios.json lists the routes
// it answers, and the server answers only those, in order, honouring `times`.
//
//   node lanes/git-adapter/fake-provider.mjs <job.json>
//
// job: {"scenarios", "cert", "key", "events"}
//
// Two listeners on loopback:
// - the API, over TLS with the run's throwaway certificate (GitLab adapters
//   refuse plain http, and they are right to);
// - a plain-http CONTROL port the drivers use to say which scenario comes
//   next (POST /scenario {"twin","provider","id"}) and to stop the server
//   (POST /stop). Requests to the API are attributed to the scenario named last.
//
// Prints {"listening": <api port>, "control": <control port>} once both listen.
// Every API request is one JSON line in `events`: what arrived, which route
// answered, and with what status. Nothing is written about the credential
// beyond which header carried it.
import { appendFileSync, readFileSync } from 'node:fs';
import { createServer as createHttps } from 'node:https';
import { createServer as createHttp } from 'node:http';

const [, , jobFile] = process.argv;
const job = JSON.parse(readFileSync(jobFile, 'utf8'));
const doc = JSON.parse(readFileSync(job.scenarios, 'utf8'));

let current = null; // {twin, provider, id, scenario, hits: Map<routeIndex, n>}
let origin = '';

/** {repeat,count} -> repeated string; list -> concatenated parts; string -> placeholders filled. */
function text(value, vars) {
  if (Array.isArray(value)) return value.map((part) => text(part, vars)).join('');
  if (value && typeof value === 'object' && typeof value.repeat === 'string') return value.repeat.repeat(value.count);
  return String(value).replaceAll('{origin}', vars.origin).replaceAll('{base}', vars.base).replaceAll('{api}', vars.api);
}

/** A body with every {"$ref": name} replaced by the provider's data[name], and placeholders filled. */
function resolve(value, data, vars) {
  if (Array.isArray(value)) return value.map((v) => resolve(v, data, vars));
  if (value && typeof value === 'object') {
    if (typeof value.$ref === 'string') return resolve(data[value.$ref], data, vars);
    return Object.fromEntries(Object.entries(value).map(([k, v]) => [k, resolve(v, data, vars)]));
  }
  return typeof value === 'string' ? text(value, vars) : value;
}

function varsFor(provider) {
  const p = doc.providers[provider];
  return { origin, base: origin + p.base_path, api: origin + p.api_prefix };
}

function event(e) {
  appendFileSync(job.events, JSON.stringify(e) + '\n');
}

function api(req, res) {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    const url = new URL(req.url, origin);
    const record = {
      kind: 'request', twin: current?.twin ?? null, provider: current?.provider ?? null, scenario: current?.id ?? null,
      // The path is kept to 512 characters (a hostile base URL makes it
      // 100,000); its full length is path_bytes, and `outside` is judged here
      // on the whole path.
      method: req.method, path: url.pathname.slice(0, 512), query: Object.fromEntries(url.searchParams),
      path_bytes: url.pathname.length,
      auth: ['authorization', 'private-token', 'job-token'].find((h) => req.headers[h] !== undefined) ?? null,
      body_bytes: Buffer.concat(chunks).length,
    };

    if (current === null) {
      record.route = null; record.status = 409; record.outside = null;
      event(record);
      res.writeHead(409, { 'content-type': 'application/json' }).end('{"message":"no scenario is active"}');
      return;
    }

    const provider = doc.providers[current.provider];
    const vars = varsFor(current.provider);
    const inside = url.pathname.startsWith(provider.api_prefix + '/');
    record.outside = !inside;
    const rel = inside ? url.pathname.slice(provider.api_prefix.length) : null;
    const page = url.searchParams.get('page') ?? '1';

    let chosen = -1;
    (current.scenario.routes ?? []).some((route, i) => {
      if (rel === null || route.method !== req.method || route.path !== rel) return false;
      if (route.query && Object.entries(route.query).some(([k, v]) => (k === 'page' ? page : url.searchParams.get(k)) !== v)) return false;
      if (route.times !== undefined && (current.hits.get(i) ?? 0) >= route.times) return false;
      chosen = i;
      return true;
    });

    if (chosen === -1) {
      record.route = null; record.status = 404;
      event(record);
      res.writeHead(404, { 'content-type': 'application/json' }).end('{"message":"Not Found"}');
      return;
    }

    current.hits.set(chosen, (current.hits.get(chosen) ?? 0) + 1);
    const route = current.scenario.routes[chosen];
    const headers = { 'content-type': 'application/json; charset=utf-8' };
    for (const [name, value] of Object.entries(route.headers ?? {})) headers[name] = text(value, vars);
    const body = route.body === undefined ? '' : JSON.stringify(resolve(route.body, provider.data ?? {}, vars));
    record.route = chosen; record.status = route.status;
    event(record);
    res.writeHead(route.status, headers).end(body);
  });
}

function control(req, res, servers) {
  const chunks = [];
  req.on('data', (c) => chunks.push(c));
  req.on('end', () => {
    if (req.url === '/stop') {
      res.writeHead(200).end('{"stopped":true}');
      event({ kind: 'stop' });
      for (const s of servers) s.close();
      setTimeout(() => process.exit(0), 50).unref();
      return;
    }
    if (req.url === '/scenario') {
      const { twin, provider, id } = JSON.parse(Buffer.concat(chunks).toString('utf8') || '{}');
      const scenario = doc.providers[provider]?.scenarios.find((s) => s.id === id);
      if (!scenario) {
        res.writeHead(404).end('{"message":"no such scenario"}');
        return;
      }
      current = { twin, provider, id, scenario, hits: new Map() };
      event({ kind: 'scenario', twin, provider, scenario: id });
      res.writeHead(200, { 'content-type': 'application/json' }).end(JSON.stringify({ origin, ...varsFor(provider) }));
      return;
    }
    res.writeHead(404).end();
  });
}

// A hostile Link header is ~100 KB: well past Node's default 16 KB, so the
// server is allowed to SEND it (the client side is the thing under test).
const https = createHttps({ cert: readFileSync(job.cert), key: readFileSync(job.key), maxHeaderSize: 1 << 20 }, api);
const servers = [https];
const http = createHttp((req, res) => control(req, res, servers));
servers.push(http);

https.listen(0, '127.0.0.1', () => {
  origin = `https://127.0.0.1:${https.address().port}`;
  http.listen(0, '127.0.0.1', () => {
    process.stdout.write(JSON.stringify({ listening: https.address().port, control: http.address().port }) + '\n');
  });
});
