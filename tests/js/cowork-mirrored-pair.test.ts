import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import { runInNewContext } from 'node:vm';

// The REAL mirroredPair from the cowork driver, run on a virtual clock against fake pages.
//
// Why: Genie's shared WebSockets service accepts about 20 new connections a minute
// (measured 2026-11-24: 20 accepted, then every handshake closed 1006 until the
// 60 s window rolled over). fancy-query's client retries a refused connect after
// 1, 2, 5 and 10 s, so a page whose connect lands past the budget subscribes 18 s
// late. mirroredPair attached, joined and handed the pages to the checks without
// waiting for the channel, so admin never heard bob's late join and every check
// after it cascaded (runs 1291, 1293, 1295: lanes 1580, 1582, 1584).
const source = readFileSync(new URL('../../lanes/cowork/driver.mjs', import.meta.url), 'utf8');
const begin = source.indexOf('/** Admin starts; Bob joins');
const end = source.indexOf('const lists = ', begin);
assert.ok(begin >= 0 && end > begin, 'execute the real mirroredPair');
const pairSource = source.slice(begin, end);

type Peer = { ref: string; opened: number | null; subscribedAt: number | null; attachedAt: number | null };

/** `refusedFor[ref]`: how long after its channel is opened that page's socket is refused. */
async function replay(refusedFor: Record<string, number>) {
    let clock = 1_000_000;
    const log: string[] = [];
    const peers: Record<string, Peer> = {};
    const sleep = async (ms: number) => { clock += ms; };
    const until = async (check: () => Promise<unknown>, ms = 5_000, every = 100) => {
        const deadline = clock + ms;
        for (;;) {
            const value = await check();
            if (value || clock > deadline) return value;
            await sleep(every);
        }
    };
    const subscribed = (p: Peer) => p.opened !== null && clock >= p.opened + (refusedFor[p.ref] ?? 0);
    const openPeer = async (ref: string) => {
        peers[ref] = { ref, opened: null, subscribedAt: null, attachedAt: null };
        return { ref };
    };
    // The browser functions are told apart by what they call; nothing runs in a page here.
    const lab = async (peer: { ref: string }, fn: (...a: unknown[]) => unknown) => {
        const p = peers[peer.ref];
        const body = String(fn);
        if (body.includes('mirrored.state')) {
            if (subscribed(p) && p.subscribedAt === null) p.subscribedAt = clock;
            return { ready: p.attachedAt !== null, subscribed: subscribed(p), peers: [], socket: { retries: 0 } };
        }
        if (body.includes('lab.start')) { log.push(`${clock} start ${p.ref}`); return { status: 201, body: { session: { id: 's1' } } }; }
        if (body.includes('lab.join')) { log.push(`${clock} join ${p.ref}`); return { status: 200, body: { session: { id: 's1' } } }; }
        if (body.includes('mirrored.open')) { p.opened = clock; log.push(`${clock} open ${p.ref}`); return undefined; }
        if (body.includes('mirrored.attach')) { p.attachedAt = clock; log.push(`${clock} attach ${p.ref}`); return undefined; }
        throw new Error(`unexpected page call: ${body}`);
    };
    const ms = (peer: { ref: string }) => lab(peer, () => (globalThis as any).window.lab.mirrored.state());
    const context: Record<string, unknown> = {
        writeScenario: () => undefined,
        mirroredScenario: {},
        mirroredClient: {},
        openPeer,
        lab,
        sleep,
        until,
        ms,
        JSON,
        Error,
        Promise,
        Date: { now: () => clock },
    };
    runInNewContext(`${pairSource}\nglobalThis.mirroredPair = mirroredPair;`, context);
    const pair = context.mirroredPair as (field: string, bobDelay: number) => Promise<Record<string, any>>;
    let result: Record<string, any> | null = null;
    let error: Error | null = null;
    try {
        result = await pair('textarea', 1_000);
    } catch (e) {
        error = e as Error;
    }
    return { result, error, peers, log, clock };
}

test('a page whose socket is refused for 18 s is not attached or measured until its channel is subscribed', async () => {
    const { result, error, peers } = await replay({ admin: 18_000, bob: 18_000 });
    assert.equal(error, null, String(error));
    const admin = peers.admin!;
    const bob = peers.bob!;
    assert.ok(admin.attachedAt! >= admin.opened! + 18_000, `admin attached ${admin.attachedAt! - admin.opened!} ms after opening its channel, before the socket subscribed (18000 ms)`);
    assert.ok(bob.attachedAt! >= bob.opened! + 18_000, `bob attached ${bob.attachedAt! - bob.opened!} ms after opening its channel, before the socket subscribed (18000 ms)`);
    // The late join is measured from bob's attach: by then BOTH pages must be on the channel.
    assert.ok(result!.attachedAt >= admin.opened! + 18_000 && result!.attachedAt >= bob.opened! + 18_000);
    // The early-joined channel is still early: a second between subscribing and attaching.
    assert.ok(result!.channel_early_ms >= 1_000, `channel_early_ms ${result!.channel_early_ms}`);
    // And the run says it waited, so a slow socket service is visible in the facts.
    assert.ok(result!.socket.admin.waited_ms >= 18_000, JSON.stringify(result!.socket));
    assert.ok(result!.socket.bob.waited_ms >= 18_000, JSON.stringify(result!.socket));
});

test('a healthy socket costs no extra wait and keeps the scripted order', async () => {
    const { result, error, log } = await replay({});
    assert.equal(error, null, String(error));
    assert.deepEqual(log.map((l) => l.split(' ').slice(1).join(' ')), ['start admin', 'open admin', 'attach admin', 'join bob', 'open bob', 'attach bob']);
    assert.ok(result!.socket.admin.waited_ms < 500 && result!.socket.bob.waited_ms < 500, JSON.stringify(result!.socket));
});

test('a socket the service never lets in fails the pair by name instead of cascading into the checks', async () => {
    const { error, peers } = await replay({ bob: 10_000_000 });
    assert.ok(error, 'mirroredPair must refuse to hand over a page that never subscribed');
    assert.match(error!.message, /bob/);
    assert.match(error!.message, /never subscribed/);
    assert.equal(peers.bob!.attachedAt, null, 'bob is never attached on a channel that is not subscribed');
});
