// The `sign` benchmark's browser app: what a consumer builds with
// @particle-academy/fancy-sign-ui, in front of the starter-kit host running
// particle-academy/fancy-sign. One bundle, five screens by hash:
//
//   #/admin            the org admin's per-page switch (OrgSigningSettings)
//   #/send             the sender's envelope (EnvelopeSetup), sent for real
//   #/sign/<token>     the signer's page (SignerCeremony), from the mailed link
//   #/record/<id>      the sender's record: EnvelopeTimeline + CompletionCertificate
//   #/verify           anyone's verifier (SignatureVerifier)
//
// The driver (lanes/sign/driver.mjs) drives it only through the package's own
// `data-fancy-sign-*` handles and the app's `data-lab-*` ones. Every request
// goes through the package's client: nothing here talks to the routes itself,
// except the lab's own sign-in.
import { StrictMode, useCallback, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    CompletionCertificate,
    EnvelopeSetup,
    EnvelopeTimeline,
    OrgSigningSettings,
    SignatureVerifier,
    SignerCeremony,
    createSignClient,
    initialEnvelopeSetupState,
    initialOrgSigningState,
    type Envelope,
    type EnvelopeSetupState,
    type OrgSigningState,
    type PerPageMark,
    type SignEvent,
} from '@particle-academy/fancy-sign-ui';
import '@particle-academy/fancy-sign-ui/styles.css';

const client = createSignClient({ baseUrl: '/fancy-sign' });

/** Long enough to lay out over two authored pages, so per-page marks show on more than one. */
const clauses = Array.from({ length: 14 }, (_, i) => ({
    type: 'paragraph',
    runs: [{ text: `Clause ${i + 1}. The supplier delivers the goods in the schedule on the dates agreed in writing, and the customer pays each invoice within thirty days of receiving it. Prices hold for sixty days from the date of this quote.` }],
}));

const QUOTE = {
    title: 'Quote Q-2026-118',
    blocks: [
        { type: 'heading', level: 1, runs: [{ text: 'Quote Q-2026-118' }] },
        { type: 'paragraph', runs: [{ text: 'Twelve widgets at 10.00 each, delivered in two batches. Total 120.00.' }] },
        ...clauses,
        { type: 'signatureField', id: 'accept-signature', signer: 'casey', label: 'Accepted by' },
        { type: 'dateSignedField', id: 'accept-date', signer: 'casey', label: 'Date' },
    ],
};

const SIGNER = { id: 'casey', name: 'Casey Customer', email: 'casey@example.test', order: 1 };

function route(): string[] {
    return window.location.hash.replace(/^#\/?/, '').split('/').filter(Boolean);
}

function useRoute(): string[] {
    const [r, setR] = useState(route());
    useEffect(() => {
        const on = () => setR(route());
        window.addEventListener('hashchange', on);
        return () => window.removeEventListener('hashchange', on);
    }, []);
    return r;
}

async function labSession(): Promise<void> {
    const res = await fetch('/lab/session', { credentials: 'same-origin', headers: { Accept: 'application/json' } });
    if (!res.ok) throw new Error(`lab session ${res.status}`);
}

function Admin({ onSaved }: { onSaved: (p: PerPageMark) => void }) {
    const [state, setState] = useState<OrgSigningState | null>(null);
    useEffect(() => {
        void client.getOrgSettings().then((s) => setState(initialOrgSigningState(s.per_page)));
    }, []);
    if (!state) return <p data-lab-loading="admin">Loading…</p>;
    return (
        <OrgSigningSettings
            surfaceId="lab-org"
            value={state}
            onChange={setState}
            canEdit
            onSave={async (perPage) => {
                const saved = await client.updateOrgSettings({ per_page: perPage });
                onSaved(saved.per_page);
            }}
        />
    );
}

function Send({ onSent }: { onSent: (e: Envelope) => void }) {
    const [org, setOrg] = useState<PerPageMark | null>(null);
    const [state, setState] = useState<EnvelopeSetupState>({ ...initialEnvelopeSetupState(), title: QUOTE.title, signers: [SIGNER] });
    useEffect(() => {
        void client.getOrgSettings().then((s) => setOrg(s.per_page));
    }, []);
    if (org === null) return <p data-lab-loading="send">Loading…</p>;
    return (
        <EnvelopeSetup
            surfaceId="lab-setup"
            value={state}
            onChange={setState}
            orgPerPage={org}
            onSend={async () => {
                const created = await client.createEnvelope({
                    title: state.title,
                    document: QUOTE,
                    signers: state.signers,
                    fields: [],
                    settings: state.settings,
                });
                onSent(await client.sendEnvelope(created.id));
            }}
        />
    );
}

function Sign({ token }: { token: string }) {
    const [bytes, setBytes] = useState(0);
    return (
        <div data-lab-document-bytes={bytes}>
            <SignerCeremony
                surfaceId="lab-ceremony"
                token={token}
                client={client}
                minDwellMs={400}
                pageViewIntervalMs={60_000}
                onDocument={(pdf) => setBytes(pdf.size)}
                // A real host renders each page from the bytes onDocument handed
                // over (pdf.js, say); the lab draws one tall block per page, which
                // is all the beacon needs to observe.
                renderPage={(n) => (
                    <div data-lab-page={n} style={{ height: '900px', border: '1px solid #ccc', padding: '1rem' }}>
                        Page {n}
                    </div>
                )}
            />
        </div>
    );
}

function Record({ id }: { id: string }) {
    const [envelope, setEnvelope] = useState<Envelope | null>(null);
    const [events, setEvents] = useState<SignEvent[]>([]);
    useEffect(() => {
        void Promise.all([client.getEnvelope(id), client.listEvents(id)]).then(([e, ev]) => {
            setEnvelope(e);
            setEvents(ev);
        });
    }, [id]);
    if (!envelope) return <p data-lab-loading="record">Loading…</p>;
    return (
        <div data-lab-record={envelope.status} data-lab-events={events.length}>
            <EnvelopeTimeline surfaceId="lab-timeline" events={events} actorNames={{ 'signer:casey': 'Casey Customer' }} />
            {envelope.completion ? <CompletionCertificate surfaceId="lab-certificate" completion={envelope.completion} events={events} title={envelope.title} /> : null}
        </div>
    );
}

function App() {
    const r = useRoute();
    const [envelope, setEnvelope] = useState<Envelope | null>(null);
    const [orgPerPage, setOrgPerPage] = useState<string>('');
    const [signedIn, setSignedIn] = useState(false);
    const signIn = useCallback(async () => {
        await labSession();
        setSignedIn(true);
    }, []);
    const screen = r[0] ?? 'home';
    const body = useMemo(() => {
        if (screen === 'sign' && r[1]) return <Sign token={r[1]} />;
        if (screen === 'verify') return <SignatureVerifier surfaceId="lab-verifier" client={client} />;
        if (!signedIn) return null;
        if (screen === 'admin') return <Admin onSaved={setOrgPerPage} />;
        if (screen === 'send') return <Send onSent={setEnvelope} />;
        if (screen === 'record' && r[1]) return <Record id={r[1]} />;
        return null;
    }, [screen, r, signedIn]);

    return (
        <main
            data-lab-app="sign"
            data-lab-screen={screen}
            data-lab-signed-in={String(signedIn)}
            data-lab-envelope={envelope?.id ?? ''}
            data-lab-envelope-status={envelope?.status ?? ''}
            data-lab-org-per-page={orgPerPage}
        >
            <h1>Fancy Sign lab</h1>
            {screen !== 'sign' && screen !== 'verify' ? (
                <button data-lab-action="session" type="button" onClick={() => void signIn()}>
                    Sign in as the sender
                </button>
            ) : null}
            {body}
        </main>
    );
}

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        <App />
    </StrictMode>,
);
