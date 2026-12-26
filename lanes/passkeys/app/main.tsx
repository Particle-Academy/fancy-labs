// The `passkeys` benchmark's browser app: what a consumer builds with
// @particle-academy/fancy-passkeys-ui. The SAME bundle is served in front of
// the Laravel host and the Node host, because the two speak one wire format.
//
// The driver (lanes/passkeys/driver.mjs) drives it only through stable
// handles: the package's own `data-fancy-passkey-*` attributes, plus the
// app's `data-lab-*` ones below. Nothing here knows which backend it talks to.
import { StrictMode, useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    PasskeyManager,
    PasskeySignIn,
    authenticateWithPasskey,
    createFetchTransport,
    registerPasskey,
    type PasskeyManagerState,
    type PasskeySignInState,
} from '@particle-academy/fancy-passkeys-ui';
import '@particle-academy/fancy-passkeys-ui/styles.css';

const transport = createFetchTransport({ baseUrl: '/passkeys' });

function xsrf(): Record<string, string> {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    return cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) } : {};
}

async function call(method: 'GET' | 'POST', path: string): Promise<{ status: number; body: any }> {
    const res = await fetch(path, { method, credentials: 'same-origin', headers: { Accept: 'application/json', ...(method === 'POST' ? xsrf() : {}) } });
    let body: any = null;
    try {
        body = await res.json();
    } catch {
        body = null;
    }
    if (!res.ok) {
        const error = new Error(body?.error?.code ?? `http_${res.status}`) as Error & { status?: number };
        error.status = res.status;
        throw error;
    }
    return { status: res.status, body };
}

const EMPTY_MANAGER: PasskeyManagerState = { passkeys: [], pendingRevoke: null, renamingId: null, draftName: '', status: 'idle', error: null };
const EMPTY_SIGN_IN: PasskeySignInState = { status: 'idle', email: '', error: null };

function App() {
    const [account, setAccount] = useState<string | null>(null);
    const [signedIn, setSignedIn] = useState<string | null>(null);
    const [manager, setManager] = useState<PasskeyManagerState>(EMPTY_MANAGER);
    const [signIn, setSignIn] = useState<PasskeySignInState>(EMPTY_SIGN_IN);
    const [listed, setListed] = useState(0);
    const [enrolled, setEnrolled] = useState(0);

    const refresh = useCallback(async () => {
        const { body } = await call('GET', '/lab/passkeys');
        setManager((m) => ({ ...m, passkeys: body.passkeys }));
        setListed((n) => n + 1);
    }, []);

    const who = useCallback(async () => {
        const { body } = await call('GET', '/lab/me');
        setAccount(body.user?.email ?? null);
    }, []);

    useEffect(() => {
        void who();
    }, [who]);

    return (
        <main data-lab-app="passkeys" data-lab-account={account ?? ''} data-lab-signed-in={signedIn ?? ''} data-lab-listed={listed} data-lab-enrolled={enrolled}>
            <h1>Fancy Passkeys lab</h1>
            <section>
                <button
                    data-lab-action="session"
                    type="button"
                    onClick={async () => {
                        await call('GET', '/lab/session');
                        await who();
                        await refresh();
                    }}
                >
                    Sign in as the account holder
                </button>
                <button
                    data-lab-action="sign-out"
                    type="button"
                    onClick={async () => {
                        await call('GET', '/lab/logout');
                        setSignedIn(null);
                        setSignIn(EMPTY_SIGN_IN);
                        await who();
                    }}
                >
                    Sign out
                </button>
                <button data-lab-action="refresh" type="button" onClick={() => void refresh()}>
                    Refresh passkeys
                </button>
            </section>

            <section>
                <h2>Your passkeys</h2>
                <PasskeyManager
                    surfaceId="lab-manager"
                    value={manager}
                    onChange={setManager}
                    onEnroll={async () => {
                        await registerPasskey(transport, { name: `Lab key ${enrolled + 1}` });
                        await refresh();
                        // Counted after the server's list is in, so a reader of
                        // data-lab-enrolled sees the list that includes it.
                        setEnrolled((n) => n + 1);
                    }}
                    onRevoke={async ({ id }) => {
                        await call('POST', `/lab/passkeys/${encodeURIComponent(id)}/revoke`);
                    }}
                />
            </section>

            <section>
                <h2>Sign in</h2>
                <PasskeySignIn
                    surfaceId="lab-sign-in"
                    value={signIn}
                    onChange={setSignIn}
                    onAuthenticate={async () => {
                        const result = await authenticateWithPasskey(transport);
                        setSignedIn((result.user as { email?: string } | null)?.email ?? 'unknown');
                        await who();
                    }}
                />
            </section>
        </main>
    );
}

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        <App />
    </StrictMode>,
);
