// The `laravel-jobs` benchmark's client leg: @particle-academy/job-board's
// JobsClient, imported as a consumer imports it, driven over real HTTP at the
// built host (the starter kit + laravel-jobs + the host overlay), served on
// loopback with a seeded per-run SQLite file.
//
//   node lanes/laravel-jobs/drive.mjs <job.json>
//
// job: {"base": "http://127.0.0.1:<port>", "scenarios": <scenarios.json>, "out": <file>}
//
// It writes STATUSES and BODIES, never a verdict (App\Lab\LaravelJobs\LaravelJobsChecks
// judges). Run with NODE_V8_COVERAGE by the runner, so what LOADED is measured.
//
// Moved from laravel-jobs-reference tests/js/jobs-client-routes.test.ts. Two
// things it learned the hard way are kept on purpose:
//
// - "Not 404" is the route-agreement assertion. Most endpoints need a session
//   this leg does not have, and that does not matter: Laravel can only refuse
//   a request it ROUTED, so a 401/403/422 proves the URL is one the package
//   serves, and a 404 is the drift. No caller-supplied user_id is enabled to
//   get past auth: that setting WAS defect 2.
// - The canary. The shared axios instance must NOT set validateStatus to accept
//   everything: it once did, statusOf() answered 200 for every call, and twelve
//   route assertions passed asserting nothing. So the leg first proves it can
//   see a 404, and the checks treat route-agreement as unknown if it cannot.
import { existsSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const [, , jobFile] = process.argv;
const job = JSON.parse(readFileSync(jobFile, 'utf8'));
const doc = JSON.parse(readFileSync(job.scenarios, 'utf8'));
const live = doc.live;
const out = { package: '@particle-academy/job-board', version: null, board: {}, canary: null, routes: {}, spoofing: {}, errors: [] };

/** The status a call answered with: 200 when it resolved, the response's status when it threw. */
async function statusOf(call) {
    try {
        await call();
        return 200;
    } catch (e) {
        const status = e?.response?.status;
        if (status === undefined) throw e;
        return status;
    }
}

const short = (v) => {
    const s = typeof v === 'string' ? v : JSON.stringify(v);
    return s === undefined ? '' : s.slice(0, 4000);
};

try {
    const { JobsClient } = await import('@particle-academy/job-board');
    const { default: axios } = await import('axios');
    // job-board's `exports` names only ".", so its package.json is not
    // importable; read it beside the entry point that resolved.
    let dir = dirname(fileURLToPath(import.meta.resolve('@particle-academy/job-board')));
    while (!existsSync(join(dir, 'package.json')) && dirname(dir) !== dir) dir = dirname(dir);
    const manifest = JSON.parse(readFileSync(join(dir, 'package.json'), 'utf8'));
    out.version = manifest.name === out.package ? manifest.version ?? null : null;

    // The host's OWN instance (job-board 0.3.0's `http` option), as a consumer passes it.
    const http = axios.create({ baseURL: `${job.base}/api/jobs`, headers: { Accept: 'application/json' } });
    const client = new JobsClient({ http, employerId: 1 });

    // ---- the public board
    try {
        const page = await client.listPostings();
        out.board.list = { status: 200, slugs: (page?.data ?? []).map((p) => p.slug) };
    } catch (e) {
        out.board.list = { status: e?.response?.status ?? null, error: String(e?.message ?? e) };
    }
    try {
        const posting = await client.getPosting(live.published_slug);
        out.board.get = { status: 200, slug: posting?.slug ?? null, title: posting?.title ?? null };
    } catch (e) {
        out.board.get = { status: e?.response?.status ?? null, error: String(e?.message ?? e) };
    }
    out.board.unknown = { status: await statusOf(() => client.getPosting(live.unknown_slug)) };
    out.board.draft = { status: await statusOf(() => client.getPosting(live.draft_slug)) };

    // ---- the canary, then every other client method
    out.canary = { status: await statusOf(() => http.get(live.canary_path)) };
    const calls = {
        listMyApplications: () => client.listMyApplications(),
        apply: () => client.apply(live.published_slug, { cover_letter: 'hi' }),
        withdraw: () => client.withdraw(1),
        listEmployerPostings: () => client.listEmployerPostings(),
        createPosting: () => client.createPosting({ title: 'x', description: 'y' }),
        updatePosting: () => client.updatePosting(1, { title: 'x' }),
        deletePosting: () => client.deletePosting(1),
        publishPosting: () => client.publishPosting(1),
        unpublishPosting: () => client.unpublishPosting(1),
        closePosting: () => client.closePosting(1),
        listEmployerApplications: () => client.listEmployerApplications(),
        setApplicationStatus: () => client.setApplicationStatus(1, 'reviewing'),
    };
    for (const name of live.client_methods) {
        try {
            out.routes[name] = { status: await statusOf(calls[name]) };
        } catch (e) {
            out.routes[name] = { status: null, error: String(e?.message ?? e) };
        }
    }

    // ---- spoofing, live (validateStatus per call, never on the shared instance)
    const raw = async (config) => {
        const res = await http.request({ ...config, validateStatus: () => true });
        return { status: res.status, body: short(res.data) };
    };
    out.spoofing.query = await raw({ method: 'get', url: 'my-applications', params: { user_id: 1 } });
    out.spoofing.header = await raw({ method: 'get', url: 'my-applications', headers: { 'X-Candidate-Id': '1' } });
    out.spoofing.anonymous = await raw({ method: 'get', url: 'my-applications' });
} catch (e) {
    out.errors.push(`the client leg did not complete: ${e?.constructor?.name ?? 'Error'}: ${e?.message ?? ''}`);
}

writeFileSync(job.out, JSON.stringify(out, null, 1));
