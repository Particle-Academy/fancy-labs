import assert from 'node:assert/strict';
import test from 'node:test';
import { follow } from '../../resources/js/lab/follow.ts';

/** A loop that stops polling fails on the timeout rather than hanging the suite. */
const within = { timeout: 2000 };

test('it follows until the answer says there is nothing more', within, async () => {
    const seen: number[] = [];
    const answers = [1, 2, 3];

    await new Promise<void>((resolve) => {
        follow<number>({
            immediate: true,
            fetch: async () => {
                const next = answers.shift();
                if (next === undefined) throw new Error('polled after it should have stopped');

                return next;
            },
            onData: (n) => {
                seen.push(n);
                if (n === 3) setTimeout(resolve, 0);

                return n === 3;
            },
            schedule: (next) => queueMicrotask(next),
            isCurrent: () => true,
        });
    });

    assert.deepEqual(seen, [1, 2, 3]);
});

test('a poll that throws is retried rather than abandoning what it follows', within, async () => {
    const seen: string[] = [];
    const script: Array<string | Error> = ['running', new Error('502 while the only worker was busy'), 'done'];

    await new Promise<void>((resolve) => {
        follow<string>({
            immediate: true,
            fetch: async () => {
                const next = script.shift();
                if (next === undefined) throw new Error('polled after the script ran out');
                if (next instanceof Error) throw next;

                return next;
            },
            onData: (state) => {
                seen.push(state);
                if (state === 'done') setTimeout(resolve, 0);

                return state === 'done';
            },
            schedule: (next) => queueMicrotask(next),
            isCurrent: () => true,
        });
    });

    assert.deepEqual(seen, ['running', 'done']);
});

test('an answer that lands after the page stopped caring is dropped, not applied', within, async () => {
    let current = true;
    const applied: string[] = [];
    let polls = 0;

    await new Promise<void>((resolve) => {
        follow<string>({
            immediate: true,
            fetch: async () => {
                polls++;
                // The component unmounts, or a newer loop replaces this one, mid-request.
                current = false;
                setTimeout(resolve, 5);

                return 'a step that must not be appended twice';
            },
            onData: (step) => {
                applied.push(step);

                return false;
            },
            schedule: (next) => queueMicrotask(next),
            isCurrent: () => current,
        });
    });

    assert.equal(polls, 1);
    assert.deepEqual(applied, []);
});

test('without immediate, the first request waits for the schedule', within, async () => {
    let polls = 0;
    let scheduled: (() => void) | null = null;

    follow<number>({
        fetch: async () => {
            polls++;

            return 1;
        },
        onData: () => true,
        schedule: (next) => {
            scheduled = next;
        },
        isCurrent: () => true,
    });

    await new Promise((r) => setTimeout(r, 5));
    assert.equal(polls, 0, 'asked before the first wait');

    (scheduled as unknown as () => void)();
    await new Promise((r) => setTimeout(r, 5));
    assert.equal(polls, 1);
});
