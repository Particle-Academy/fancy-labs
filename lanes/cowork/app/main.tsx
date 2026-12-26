// The `cowork` benchmark's browser app: what a consumer builds with
// @particle-academy/agent-integrations (the co-work client) and
// @particle-academy/fancy-query/socket (the Reverb connection). Each headless
// peer opens it as `/?peer=<ref>&ws=<the WebSockets service url>`.
//
// The page is plain on purpose: uncontrolled inputs addressed by stable
// `data-co-handle`s, so what the package's adapter writes and what the person
// types are both visible in the DOM. The driver (lanes/cowork/driver.mjs)
// types and clicks with REAL (trusted) browser input, and reads facts through
// `window.lab`. Nothing here decides a verdict.
import { StrictMode, useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import {
    CoworkPresence,
    bindCoworkDom,
    createCoworkSession,
    createServerTransport,
    useCoworkSession,
    type CoworkSession,
    type CoworkSnapshot,
} from '@particle-academy/agent-integrations';
import { setEditableText } from '@particle-academy/agent-integrations/dom-navigation';
import { createSocketEcho } from '@particle-academy/fancy-query/socket';

const params = new URLSearchParams(location.search);
const PEER = params.get('peer') ?? '';
const WS = params.get('ws') ?? '';
const FIELDS = ['name', 'email', 'pin', 'card'] as const;

function xsrf(): Record<string, string> {
    const cookie = document.cookie.split('; ').find((c) => c.startsWith('XSRF-TOKEN='));
    return cookie ? { 'X-XSRF-TOKEN': decodeURIComponent(cookie.slice('XSRF-TOKEN='.length)) } : {};
}

/** The host's fetch: its identity header, CSRF and cookies. The package adds only the body. */
const labFetch = (url: string, init: RequestInit = {}): Promise<Response> =>
    fetch(url, {
        ...init,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Lab-Peer': PEER, ...xsrf(), ...(init.headers as Record<string, string> | undefined) },
    });

async function call(method: 'GET' | 'POST', path: string, body?: unknown): Promise<{ status: number; body: any }> {
    const res = await labFetch(path, { method, ...(body === undefined ? {} : { body: JSON.stringify(body) }) });
    let parsed: any = null;
    try {
        parsed = await res.json();
    } catch {
        parsed = null;
    }
    return { status: res.status, body: parsed };
}

const globMatch = (glob: string, value: string) =>
    new RegExp('^' + glob.split('*').map((part) => part.replace(/[.+?^${}()|[\]\\]/g, '\\$&')).join('.*') + '$').test(value);

let session: CoworkSession | null = null;
let echo: ReturnType<typeof createSocketEcho> | null = null;
const listeners = new Set<() => void>();
const notify = () => listeners.forEach((l) => l());
let route = '/';
const counters = { clicks: 0, moves: 0 };

function field(handle: string): HTMLInputElement | null {
    return document.querySelector(`[data-co-handle="${handle}"]`);
}

function navigate(path: string) {
    route = path;
    history.replaceState(null, '', `${path}${location.search}`);
    notify();
}

/** The adapter the package applies peers' intents through. Its writes dispatch untrusted events. */
const adapter = {
    getLocation: () => ({ url: route, title: document.title }),
    describe: () => ({ url: route, title: document.title, actions: FIELDS.map((h) => ({ handle: h, role: 'textbox', label: h })) }),
    visit: (url: string) => navigate(new URL(url, location.origin).pathname),
    scrollTo: () => undefined,
    scrollBy: () => undefined,
    setField: (handle: string, value: unknown) => {
        const el = field(handle);
        if (!el) return { ok: false, error: 'no such field' };
        // A contenteditable editing host has no `value`: assigning one only adds an
        // expando the page never shows. Write its text the way the package's DOM agent does.
        if ((el as HTMLElement).isContentEditable) {
            setEditableText(el as HTMLElement, value);
            return { ok: true };
        }
        el.value = String(value ?? '');
        el.dispatchEvent(new Event('input', { bubbles: true }));
        return { ok: true };
    },
    click: (handle: string) => {
        const el = document.querySelector<HTMLElement>(`[data-co-handle="${handle}"]`);
        el?.click();
        return { ok: el !== null };
    },
    submit: () => ({ ok: true }),
};

const lab = {
    peer: PEER,
    health: () => call('GET', '/lab/health'),
    start: () => call('POST', '/cowork/sessions', { mode: 'start', route }),
    join: (id: string) => call('POST', `/cowork/sessions/${id}/join`, {}),
    consent: (id: string) => call('POST', `/cowork/sessions/${id}/consent`, {}),
    followVia: (id: string, target: string | null) => call('POST', `/cowork/sessions/${id}/follow`, { target }),
    /** A request straight to the server, skipping the client engine: the server's own verdict. */
    raw: (path: string, body: unknown) => call('POST', path, body),
    channelAuth: (socketId: string, channel: string) => call('POST', '/cowork/auth', { socket_id: socketId, channel_name: channel }),

    /** Join the session's presence channel and start the co-work session. Resolves once presence answered. */
    connect(id: string, scenario: { config: unknown; grants: Record<string, string[]>; starter: string; presenceRouting?: 'server' | 'direct' }): Promise<number> {
        echo = createSocketEcho({
            url: WS,
            namespace: false,
            authorize: async ({ socketId, channelName }) => {
                const answer = await lab.channelAuth(socketId, channelName);
                if (answer.status !== 200) throw new Error(`channel auth ${answer.status} ${answer.body?.reason ?? ''}`);
                return answer.body;
            },
        });
        const channel = echo.join(`cowork.session.${id}`);
        const grants = scenario.grants;
        let resolveHere!: (n: number) => void;
        const here = new Promise<number>((r) => { resolveHere = r; });
        channel.here((members: unknown[]) => resolveHere(members.length));
        session = createCoworkSession({
            sessionId: id,
            self: { ref: PEER, label: PEER.toUpperCase() },
            transport: createServerTransport({ sessionId: id, fetch: labFetch, channel: channel as never, self: PEER }),
            adapter: adapter as never,
            config: scenario.config as never,
            starter: scenario.starter,
            // Explicit, not `auto`. `server` (the default): cursors and field
            // activity go THROUGH THE SERVER as presence intents, stamped with the
            // sender it identified, because Genie's Sockudo does not stamp a
            // whisper's sender. `direct` on fancy-sockets, which does.
            presenceRouting: scenario.presenceRouting === 'direct' ? 'direct' : 'server',
            authorize: (ref: string, ability: string) => (grants[ref] ?? []).some((g) => globMatch(g, ability)),
        });
        session.subscribe(notify);
        notify();
        // 100 s, not 10: Genie's shared WebSockets service refuses connections past about 20 a
        // minute, and fancy-query retries after 1, 2, 5, 10 and then every 30 s, so a refused
        // page got in after 78 s (measured 2026-11-24; see driver.mjs onChannel).
        return Promise.race([here, new Promise<number>((_, reject) => setTimeout(() => reject(new Error('presence never answered within 100 s: the WebSockets service refused the connection')), 100_000))]);
    },
    send: (intent: unknown, options?: { view?: string; to?: string[] }) => session!.sendIntent(intent as never, options),
    grant: (ref: string) => session!.grant(ref),
    follow: (ref: string) => session!.follow(ref),
    unfollow: () => session!.unfollow(),
    snapshot: (): CoworkSnapshot | null => (session ? session.getSnapshot() : null),
    state: () => ({
        route,
        values: Object.fromEntries(FIELDS.map((h) => [h, field(h)?.value ?? null])),
        clicks: counters.clicks,
        moves: counters.moves,
        blocked: document.documentElement.getAttribute('data-cowork-blocked'),
        indicator: document.querySelector('[data-cowork-indicator]') !== null,
        peers: session ? session.getSnapshot().peers.map((p) => ({ ref: p.ref, route: p.view?.route ?? null, cursor: p.cursor, activeField: p.activeField })) : [],
    }),
};
(window as unknown as { lab: typeof lab }).lab = lab;

// The person's own actions, reported as intents. Only TRUSTED events: the
// adapter's writes for a peer dispatch untrusted ones, which must not echo.
document.addEventListener('input', (event) => {
    const el = event.target as HTMLInputElement;
    const handle = el?.getAttribute?.('data-co-handle');
    if (!event.isTrusted || !handle || !session) return;
    void session.reportField(handle, el.value);
});
document.addEventListener('pointermove', (event) => {
    if (!event.isTrusted) return;
    counters.moves += 1;
    session?.moveCursor({ x: Math.round(event.pageX), y: Math.round(event.pageY) });
});

function App() {
    const [, setTick] = useState(0);
    useEffect(() => {
        const l = () => setTick((n) => n + 1);
        listeners.add(l);
        return () => { listeners.delete(l); };
    }, []);
    const snapshot = session?.getSnapshot() ?? null;
    return (
        <main>
            <p data-lab-route={route}>{route}</p>
            <nav>
                {['/a', '/b', '/orders', '/elsewhere'].map((path) => (
                    <button
                        key={path}
                        type="button"
                        data-lab-nav={path}
                        onClick={(event) => {
                            if (!event.isTrusted) return;
                            navigate(path);
                            void session?.reportVisit(path);
                        }}
                    >
                        {path}
                    </button>
                ))}
            </nav>
            <input data-co-handle="name" aria-label="name" />
            <input data-co-handle="email" aria-label="email" />
            <input data-co-handle="pin" type="password" aria-label="pin" />
            <input data-co-handle="card" autoComplete="cc-number" aria-label="card" />
            <button type="button" data-lab-click="" onClick={() => { counters.clicks += 1; notify(); }}>
                Click
            </button>
            <span data-lab-clicks={counters.clicks} />
            {snapshot ? <CoworkPresence session={snapshot} /> : null}
        </main>
    );
}

// ---------------------------------------------------------------------------
// mirrored's page (`?mode=mirrored`), built the way that consumer builds it:
// - the presence channel is joined on lab.mirrored.open(id) and the transport only
//   attaches on lab.mirrored.attach(), later: an EARLY-JOINED channel;
// - useCoworkSession with self, config (ranked, scope session, a rank FUNCTION),
//   authorize and sharedFields as INLINE objects, rebuilt every render, and a
//   ticker that re-renders every 250 ms;
// - presenceRouting server; bindCoworkDom bound once ready;
// - data-co-handle="composer" on a textarea, or a contenteditable (&field=editable).
// ---------------------------------------------------------------------------
const MIRRORED_FIELD = params.get('field') === 'editable' ? 'editable' : 'textarea';
const mirrored = {
    set: (_: { sessionId?: string; attached?: boolean; scenario?: MirroredScenario }) => {},
    starts: 0,
    renders: 0,
    // The presence channel and its socket, so the driver waits for a SUBSCRIBED channel
    // before it measures anything (a refused connect retries for seconds; see driver.mjs onChannel).
    channel: null as { status?: string } | null,
    socket: { state: 'idle', retries: 0 },
};
type MirroredScenario = { config: Record<string, unknown>; ranks: Record<string, number>; grants: Record<string, string[]>; starter: string; heartbeatMs?: number };

function MirroredApp() {
    const [sessionId, setSessionId] = useState<string | null>(null);
    const [attached, setAttached] = useState(false);
    const [scenario, setScenario] = useState<MirroredScenario | null>(null);
    const [, setTick] = useState(0);
    mirrored.set = (p) => {
        if (p.scenario !== undefined) setScenario(p.scenario);
        if (p.sessionId !== undefined) setSessionId(p.sessionId);
        if (p.attached !== undefined) setAttached(p.attached);
    };
    useEffect(() => { const t = setInterval(() => setTick((n) => n + 1), 250); return () => clearInterval(t); }, []);
    mirrored.renders += 1;

    // The channel first, on the session id alone: subscribed before any transport.
    const channel = useMemo(() => {
        if (!sessionId) return null;
        echo = createSocketEcho({
            url: WS,
            namespace: false,
            authorize: async ({ socketId, channelName }) => {
                const answer = await lab.channelAuth(socketId, channelName);
                if (answer.status !== 200) throw new Error(`channel auth ${answer.status} ${answer.body?.reason ?? ''}`);
                return answer.body;
            },
            // onState reports a CHANGE, so a run of refused connects is one `reconnecting`;
            // each refused handshake is its own socket_error.
            onState: (state) => { mirrored.socket.state = state; },
            onError: (failure) => { if (failure.code === 'socket_error') mirrored.socket.retries += 1; },
        });
        const joined = echo.join(`cowork.session.${sessionId}`);
        mirrored.channel = joined as unknown as { status?: string };
        return joined;
    }, [sessionId]);
    const transport = useMemo(
        () => (channel && attached && sessionId ? createServerTransport({ sessionId, fetch: labFetch, channel: channel as never, self: PEER }) : null),
        [channel, attached, sessionId],
    );

    const ranks = scenario?.ranks ?? {};
    const grants = scenario?.grants ?? {};
    // INLINE, rebuilt on every render, as the consumer passes them.
    const handle = useCoworkSession({
        sessionId: sessionId ?? '',
        self: { ref: PEER, label: PEER.toUpperCase() },
        transport,
        adapter: adapter as never,
        config: { ...(scenario?.config ?? {}), control: { mode: 'ranked', scope: 'session', rank: (ref: string) => ranks[ref] ?? 0, idleMs: 3000 } } as never,
        starter: scenario?.starter,
        authorize: (ref: string, ability: string) => (grants[ref] ?? []).some((g) => globMatch(g, ability)),
        sharedFields: ['composer'],
        presenceRouting: 'server',
        ...(scenario?.heartbeatMs ? { heartbeatMs: scenario.heartbeatMs } : {}),
    } as never);
    useEffect(() => { if (handle.ready) mirrored.starts += 1; }, [handle.ready]);
    useEffect(() => {
        if (!handle.ready) return;
        return bindCoworkDom(handle);
    }, [handle.ready]);
    (window as unknown as { mirroredHandle: unknown }).mirroredHandle = handle;

    return (
        <main>
            <p data-lab-route={location.pathname}>{location.pathname}</p>
            {MIRRORED_FIELD === 'editable'
                ? <div data-co-handle="composer" contentEditable suppressContentEditableWarning style={{ border: '1px solid #999', minHeight: 40 }} />
                : <textarea data-co-handle="composer" rows={3} cols={40} />}
            <button type="button" data-lab-elsewhere="">elsewhere</button>
            <CoworkPresence session={handle as never} />
        </main>
    );
}

(lab as unknown as { mirrored: unknown }).mirrored = {
    open: (id: string, scenario: MirroredScenario) => mirrored.set({ scenario, sessionId: id }),
    attach: () => mirrored.set({ attached: true }),
    follow: (ref: string) => (window as unknown as { mirroredHandle: { follow: (r: string) => unknown } }).mirroredHandle.follow(ref),
    sync: (id: string) => call('GET', `/cowork/sessions/${id}`),
    state: () => {
        const h = (window as unknown as { mirroredHandle?: { ready: boolean; blocked: unknown; peers: Array<{ ref: string; view?: { route?: string }; follows?: string | null; online?: boolean }> } }).mirroredHandle;
        const el = document.querySelector('[data-co-handle="composer"]') as HTMLTextAreaElement | HTMLElement | null;
        return {
            ready: !!h?.ready,
            subscribed: mirrored.channel?.status === 'subscribed',
            socket: { ...mirrored.socket },
            // What the person sees: the text of a contenteditable, never a `value` expando on it.
            composer: el ? (el.isContentEditable ? el.textContent : (el as HTMLTextAreaElement).value) : null,
            focused: document.activeElement === el,
            blocked: document.documentElement.getAttribute('data-cowork-blocked'),
            indicator: document.querySelector('[data-cowork-indicator]')?.textContent ?? null,
            peers: (h?.peers ?? []).map((p) => ({ ref: p.ref, route: p.view?.route ?? null, follows: p.follows ?? null, online: p.online ?? null })),
            starts: mirrored.starts,
            renders: mirrored.renders,
        };
    },
};

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        {params.get('mode') === 'mirrored' ? <MirroredApp /> : <App />}
    </StrictMode>,
);
