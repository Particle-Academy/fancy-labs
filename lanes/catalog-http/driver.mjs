import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { spawn } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';

export function decodeForm(raw) {
    const result = Object.create(null);
    for (const [key, value] of new URLSearchParams(raw)) {
        const parts = key.replace(/\]/g, '').split('[');
        if (parts.some(part => ['__proto__', 'constructor', 'prototype'].includes(part))) throw new Error('Unsafe form field.');
        let at = result;
        parts.forEach((part, index) => {
            if (index === parts.length - 1) at[part] = value;
            else at = at[part] ??= /^\d+$/.test(parts[index + 1]) ? [] : Object.create(null);
        });
    }
    return result;
}

function stripeReply(body) {
    const output = structuredClone(body);
    for (const key of ['unit_amount', 'interval_count', 'quantity']) if (typeof output[key] === 'string' && /^\d+$/.test(output[key])) output[key] = Number(output[key]);
    for (const key of ['active', 'transfer_lookup_key', 'enabled']) if (['true', 'false'].includes(output[key])) output[key] = output[key] === 'true';
    for (const [key, value] of Object.entries(output)) if (value && typeof value === 'object') output[key] = Array.isArray(value) ? value.map(stripeReply) : stripeReply(value);
    return output;
}

export async function capture(job, resultFile) {
    for (const key of ['timeout_ms', 'stop_timeout_ms', 'http_timeout_ms', 'max_body_bytes', 'max_requests', 'max_log_bytes', 'poll_ms']) {
        if (!Number.isSafeInteger(job.bounds?.[key]) || job.bounds[key] < 1) throw new Error('Invalid catalog bound: ' + key);
    }
    if (fs.existsSync(resultFile)) throw new Error('Existing catalog HTTP evidence is preserved.');
    const here = path.dirname(fileURLToPath(import.meta.url));
    const result = { schema: 'flabs.catalog-http.v1', errors: [], requests: {} };
    const state = { product: 0, price: 0, session: 0, prices: new Map() };
    let requestCount = 0;
    const sockets = new Set();
    const server = http.createServer(async (request, response) => {
        try {
            if (++requestCount > job.bounds.max_requests) throw new Error('HTTP request limit exceeded.');
            let raw = '';
            for await (const part of request) {
                raw += part.toString('utf8');
                if (Buffer.byteLength(raw) > job.bounds.max_body_bytes) throw new Error('HTTP body limit exceeded.');
            }
            const body = decodeForm(raw);
            const phase = JSON.parse(fs.readFileSync(path.join(job.run_dir, 'phase.json'), 'utf8'));
            const pathname = new URL(request.url, 'http://127.0.0.1').pathname;
            const observation = { method: request.method, path: pathname, body, raw };
            (result.requests[phase] ??= []).push(observation);
            let reply;
            if (request.method === 'POST' && pathname === '/v1/products') reply = { ...stripeReply(body), id: 'prod_' + (++state.product), object: 'product' };
            else if (request.method === 'POST' && pathname === '/v1/prices') {
                const id = 'price_' + (++state.price);
                reply = { unit_amount: null, ...stripeReply(body), id, object: 'price' };
                state.prices.set(id, reply);
            } else if (/^\/v1\/prices\/price_\d+$/.test(pathname)) {
                const row = state.prices.get(pathname.split('/').at(-1));
                if (!row) throw new Error('Unknown fake Stripe price.');
                if (request.method === 'POST') Object.assign(row, stripeReply(body));
                reply = row;
            } else if (request.method === 'GET' && pathname === '/v1/customers/cus_example') {
                reply = { id: 'cus_example', object: 'customer', email: 'buyer@example.test' };
            } else if (request.method === 'POST' && pathname === '/v1/checkout/sessions') {
                const id = 'session_' + (++state.session);
                reply = { ...stripeReply(body), id, object: 'checkout.session', url: 'https://checkout.example.com/' + id };
            } else throw new Error('Unexpected Stripe HTTP resource.');
            observation.response = structuredClone(reply);
            response.writeHead(200, { 'content-type': 'application/json' });
            response.end(JSON.stringify(reply));
        } catch (error) {
            result.errors.push(error.message);
            response.writeHead(500, { 'content-type': 'application/json' });
            response.end('{"error":{"message":"local stand-in refused"}}');
        }
    });
    server.requestTimeout = job.bounds.http_timeout_ms;
    server.on('connection', socket => { sockets.add(socket); socket.once('close', () => sockets.delete(socket)); });
    await new Promise((resolve, reject) => { server.once('error', reject); server.listen(0, '127.0.0.1', resolve); });
    const endpoint = 'http://127.0.0.1:' + server.address().port;
    const consumerJob = path.join(job.run_dir, 'consumer-job.json');
    const consumerResult = path.join(job.run_dir, 'consumer-result.json');
    fs.writeFileSync(consumerJob, JSON.stringify({ ...job, endpoint, consumer_result: consumerResult }), { flag: 'wx' });
    let child, log = '', exit = null, error;
    try {
        const coverage = path.join(job.run_dir, 'coverage');
        fs.mkdirSync(coverage, { recursive: false });
        const executable = job.runtime === 'node' ? process.execPath : job.php;
        const entry = path.join(here, job.runtime === 'node' ? 'node-host.mjs' : 'php-host.php');
        child = spawn(executable, [entry, consumerJob], { cwd: job.fixture.dir, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'], env: { ...process.env, NODE_V8_COVERAGE: coverage } });
        result.child_pid = child.pid;
        child.once('error', failure => { error = failure; });
        child.once('exit', code => { exit = { code }; });
        const append = chunk => { log += chunk.toString('utf8'); if (Buffer.byteLength(log) > job.bounds.max_log_bytes) error = new Error('Consumer output bound exceeded.'); };
        child.stdout.on('data', append); child.stderr.on('data', append);
        const end = Date.now() + job.bounds.timeout_ms;
        while (exit === null && !error && Date.now() < end) await delay(Math.min(job.bounds.poll_ms, Math.max(1, end - Date.now())));
        if (error) throw error;
        if (exit === null) throw new Error('Catalog consumer deadline exceeded.');
        result.child_exit = exit.code;
        if (exit.code !== 0) throw new Error('Catalog consumer failed; see catalog-http-consumer.log.');
        Object.assign(result, JSON.parse(fs.readFileSync(consumerResult, 'utf8')));
    } catch (failure) { result.errors.push(failure.message); }
    finally {
        if (child && exit === null && child.pid) child.kill();
        const until = Date.now() + job.bounds.stop_timeout_ms;
        while (child && exit === null && Date.now() < until) await delay(job.bounds.poll_ms);
        result.child_stopped = Boolean(exit !== null);
        for (const socket of sockets) socket.destroy();
        await new Promise(resolve => server.close(resolve));
        result.stripe_stopped = !server.listening;
        fs.writeFileSync(path.join(job.run_dir, 'catalog-http-consumer.log'), log, { flag: 'wx' });
    }
    fs.writeFileSync(resultFile, JSON.stringify(result), { flag: 'wx' });
    return result;
}

if (process.argv[1] && path.resolve(process.argv[1]) === fileURLToPath(import.meta.url)) {
    try {
        const result = await capture(JSON.parse(fs.readFileSync(process.argv[2], 'utf8')), process.argv[3]);
        process.exitCode = result.errors.length ? 1 : 0;
    } catch (error) { process.stderr.write(error.message + '\n'); process.exitCode = 1; }
}
