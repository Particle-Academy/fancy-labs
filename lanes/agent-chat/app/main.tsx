// The `agent-chat` benchmark's browser app: what a consumer builds with
// @particle-academy/fancy-chat-ui over @particle-academy/fancy-chat-js, wired
// the way the UI package's README wires it.
//
//   /?thread=t_<scenario>_<n>[&activity=timeline]   one chat thread
//   /?view=knowledge[&tamper=1]                      the knowledge explorer
//
// The driver (lanes/agent-chat/driver.mjs) drives it through the packages'
// own data-fancy-chat-* handles. `window.__lab` exposes what a test needs to
// SEE and nothing that bypasses the UI's own paths: every request the
// transport made, every event it delivered, and the hook's state. The actor is
// the `lab_actor` cookie the driver sets; this app never sends one.
import { StrictMode, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { AgentThread, createHttpTransport, useAgentThread, type ChatTransport } from '@particle-academy/fancy-chat-ui';
import { KnowledgeExplorer, type KnowledgeAdapter } from '@particle-academy/fancy-chat-ui/knowledge';
import type { AnswerDraft, Part } from '@particle-academy/fancy-chat-js';

type Lab = {
    requests: { method: string; url: string; status: number | null; at: number }[];
    delivered: number[];
    knowledge: { route: string; status: number; contractVersion: unknown; items: number }[];
    api: ReturnType<typeof useAgentThread> | null;
    send?: (text: string) => Promise<unknown>;
};
const lab: Lab = { requests: [], delivered: [], knowledge: [], api: null };
(window as unknown as { __lab: Lab }).__lab = lab;

const params = new URLSearchParams(location.search);
const UNKNOWN_VERSION = 'g282.9';

const recordingFetch: typeof fetch = async (input, init) => {
    const url = typeof input === 'string' ? input : input instanceof URL ? input.href : input.url;
    const entry = { method: (init?.method ?? 'GET').toUpperCase(), url, status: null as number | null, at: Date.now() };
    lab.requests.push(entry);
    const res = await fetch(input, { credentials: 'same-origin', ...init });
    entry.status = res.status;
    return res;
};

function useLabTransport(threadId: string): ChatTransport {
    return useMemo(() => {
        const inner = createHttpTransport({
            baseUrl: '/fancy-chat',
            threadId,
            fetch: recordingFetch,
            // One PHP worker serves the host: short polls, never a held request.
            mode: 'interval',
            interval: { activeMs: 250, emptyBackoff: 1, maxActiveMs: 400, graceMs: 6000, idleMs: 400, pauseWhenHidden: false },
        });
        return {
            ...inner,
            subscribe: (handlers) => inner.subscribe({ ...handlers, onEvents: (events) => {
                lab.delivered.push(...events.map((e) => e.seq));
                handlers.onEvents(events);
            } }),
            fetchAfter: async (after) => {
                const out = await inner.fetchAfter(after);
                lab.delivered.push(...out.events.map((e) => e.seq));
                return out;
            },
        };
    }, [threadId]);
}

function Thread({ threadId, activity }: { threadId: string; activity: 'rows' | 'timeline' }) {
    const transport = useLabTransport(threadId);
    const chat = useAgentThread({ transport });
    lab.api = chat;
    lab.send = (text: string) => chat.send({ parts: [{ id: 'p1', kind: 'text', format: 'plain', text } as Part] });
    const [follow, setFollow] = useState(true);
    const [drafts, setDrafts] = useState<Record<string, AnswerDraft>>({});

    return (
        <div data-lab-thread={threadId} data-lab-last-seq={chat.lastSeq} data-lab-active={chat.activeTurn ? chat.activeTurn.state : 'none'}>
            <AgentThread
                rows={chat.rows}
                state={chat.state}
                follow={follow}
                onFollowChange={setFollow}
                height={4000}
                activity={activity}
                onDecide={chat.decide}
                questionDrafts={drafts}
                onQuestionDraftChange={(id, draft) => setDrafts((d) => ({ ...d, [id]: draft }))}
                onAnswer={chat.answer}
                onRevertUndo={chat.revertUndo}
                chat={chat}
                // The host's resolver hands the ref back as given: only the UI's own
                // check stands between a foreign ref and an <img>.
                partViewProps={{ resolveRef: (part) => ({ src: String((part as { ref?: unknown }).ref ?? ''), href: String((part as { ref?: unknown }).ref ?? '') }) }}
            />
        </div>
    );
}

async function knowledgeGet(route: string, path: string, tamper: boolean): Promise<unknown> {
    const res = await recordingFetch('/fancy-chat/knowledge/' + path, { headers: { Accept: 'application/json' } });
    const body = (await res.json().catch(() => null)) as { contractVersion?: unknown; items?: unknown[] } | null;
    lab.knowledge.push({ route, status: res.status, contractVersion: body?.contractVersion, items: Array.isArray(body?.items) ? body!.items!.length : 0 });
    if (!res.ok) throw new Error(`HTTP ${res.status}`);
    // As if the server spoke a contract version this explorer does not know.
    return tamper && body ? { ...body, contractVersion: UNKNOWN_VERSION } : body;
}

function Knowledge({ tamper }: { tamper: boolean }) {
    const adapter = useMemo<KnowledgeAdapter>(() => ({
        search: (q, { limit }) => knowledgeGet('search', `search?q=${encodeURIComponent(q)}&limit=${limit}`, tamper),
        listSources: (cursor, limit) => knowledgeGet('sources', `sources?limit=${limit}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`, tamper),
        listChunks: (sourceId, cursor, limit) => knowledgeGet('chunks', `sources/${encodeURIComponent(sourceId)}/chunks?limit=${limit}${cursor ? `&cursor=${encodeURIComponent(cursor)}` : ''}`, tamper),
    }), [tamper]);
    return (
        <div data-lab-knowledge={tamper ? 'tampered' : 'plain'}>
            <KnowledgeExplorer adapter={adapter} />
        </div>
    );
}

function App() {
    if (params.get('view') === 'knowledge') return <Knowledge tamper={params.get('tamper') === '1'} />;
    const thread = params.get('thread');
    if (!thread) return <div data-lab-ready="">no thread</div>;
    return <Thread threadId={thread} activity={params.get('activity') === 'timeline' ? 'timeline' : 'rows'} />;
}

createRoot(document.getElementById('app')!).render(
    <StrictMode>
        <App />
    </StrictMode>,
);
