/**
 * How often a page may ask the server for news.
 *
 * ## Why this is a budget and not a constant
 *
 * Genie serves flabs through ONE php-cgi worker, which exits after 500 requests
 * and is not respawned — the site then answers 502 until someone restarts it.
 * The flow run theatre polled every 700ms and the document lab every 1.2s, so a
 * single watched run could spend the whole budget in minutes. Prism measured the
 * same thing on their lab: 5s + 3s polling killed it in about sixteen minutes.
 *
 * So a poll starts quick, because the first seconds of a run are when a person is
 * watching most closely, and backs off to a slow ceiling. A hidden tab does not
 * poll at all: nobody is reading it, and it would spend the budget of the tab that
 * is being read.
 */

const START_MS = 1_000;
const CEILING_MS = 5_000;
const GROWTH = 1.5;

/** A schedule that backs off each tick and resets when something new arrives. */
export function backoff() {
    let delay = START_MS;

    return {
        /** Wait, then run `next` — but not while the tab is hidden. */
        schedule(next: () => void): void {
            const wait = delay;
            delay = Math.min(CEILING_MS, Math.round(delay * GROWTH));
            setTimeout(() => whenVisible(next), wait);
        },
        /** New entries arrived: the run is active, so look again soon. */
        reset(): void {
            delay = START_MS;
        },
    };
}

/** Run `fn` now if the tab is visible, or as soon as it becomes visible. */
export function whenVisible(fn: () => void): void {
    if (typeof document === 'undefined' || document.visibilityState === 'visible') {
        fn();

        return;
    }

    const onChange = () => {
        if (document.visibilityState === 'visible') {
            document.removeEventListener('visibilitychange', onChange);
            fn();
        }
    };

    document.addEventListener('visibilitychange', onChange);
}
