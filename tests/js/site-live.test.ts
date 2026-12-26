import assert from 'node:assert/strict';
import test from 'node:test';
import { SiteActivityCursor, SiteLiveTransport, livePollDelay } from '../../resources/js/lab/siteLive.ts';

const snapshot = (revision = 'opaque-1') => ({
    lane: { id: 7, run_id: 3, status: 'running' },
    page: { revision, finished: false, icons: {}, doc: { id: 'lane-7', seq: 0, meta: {}, nodes: {}, theme: {}, breakpoints: ['base'] } },
    events: [], live_enabled: true,
});
const op = { t: 'set_node_props' as const, id: 'title', patch: { content: 'Human words' } };
const json = (body: unknown, status = 200) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } });

test('native browser fetch keeps its global receiver when stored as a dependency', async () => {
    const client = new SiteLiveTransport(7, () => '', async function (this: typeof globalThis) {
        assert.equal(this === globalThis, true, 'Fetch lost its native global receiver.');
        return json(snapshot());
    });
    assert.equal((await client.read()).lane.id, 7);
});

test('live writes preserve the native operation and opaque revision with session/CSRF protections', async () => {
    const calls: Array<{ url: string; init: RequestInit }> = [];
    const client = new SiteLiveTransport(7, () => 'csrf-fixture', async (url, init) => {
        calls.push({ url: String(url), init: init! });
        return json(snapshot('opaque-2'));
    });
    const result = await client.write('opaque-1', op);
    assert.equal(result.kind, 'accepted');
    assert.equal(result.snapshot?.page?.revision, 'opaque-2');
    assert.equal(calls.length, 1);
    assert.equal(calls[0]!.url, '/lab/sites/7/live/ops');
    assert.deepEqual(JSON.parse(String(calls[0]!.init.body)), { basedOn: 'opaque-1', ops: [op] });
    assert.equal(calls[0]!.init.credentials, 'same-origin');
    assert.equal(new Headers(calls[0]!.init.headers).get('X-CSRF-TOKEN'), 'csrf-fixture');
    assert.equal(calls[0]!.init.redirect, 'error');
});

test('overlapping proposals cannot send a second write', async () => {
    let finish!: (response: Response) => void;
    let calls = 0;
    const client = new SiteLiveTransport(7, () => '', async () => {
        calls++;
        return new Promise<Response>((resolve) => { finish = resolve; });
    });
    const first = client.write('opaque-1', op);
    assert.equal((await client.write('opaque-1', op)).kind, 'busy');
    finish(json(snapshot('opaque-2')));
    assert.equal((await first).kind, 'accepted');
    assert.equal(calls, 1);
});

test('stale writes return authoritative state and never replay a proposal', async () => {
    let calls = 0;
    const client = new SiteLiveTransport(7, () => '', async () => {
        calls++;
        return json({ ...snapshot('agent-revision'), error: { code: 'surface_changed_under_you' } }, 409);
    });
    const result = await client.write('human-revision', op);
    assert.equal(result.kind, 'conflict');
    assert.equal(result.snapshot?.page?.revision, 'agent-revision');
    assert.equal(result.code, 'surface_changed_under_you');
    assert.equal(calls, 1);
});

test('lost acknowledgements and malformed success have unknown outcomes without retry', async () => {
    for (const mode of ['lost', 'wrong-lane', 'html']) {
        let calls = 0;
        const client = new SiteLiveTransport(7, () => '', async () => {
            calls++;
            if (mode === 'lost') throw new Error('response lost after server commit');
            if (mode === 'html') return new Response('<html>login</html>');
            return json({ ...snapshot(), lane: { id: 8, run_id: 3, status: 'running' } });
        });
        assert.equal((await client.write('opaque-1', op)).kind, 'unknown');
        assert.equal(calls, 1);
    }
});

test('authentication refusals are surfaced and a read never initializes or writes', async () => {
    const methods: unknown[] = [];
    const client = new SiteLiveTransport(7, () => '', async (_url, init) => {
        methods.push(init?.method);
        return json({ message: 'Unauthenticated.' }, 401);
    });
    await assert.rejects(client.read(), /401/);
    assert.equal((await client.write('opaque-1', op)).kind, 'refused');
    assert.deepEqual(methods, ['GET', 'POST']);
});

test('a stalled mutation is bounded and remains an unknown outcome', { timeout: 1000 }, async () => {
    const client = new SiteLiveTransport(7, () => '', async (_url, init) => new Promise<Response>((_resolve, reject) => {
        init!.signal!.addEventListener('abort', () => reject(new Error('aborted')), { once: true });
    }), 8);
    assert.equal((await client.write('opaque-1', op)).kind, 'unknown');
});

test('polling pauses while hidden or saving, slows on socket health and backs off on failures', () => {
    assert.equal(livePollDelay({ visible: false, pending: false, subscribed: false, active: true, failures: 0 }), false);
    assert.equal(livePollDelay({ visible: true, pending: true, subscribed: false, active: true, failures: 0 }), false);
    assert.equal(livePollDelay({ visible: true, pending: false, subscribed: false, active: true, failures: 0 }), 5000);
    assert.equal(livePollDelay({ visible: true, pending: false, subscribed: true, active: true, failures: 0 }), 30000);
    assert.equal(livePollDelay({ visible: true, pending: false, subscribed: false, active: false, failures: 0 }), 15000);
    assert.equal(livePollDelay({ visible: true, pending: false, subscribed: false, active: true, failures: 10 }), 60000);
});

test('activity emits only newly observed agent facts, without replaying initial history or human actions', () => {
    const cursor = new SiteActivityCursor();
    const event = (id: number, actor = 'agent') => ({ id, revision: `r${id}`, actor, kind: 'changed', op_count: 1, created_at: '2026-10-23 12:00:00', delivery: 'delivered', attempts: 1, failure_code: null });
    assert.deepEqual(cursor.take([event(1)]), []);
    assert.deepEqual(cursor.take([event(1), event(2, 'human'), event(3)]).map((e) => e.id), [3]);
    assert.deepEqual(cursor.take([event(2), event(3)]), []);
});
