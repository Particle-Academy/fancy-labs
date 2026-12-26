import assert from 'node:assert/strict';
import test from 'node:test';
import { budgetedTransport, messageParts, resolveOverseerRef, type Pace } from '../../resources/js/lab/overseerChat.ts';

type Ev = { seq: number };

/** A scheduler the test runs by hand: nothing fires until `step()`. */
function manualPace() {
    const queue: (() => void)[] = [];
    let resets = 0;
    const pace: Pace = {
        schedule: (next) => void queue.push(next),
        reset: () => void (resets += 1),
    };

    return {
        pace: () => pace,
        pending: () => queue.length,
        resets: () => resets,
        async step() {
            const next = queue.shift();
            assert.ok(next, 'nothing was scheduled');
            next();
            await new Promise((r) => setTimeout(r, 0));
        },
    };
}

function fakeInner(batches: Ev[][]) {
    const asked: number[] = [];

    return {
        asked,
        transport: {
            subscribe: () => {
                throw new Error('the lab never opens fancy-chat-ui\'s own stream: it holds the one PHP worker');
            },
            fetchAfter: async (after: number) => {
                asked.push(after);
                const events = batches.shift() ?? [];

                return { events, next: events.length ? events[events.length - 1]!.seq : after };
            },
            send: async () => ({ messageId: 'm', seq: 1, delivery: 'sent' }),
            cancel: async () => ({ outcome: 'unsupported' as const }),
            unsend: async () => ({ ok: true }),
            decide: async () => ({}),
            answer: async () => ({}),
            revertUndo: async () => ({}),
        },
    };
}

test('it polls on the lab budget, from the cursor, and resets the pace when news arrives', async () => {
    const clock = manualPace();
    const inner = fakeInner([[{ seq: 1 }, { seq: 2 }], []]);
    const t = budgetedTransport(inner.transport as never, clock.pace);
    const got: number[] = [];
    let cursor = 0;

    const stop = t.subscribe({
        after: () => cursor,
        onEvents: (events) => {
            for (const e of events as unknown as Ev[]) got.push(e.seq);
            cursor = got[got.length - 1] ?? cursor;
        },
    });

    // Opening the thread reads it once at once.
    await new Promise((r) => setTimeout(r, 0));
    assert.deepEqual(got, [1, 2]);
    assert.equal(clock.resets(), 1);

    t.setActive(true);
    await clock.step();
    assert.deepEqual(inner.asked, [0, 2], 'each poll resumes after the last seq applied');
    stop();
});

test('an idle thread is not polled at all; a send or a decision pokes it', async () => {
    const clock = manualPace();
    const inner = fakeInner([[], [], []]);
    const t = budgetedTransport(inner.transport as never, clock.pace);
    const stop = t.subscribe({ after: () => 0, onEvents: () => {} });
    await new Promise((r) => setTimeout(r, 0));

    assert.equal(inner.asked.length, 1);
    assert.equal(clock.pending(), 0, 'nothing is running and nobody else writes to this thread, so nothing polls');

    await t.send({ parts: [] });
    assert.equal(clock.pending(), 1, 'sending starts the poll');
    await clock.step();
    assert.equal(inner.asked.length, 2);
    stop();
    assert.equal(clock.pending(), 0);
});

test('a stopped subscription never polls again', async () => {
    const clock = manualPace();
    const inner = fakeInner([[], []]);
    const t = budgetedTransport(inner.transport as never, clock.pace);
    const stop = t.subscribe({ after: () => 0, onEvents: () => {} });
    await new Promise((r) => setTimeout(r, 0));
    t.setActive(true);
    stop();
    while (clock.pending() > 0) await clock.step();
    assert.equal(inner.asked.length, 1);
});

test('a message is its text and an image part per reference, cited by the lab ref', () => {
    assert.deepEqual(messageParts('make one like this', ['overseer-reference:7']), [
        { id: 'text', kind: 'text', format: 'plain', text: 'make one like this' },
        { id: 'img0', kind: 'image', ref: 'overseer-reference:7', alt: 'Attached reference 1' },
    ]);
    assert.deepEqual(messageParts('  ', ['overseer-reference:7']).map((p) => p.kind), ['image']);
});

test('only the lab\'s own refs resolve, and only to same-origin paths', () => {
    assert.deepEqual(resolveOverseerRef({ id: 'i', kind: 'image', ref: 'overseer-reference:12', alt: 'x' }), { src: '/lab/overseer/reference/12/image', href: '/lab/overseer/reference/12/image' });
    assert.equal(resolveOverseerRef({ id: 'i', kind: 'image', ref: 'overseer-reference:12/../../x', alt: 'x' }), null);
    assert.equal(resolveOverseerRef({ id: 'i', kind: 'image', ref: '//evil.example/pixel.png', alt: 'x' }), null);
    assert.equal(resolveOverseerRef({ id: 'i', kind: 'image', ref: 'https://evil.example/p.png', alt: 'x' }), null);
});
