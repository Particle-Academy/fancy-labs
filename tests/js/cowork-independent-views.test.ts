import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../../lanes/cowork/driver.mjs', import.meta.url), 'utf8');
const begin = source.indexOf('// ---- 4c. independent views.');
const end = source.indexOf('// ---- 5. masked fields', begin);
assert.ok(begin >= 0 && end > begin, 'execute the real independent-views scenario');
const scenario = source.slice(begin, end);

type Cursor = { x: number; y: number; route: string };
type Peer = { ref: string; page: { mouse: { move: (x: number, y: number) => Promise<void> } } };

/** A fast virtual transport: Ivy's navigation settles first; Jon's is delayed. */
async function replay(jonNeverSettles = false, leakCursor = false) {
    let clock = 10000;
    const dom: Record<string, string> = { ivy: '/', jon: '/' };
    const views: Record<string, Record<string, string>> = { ivy: { ivy: '/', jon: '/' }, jon: { ivy: '/', jon: '/' } };
    const cursors = new Map<string, Cursor>();
    const pending: Array<{ at: number; apply: () => void }> = [];
    let row: { cursor_seen_apart?: boolean; cursor_seen_together?: boolean } | undefined;
    let cursorReads = 0;
    const flush = () => {
        pending.sort((a, b) => a.at - b.at);
        while (pending[0]?.at <= clock) pending.shift()!.apply();
    };
    const sleep = async (ms: number) => { clock += ms; flush(); };
    const openPeer = async (ref: string): Promise<Peer> => ({
        ref,
        page: { mouse: { move: async (x, y) => {
            const cursor = { x, y, route: views[ref][ref] };
            pending.push({ at: clock + 1500, apply: () => cursors.set(ref, cursor) });
        } } },
    });
    const clickNav = async (peer: Peer, route: string) => {
        // A trusted click moves the pointer before the page reports its new route.
        await peer.page.mouse.move(50, 20);
        dom[peer.ref] = route;
        if (peer.ref === 'jon' && route === '/b' && jonNeverSettles) return;
        const delay = peer.ref === 'ivy' ? 300 : 2000;
        for (const observer of ['ivy', 'jon']) {
            pending.push({ at: clock + delay, apply: () => { views[observer][peer.ref] = route; } });
        }
    };
    const state = async (peer: Peer) => {
        flush();
        return { route: dom[peer.ref], peers: ['ivy', 'jon'].map((ref) => {
            const cursor = cursors.get(ref);
            if (ref !== peer.ref && cursor) cursorReads++;
            return { ref, route: views[peer.ref][ref], cursor: ref !== peer.ref && cursor && (leakCursor || cursor.route === views[peer.ref][peer.ref]) ? cursor : null };
        }) };
    };
    const until = async (check: () => unknown, ms = 5000, every = 100) => {
        const deadline = clock + ms;
        for (;;) {
            const value = await check();
            if (value || clock > deadline) return value;
            await sleep(every);
        }
    };
    await runInNewContext(`(async () => { ${scenario} })()`, {
        scenario: async (_name: string, run: () => Promise<typeof row>) => { row = await run(); },
        openPeer, clickNav, state, until, sleep,
        session: async () => ({}),
        all: () => ({}),
        socketFacts: () => ({ client_sent: 0, client_received: 0, errors: [] }),
        Date: { now: () => clock },
        job: { cursor_wait_ms: 8000, cursor_samples: 20 },
    });
    return { row, cursorReads };
}

test('independent views waits for both navigation acknowledgments before judging cursors', { timeout: 2000 }, async () => {
    const { row } = await replay();
    assert.equal(row?.cursor_seen_apart, false, 'a cursor from the previous route is not an independent-views violation');
    assert.equal(row?.cursor_seen_together, true, 'the same instrument still sees cursors after both peers share a route');
});

test('a navigation that never settles fails setup instead of judging an unready pair', { timeout: 2000 }, async () => {
    await assert.rejects(replay(true), /routes did not settle/);
});

test('a genuine cursor leak after navigation still fails the independent-views observation', { timeout: 2000 }, async () => {
    const { row } = await replay(false, true);
    assert.equal(row?.cursor_seen_apart, true);
});
