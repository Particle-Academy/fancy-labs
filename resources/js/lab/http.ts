import { router } from '@inertiajs/react';

/**
 * Every request a lab page sends to the server, through ONE helper.
 *
 * The CSRF lookup and a `post` wrapper had been written five times — the test
 * page, the document lab, the run theatre, the Overseer flyout and inline in the
 * flow lab — and they had drifted: one parsed the body without checking the
 * status, one returned the raw promise, one survived a non-JSON answer and the
 * rest threw on it. A 419 or a 502 then read differently depending on which
 * button you had pressed.
 *
 * ## It always answers
 *
 * `send` never throws. A request that did not reach the server comes back as
 * status 0 with an `error`, and a body that is not JSON comes back with an
 * `error` naming the status, so every caller can show a refusal inline with the
 * same two lines. A thrown fetch inside a click handler is an unhandled
 * rejection and a button that simply did nothing.
 *
 * ## It asks for JSON
 *
 * `Accept: application/json` is what makes Laravel answer a validation failure,
 * a 404 or an expired CSRF token as JSON instead of an HTML page the caller
 * cannot read.
 */

export type Method = 'GET' | 'POST' | 'PATCH' | 'DELETE';

export type Answer<T = Record<string, unknown>> = {
    ok: boolean;
    /** 0 when the request never reached the server. */
    status: number;
    json: T & { error?: unknown; message?: unknown };
};

/** The page's CSRF token. Read at call time, so it is SSR-safe to import. */
export function csrfToken(): string {
    if (typeof document === 'undefined') return '';

    return document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content ?? '';
}

export async function send<T = Record<string, unknown>>(method: Method, url: string, body?: unknown): Promise<Answer<T>> {
    let res: Response;

    try {
        res = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method === 'GET' ? {} : { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() }),
            },
            body: body === undefined || method === 'GET' ? undefined : JSON.stringify(body),
        });
    } catch (e) {
        return {
            ok: false,
            status: 0,
            json: { error: `The request did not reach the server: ${e instanceof Error ? e.message : String(e)}` } as Answer<T>['json'],
        };
    }

    let json: Answer<T>['json'];
    try {
        json = (await res.json()) as Answer<T>['json'];
    } catch {
        json = { error: `The server answered ${res.status}.` } as Answer<T>['json'];
    }

    return { ok: res.ok, status: res.status, json };
}

export const getJson = <T = Record<string, unknown>>(url: string) => send<T>('GET', url);
export const postJson = <T = Record<string, unknown>>(url: string, body?: unknown) => send<T>('POST', url, body);
export const patchJson = <T = Record<string, unknown>>(url: string, body?: unknown) => send<T>('PATCH', url, body);
export const deleteJson = <T = Record<string, unknown>>(url: string) => send<T>('DELETE', url);

/**
 * A GET whose answer is TEXT, under the same contract as `send`: it never
 * throws, and a failure carries the server's own words in `error`.
 */
export async function getText(url: string): Promise<{ ok: boolean; status: number; text: string; error?: string }> {
    let res: Response;

    try {
        res = await fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
    } catch (e) {
        return { ok: false, status: 0, text: '', error: `The request did not reach the server: ${e instanceof Error ? e.message : String(e)}` };
    }

    const text = await res.text().catch(() => '');

    return res.ok ? { ok: true, status: res.status, text } : { ok: false, status: res.status, text: '', error: text || `The server answered ${res.status}.` };
}

/**
 * The refusal a failed answer carries, in the server's words.
 *
 * Controllers answer `{error}` (lanes, runs, the gate) or `{message}` (drafting,
 * Laravel's own validation), so both are read rather than one assumed.
 */
export function refusalOf(answer: Answer<unknown>, fallback: string): string {
    const { error, message } = answer.json ?? {};

    if (typeof error === 'string' && error !== '') return error;
    if (typeof message === 'string' && message !== '') return message;

    return fallback;
}

/**
 * Re-read some of the page's props from the server, and resolve when that is done.
 *
 * `async` for background refreshes, so a poll never cancels — and is never
 * cancelled by — the reload that follows a person's own change.
 */
export function reloadProps(only: string[], { background = false }: { background?: boolean } = {}): Promise<void> {
    return new Promise((resolve) => {
        router.reload({ only, async: background, showProgress: !background, onFinish: () => resolve() });
    });
}
