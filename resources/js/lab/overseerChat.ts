import type { ChatTransport, SubscribeHandlers } from '@particle-academy/fancy-chat-ui';

/**
 * The lab's pieces of the Overseer's fancy-chat surface, kept free of React and
 * of the DOM so they run under `node --test`.
 */

/** The shape of `pollBudget.backoff()`, injectable so a test can drive it by hand. */
export type Pace = { schedule(next: () => void): void; reset(): void };

export type BudgetedTransport = ChatTransport & {
    /** A turn is (or is not) in flight. Only a live turn keeps the poll going. */
    setActive(active: boolean): void;
    /** Something just happened that will produce events: look soon. */
    poke(): void;
};

/**
 * fancy-chat-ui's HTTP transport, polled on the LAB's budget.
 *
 * ## Why not its own subscribe
 *
 * The transport's `subscribe` opens SSE and falls back to long-poll; both HOLD a
 * request open. Genie serves flabs through ONE php-cgi worker that exits after
 * 500 requests, so a held request is a lab that answers nothing else, and a
 * 250ms empty-poll gap spends the worker's whole life in two minutes.
 *
 * So the subscription is replaced by the lab's own: read once on open, then
 * poll with `fetchAfter` (the server holds nothing, `poll.max_wait_ms` is 0) on
 * the backoff budget, only while a turn is in flight, and never in a hidden tab
 * (`pollBudget.whenVisible`, inside `schedule`). Nobody else writes to the
 * Overseer's thread, so an idle thread needs no polling: a send, a decision or
 * an answer pokes it.
 */
export function budgetedTransport(inner: ChatTransport, pace: () => Pace): BudgetedTransport {
    let active = false;
    let wake: (() => void) | null = null;

    const transport: BudgetedTransport = {
        ...inner,
        subscribe(h: SubscribeHandlers) {
            let stopped = false;
            let scheduled = false;
            const p = pace();

            const tick = async () => {
                scheduled = false;
                if (stopped) return;
                try {
                    const r = await inner.fetchAfter(h.after());
                    if (stopped) return;
                    if (r.events?.length) {
                        h.onEvents(r.events);
                        p.reset();
                    }
                    h.onConnection?.('polling');
                } catch (error) {
                    if (stopped) return;
                    h.onError?.(error);
                    h.onConnection?.('retrying');
                }
                if (active) later();
            };
            const later = () => {
                if (stopped || scheduled) return;
                scheduled = true;
                p.schedule(() => void tick());
            };

            wake = () => {
                p.reset();
                later();
            };
            h.onMode?.('poll');
            h.onConnection?.('connecting');
            void tick();

            return () => {
                stopped = true;
                wake = null;
                h.onConnection?.('closed');
            };
        },
        setActive(next: boolean) {
            const started = next && !active;
            active = next;
            if (started) wake?.();
        },
        poke() {
            wake?.();
        },
        send: async (input) => {
            const r = await inner.send(input);
            wake?.();
            return r;
        },
        decide: async (id, input) => {
            const r = await inner.decide(id, input);
            wake?.();
            return r;
        },
        answer: async (id, input) => {
            const r = await inner.answer(id, input);
            wake?.();
            return r;
        },
    };

    return transport;
}

export type OverseerPart = { id: string; kind: string; [k: string]: unknown };

/** A message: its words, then one image part per stored reference. */
export function messageParts(text: string, refs: string[]): OverseerPart[] {
    const parts: OverseerPart[] = [];
    if (text.trim() !== '') parts.push({ id: 'text', kind: 'text', format: 'plain', text });
    refs.forEach((ref, i) => parts.push({ id: `img${i}`, kind: 'image', ref, alt: `Attached reference ${i + 1}` }));

    return parts;
}

const REFERENCE = /^overseer-reference:(\d+)$/;

/**
 * Where a part's ref points. Only the lab's own reference ids resolve, and only
 * to a same-origin path the lab builds: a ref is data from the log, and the log
 * holds what a model wrote as well as what the person did.
 */
export function resolveOverseerRef(part: OverseerPart): { src: string; href: string } | null {
    const match = typeof part.ref === 'string' ? REFERENCE.exec(part.ref) : null;
    if (!match) return null;
    const url = `/lab/overseer/reference/${match[1]}/image`;

    return { src: url, href: url };
}
