import {
    authenticateWithPasskey,
    normalizeCeremonyError,
    PasskeyCeremonyError,
    PasskeyServerError,
    type PasskeyTransport,
} from '@particle-academy/fancy-passkeys-ui/client';

/**
 * The owner's passkey step-up in the browser (App\Lab\Owner on the server).
 *
 * A gated owner action answers 428 `step_up_required` with a challenge: a
 * passkey assertion bound to that ONE action, or, while no passkey is enrolled,
 * where to enrol one. performStepUp() runs the ceremony with
 * @particle-academy/fancy-passkeys-ui's own authenticateWithPasskey(), through a
 * transport that answers its two legs from the challenge already in hand and
 * captures the response as the proof. The proof is sent back with the SAME
 * request; nothing here can complete a ceremony without the authenticator.
 *
 * Plain .ts, no JSX.
 */

export type StepUpChallenge =
    | { method: 'passkey'; state: string; publicKey: Record<string, unknown>; context: Record<string, unknown> }
    | { method: 'enrol-first'; enrol_url: string; message: string };

export type StepUpProof = { state: string; response: unknown };

/** The last reason a step-up did not produce a proof, for a page to show. */
export let lastStepUpProblem: string | null = null;

export async function performStepUp(challenge: Record<string, unknown>): Promise<StepUpProof | null> {
    const c = challenge as StepUpChallenge;
    if (c.method !== 'passkey') {
        lastStepUpProblem = c.method === 'enrol-first' ? c.message : 'The server asked for a step-up this page cannot perform.';
        return null;
    }
    let proof: StepUpProof | null = null;
    const answering: PasskeyTransport = {
        async post(path: string, body?: unknown): Promise<unknown> {
            if (path === '/login/options') return { state: c.state, publicKey: c.publicKey };
            if (path === '/login') {
                const b = body as { state: string; response: unknown };
                proof = { state: b.state, response: b.response };
                return { user: null, credential: null };
            }
            throw new PasskeyCeremonyError('ceremony_failed', `Unexpected step-up leg ${path}.`);
        },
    };
    try {
        await authenticateWithPasskey(answering);
        lastStepUpProblem = null;
    } catch (error) {
        lastStepUpProblem = normalizeCeremonyError(error).message;
        return null;
    }

    return proof;
}

function xsrf(): Record<string, string> {
    const meta = document.querySelector<HTMLMetaElement>('meta[name=csrf-token]')?.content;
    if (meta) return { 'X-CSRF-TOKEN': meta };
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    return cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) } : {};
}

/**
 * A fancy-passkeys-ui transport for the lab's own owner endpoints
 * (/owner/passkeys/*) that performs the step-up when one is asked for, and
 * re-sends once with the proof. Errors arrive as PasskeyServerError, as the
 * package's createFetchTransport reports them.
 */
export function ownerTransport(baseUrl = '/owner/passkeys'): PasskeyTransport {
    const send = async (path: string, body: unknown) => {
        const res = await fetch(`${baseUrl}${path}`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...xsrf() },
            body: JSON.stringify(body ?? {}),
        });
        let json: any = null;
        try {
            json = await res.json();
        } catch {
            json = null;
        }
        return { res, json };
    };

    return {
        async post(path: string, body?: unknown): Promise<unknown> {
            let { res, json } = await send(path, body);
            if (res.status === 428 && json?.error?.code === 'step_up_required') {
                const proof = await performStepUp(json.error.step_up ?? {});
                if (proof === null) {
                    throw new PasskeyServerError('step_up_required', lastStepUpProblem ?? 'This needs a passkey confirmation.', { status: 428 });
                }
                ({ res, json } = await send(path, { ...((body ?? {}) as Record<string, unknown>), step_up: proof }));
            }
            if (!res.ok) {
                const code = typeof json?.error?.code === 'string' ? json.error.code : `http_${res.status}`;
                const reason = typeof json?.error?.reason === 'string' ? ` (${json.error.reason})` : '';
                throw new PasskeyServerError(code, `${json?.error?.message ?? 'Refused.'}${reason}`, { status: res.status });
            }
            return json;
        },
    };
}
