/**
 * Following something on the server until there is nothing more to see.
 *
 * The run room follows two things at once — a run's lanes, and the selected
 * lane's steps — and both loops need the same four properties. This is that
 * loop, once, with no React in it so its contract is tested.
 *
 * ## It keeps polling when a poll fails
 *
 * flabs is served through a single PHP worker, so a poll can fail while that
 * worker is busy. A loop that died on the first thrown request left a run
 * showing as running forever, which is indistinguishable from a slow build —
 * the one thing a progress display must never be.
 *
 * ## It stops the moment the page stops caring
 *
 * `isCurrent` is asked before every request AND after it returns. An answer
 * that lands after the component unmounted, or after a newer loop replaced this
 * one, is dropped instead of applied — otherwise two loops for the same lane
 * would both append the same steps.
 *
 * ## The pace belongs to the caller
 *
 * `schedule` is the poll budget (`pollBudget.backoff`), and the caller resets it
 * from `onData` when something new arrived.
 */

export type Follow<T> = {
    /** One request. Throw for a transient failure; it is retried on the next tick. */
    fetch: () => Promise<T>;
    /** Apply one answer. Return true when there is nothing more to follow. */
    onData: (data: T) => boolean;
    /** Run `next` later. The page uses the poll budget; tests run it straight away. */
    schedule: (next: () => void) => void;
    /** False once the page has stopped caring (unmounted, or a newer loop started). */
    isCurrent: () => boolean;
    /** Ask at once rather than after the first wait. Default false. */
    immediate?: boolean;
};

export function follow<T>(loop: Follow<T>): void {
    const tick = async (): Promise<void> => {
        if (!loop.isCurrent()) return;

        let data: T;
        try {
            data = await loop.fetch();
        } catch {
            if (loop.isCurrent()) loop.schedule(() => void tick());

            return;
        }

        if (!loop.isCurrent()) return;

        if (loop.onData(data)) return;

        loop.schedule(() => void tick());
    };

    if (loop.immediate) {
        void tick();
    } else {
        loop.schedule(() => void tick());
    }
}
