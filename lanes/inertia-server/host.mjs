// A finite loopback node:http host for @particle-academy/fancy-inertia-server.
//
//   node ../node/fixture-entry.mjs <retained env> host.mjs <job.json> --flabs-strict-npm
//
// The app hands each request to the package's Fetch core, `inertia.handle()`,
// as a real `Request`, and writes the `Response` it returns. No expected answer
// is substituted here. The package's Express and Fastify shims are NOT used:
// neither framework is a lab dependency.
//
// What ran is measured inside this process. V8's call counts are reset once the
// app is set up, so importing the package, or calling createInertia(), earns
// nothing: only functions called while serving requests are reported, with the
// hash of the source V8 actually compiled.
import { createHash } from 'node:crypto';
import { appendFileSync, readFileSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:http';
import { Session } from 'node:inspector';
import { fileURLToPath } from 'node:url';

const PACKAGE = '@particle-academy/fancy-inertia-server';
const job = JSON.parse(readFileSync(process.argv[2], 'utf8'));

const session = new Session();
session.connect();
/** Same-thread inspector calls answer before `post` returns. */
const post = (method, params) => {
    let answer;
    session.post(method, params, (error, result) => {
        if (error) throw new Error(`${method}: ${error.message}`);
        answer = result;
    });
    return answer;
};
const scripts = new Map();
session.on('Debugger.scriptParsed', ({ params }) => {
    if (params.url.includes(`/node_modules/${PACKAGE}/`)) scripts.set(params.scriptId, params.url);
});
post('Debugger.enable');
post('Profiler.enable');
post('Profiler.startPreciseCoverage', { callCount: true, detailed: false });

const { always, createInertia, deepMerge, defer, merge, once, optional, scroll } = await import('@particle-academy/fancy-inertia-server');
const { rootTemplate } = await import('@particle-academy/fancy-inertia-server/vite');

const files = [...scripts].map(([scriptId, url]) => ({
    scriptId,
    path: fileURLToPath(url),
    sha256: createHash('sha256').update(post('Debugger.getScriptSource', { scriptId }).scriptSource, 'utf8').digest('hex'),
}));
post('Debugger.disable');

const state = { version: 'build-one', counter: 0, calls: {}, requests: [] };
/** A prop function that counts how often it ran. */
const counted = (name, value) => () => {
    state.calls[name] = (state.calls[name] ?? 0) + 1;
    return typeof value === 'function' ? value(state.calls[name]) : value;
};

const inertia = createInertia({
    version: () => state.version,
    rootTemplate: rootTemplate({ assets: () => '<script type="module" src="/assets/app.js"></script>', title: 'Protocol <&> fixture' }),
});

const plans = () => once(counted('plans', (issue) => ({ issue })), { until: 3600 });

function propsPage(page, query) {
    const next = query.get('n') === '2';
    return page.render('Props', {
        title: 'Props',
        lazy: counted('lazy', 'computed'),
        audit: optional(counted('audit', 'audit log')),
        flash: always(counted('flash', (times) => times)),
        stats: defer(counted('stats', '42 users')),
        chart: defer(counted('chart', [3, 1, 2]), { group: 'charts' }),
        feed: merge(() => (next ? [{ id: 2, text: 'two, edited' }, { id: 3, text: 'three' }] : [{ id: 1, text: 'one' }, { id: 2, text: 'two' }])).matchOn('id'),
        chat: deepMerge(() => (next ? { meta: { unread: 1 }, messages: ['second'] } : { meta: { room: 'lobby' }, messages: ['first'] })),
        plans: plans(),
    });
}

function scrollPage(page, query) {
    const current = Number(query.get('page') ?? 1);
    return page.render('Scroll', {
        title: 'Scroll',
        posts: scroll(() => ({ data: [{ id: current * 2 - 1 }, { id: current * 2 }], current }), {
            metadata: (value) => ({
                pageName: 'page',
                currentPage: value.current,
                previousPage: value.current > 1 ? value.current - 1 : null,
                nextPage: value.current < 3 ? value.current + 1 : null,
            }),
        }),
    });
}

async function app(page, request) {
    const { pathname, searchParams } = new URL(request.url);
    const route = `${request.method} ${pathname}`;
    switch (route) {
        case 'GET /':
            return page.render('Home', { title: 'Start', unsafe: '</script><script data-lab-page>globalThis.__page_injected=1</script>&\'"' });
        case 'GET /users':
            state.counter++;
            return page.render('Users', { title: 'Users', counter: state.counter, omitted: 'not requested' });
        case 'GET /form':
            return page.render('Form', { title: 'Form' });
        case 'POST /form':
            await request.json();
            return page.back({
                component: 'Form',
                props: { title: 'Form' },
                errors: { name: ['Name required', 'Second message'], 'address.city': ['City required'] },
            });
        case 'PUT /mutate/put':
        case 'DELETE /mutate/delete':
            // The app's own redirect, not one from the package: a 302 it must correct.
            return new Response(null, { status: 302, headers: { location: '/users' } });
        case 'GET /back':
            return page.back({ fallback: '/fallback' });
        case 'GET /location':
            try {
                return page.location(searchParams.get('target'));
            } catch (error) {
                if (!(error instanceof TypeError)) throw error;
                return Response.json({ refused: true }, { status: 422 });
            }
        case 'GET /props':
            return propsPage(page, searchParams);
        case 'GET /plans':
            return page.render('Plans', { title: 'Plans', plans: plans() });
        case 'GET /scroll':
            return scrollPage(page, searchParams);
        default:
            return page.render('NotFound', { title: 'Not found' }, { status: 404 });
    }
}

/** The lab's own routes never enter the package. */
function labRoute(route) {
    switch (route) {
        case 'GET /assets/app.js':
            return new Response(readFileSync(job.client), { headers: { 'content-type': 'text/javascript' } });
        case 'GET /favicon.ico':
            return new Response(null, { status: 204 });
        case 'GET /__lab/state':
            return Response.json(state);
        case 'POST /__lab/version':
            state.version = 'build-two';
            return Response.json({ version: state.version });
        default:
            return null;
    }
}

async function body(incoming) {
    const chunks = [];
    let length = 0;
    for await (const chunk of incoming) {
        length += chunk.length;
        if (length > job.max_body_bytes) throw new Error('body');
        chunks.push(chunk);
    }
    return Buffer.concat(chunks);
}

let served = 0;
async function serve(incoming, outgoing) {
    const received = await body(incoming);
    const { method, url, headers } = incoming;
    const route = `${method} ${url.split('?')[0]}`;
    if (route === 'POST /__lab/stop') {
        outgoing.writeHead(204).end();
        server.close();
        return;
    }
    let response = labRoute(route);
    if (!response) {
        state.requests.push({ method, path: url, inertia: headers['x-inertia'] ?? null, version: headers['x-inertia-version'] ?? null });
        const request = new Request(`http://${headers.host}${url}`, { method, headers, body: received.length > 0 ? received : undefined });
        response = await inertia.handle(request, (page) => app(page, request));
        served++;
    }
    const answer = Buffer.from(await response.arrayBuffer());
    outgoing.writeHead(response.status, [...response.headers].flat());
    outgoing.end(answer);
}

const server = createServer({ maxHeaderSize: job.max_header_bytes, requestTimeout: job.request_timeout * 1000 }, (incoming, outgoing) => {
    serve(incoming, outgoing).catch((error) => {
        appendFileSync(job.errors, `${error?.name ?? 'Error'}: ${String(error?.message).split('\n')[0]}\n`);
        if (outgoing.headersSent) outgoing.destroy();
        else outgoing.writeHead(599).end();
    });
});

server.on('close', () => {
    const counts = post('Profiler.takePreciseCoverage').result;
    post('Profiler.stopPreciseCoverage');
    session.disconnect();
    const root = files[0]?.path.replaceAll('\\', '/').split(`/node_modules/${PACKAGE}/`)[0] ?? null;
    const manifest = root === null ? {} : JSON.parse(readFileSync(`${root}/node_modules/${PACKAGE}/package.json`, 'utf8'));
    writeFileSync(job.loaded, JSON.stringify({
        schema: 'flabs.node-behaviour.v1',
        scope: 'judged-requests',
        complete: true,
        requests: served,
        environment: root,
        package: { name: manifest.name ?? null, version: manifest.version ?? null },
        files: files.map(({ scriptId, path, sha256 }) => ({
            path,
            sha256,
            functions: (counts.find((script) => script.scriptId === scriptId)?.functions ?? [])
                .filter((fn) => fn.ranges[0].count > 0)
                .map((fn) => ({ name: fn.functionName, offset: fn.ranges[0].startOffset, calls: fn.ranges[0].count })),
        })),
    }, null, 2));
    writeFileSync(job.state, JSON.stringify({ ...state, package_version: manifest.version ?? null }, null, 2));
});

server.listen(0, '127.0.0.1', () => {
    // Reading the counts resets them: everything up to here was setup.
    post('Profiler.takePreciseCoverage');
    console.log(JSON.stringify({ listening: server.address().port }));
});
