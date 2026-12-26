import { useEffect, useMemo, useRef, useState } from 'react';
import { flushSync } from 'react-dom';
import { Editor, type PageOp } from '@particle-academy/fancy-cms-ui';
import { AgentPanel, type AgentActivity } from '@particle-academy/agent-integrations';
import { emitActivity, useAgentActivityForScreen } from '@particle-academy/agent-integrations/presence';
import { useFancyQuery, useQueryClient } from '@particle-academy/fancy-query';
import { createSocketEcho, type SocketState } from '@particle-academy/fancy-query/socket';
import { Badge, Button, Callout, Card } from '@particle-academy/react-fancy';
import '@particle-academy/agent-integrations/styles.css';
import { SiteActivityCursor, SiteLiveTransport, livePollDelay, type SiteLiveSnapshot, type SiteWriteResult } from './siteLive';
import { checkSiteFontLoads, prepareSiteFonts } from './siteFonts';

const csrf = () => typeof document === 'undefined' ? '' : document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';

export function SiteLiveEditor({ laneId, initial, socketUrl }: { laneId: number; initial: SiteLiveSnapshot; socketUrl: string | null }) {
    const client = useQueryClient();
    const key = useMemo(() => ['sites', 'live', laneId], [laneId]);
    const transport = useMemo(() => new SiteLiveTransport(laneId, csrf), [laneId]);
    const cursor = useMemo(() => new SiteActivityCursor(), [laneId]);
    const screenId = `sites.${laneId}`;
    const { isAgentActive } = useAgentActivityForScreen(screenId);
    const [visible, setVisible] = useState(() => typeof document === 'undefined' || !document.hidden);
    const [pending, setPending] = useState(false);
    const saving = useRef(false);
    const [problem, setProblem] = useState<{ result: SiteWriteResult; op: PageOp } | null>(null);
    const [uncertain, setUncertain] = useState(false);
    const [subscribed, setSubscribed] = useState(false);
    const [socketState, setSocketState] = useState<SocketState>('idle');
    const [metrics, setMetrics] = useState({ reads: 0, failedReads: 0, accepted: 0, conflicts: 0, unknown: 0, notifications: 0, acknowledgements: 0, lastReadMs: 0, lastSaveMs: 0, lastSyncMs: null as number | null });
    const failures = useRef(0);
    const notification = useRef<{ id: number; at: number } | null>(null);
    const query = useFancyQuery<SiteLiveSnapshot>(key, async () => {
        const started = performance.now();
        setMetrics((m) => ({ ...m, reads: m.reads + 1 }));
        try {
            const fresh = await transport.read();
            failures.current = 0;
            const waiting = notification.current;
            const synced = waiting && fresh.events.some((event) => event.id >= waiting.id);
            if (synced) notification.current = null;
            setMetrics((m) => ({ ...m, lastReadMs: performance.now() - started,
                lastSyncMs: synced ? performance.now() - waiting.at : m.lastSyncMs }));
            return fresh;
        } catch (error) {
            failures.current++;
            setMetrics((m) => ({ ...m, failedReads: m.failedReads + 1 }));
            throw error;
        }
    }, {
        initialData: initial, staleTime: 5000, retry: false, enabled: visible && !pending,
        refetchOnWindowFocus: false,
        refetchInterval: (q) => livePollDelay({ visible, pending, subscribed, active: ['running', 'queued'].includes(q.state.data?.lane.status ?? ''), failures: failures.current }),
        refetchIntervalInBackground: false,
    });
    const data = query.data ?? initial;
    const imageResolver = useMemo(() => (handle: string) => data.page?.images?.[handle], [data.page?.images]);
    const fontState = useMemo(() => data.page ? prepareSiteFonts(data.page.doc, data.page.fonts ?? {}) : null, [data.page?.doc, data.page?.fonts]);
    const [failedFontRevision, setFailedFontRevision] = useState<string | null>(null);
    const fontUnavailable = Boolean(data.page?.font_error || fontState?.error || (data.page && failedFontRevision === data.page.revision));
    useEffect(() => {
        if (!data.page || !fontState || fontState.error || data.page.font_error || !fontState.required.length) return;
        let active = true;
        const revision = data.page.revision;
        const timer = setTimeout(() => { if (active) setFailedFontRevision(revision); }, 10000);
        void checkSiteFontLoads(fontState.required, document.fonts).then((loaded) => {
            clearTimeout(timer);
            if (active) setFailedFontRevision(loaded ? null : revision);
        });
        return () => { active = false; clearTimeout(timer); };
    }, [data.page?.revision, data.page?.font_error, fontState]);

    useEffect(() => {
        const changed = () => {
            setVisible(!document.hidden);
            if (!document.hidden) void client.invalidateQueries({ queryKey: key });
        };
        document.addEventListener('visibilitychange', changed);
        return () => document.removeEventListener('visibilitychange', changed);
    }, [client, key]);

    useEffect(() => {
        if (!visible || !socketUrl || !data.live_enabled) return;
        let alive = true;
        let echo: ReturnType<typeof createSocketEcho>;
        try { echo = createSocketEcho({ url: socketUrl, namespace: false,
            onState: (state) => { if (alive) { setSocketState(state); if (state !== 'connected') setSubscribed(false); } },
            onError: () => { if (alive) setSubscribed(false); },
            authorize: async ({ socketId, channelName }, signal) => {
                const response = await fetch(`/lab/sites/${laneId}/live/auth`, {
                    method: 'POST', credentials: 'same-origin', redirect: 'error', signal,
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf() },
                    body: JSON.stringify({ socket_id: socketId, channel_name: channelName }),
                });
                if (!response.ok) throw new Error('Channel authorization refused.');
                return response.json();
            },
        }); } catch {
            setSocketState('failed');
            setSubscribed(false);
            return;
        }
        echo.private(`sites.${laneId}`).subscribed(() => {
            if (!alive) return;
            setSubscribed(true);
            setMetrics((m) => ({ ...m, acknowledgements: m.acknowledgements + 1 }));
            void client.invalidateQueries({ queryKey: key });
        }).listen('.site.changed', (payload) => {
            if (!alive) return;
            const id = payload && typeof payload === 'object' && 'id' in payload ? payload.id : null;
            if (typeof id === 'number' && Number.isSafeInteger(id)) notification.current ??= { id, at: performance.now() };
            setMetrics((m) => ({ ...m, notifications: m.notifications + 1 }));
            void client.invalidateQueries({ queryKey: key });
        });
        return () => { alive = false; echo.leave(`private-sites.${laneId}`); echo.disconnect(); setSubscribed(false); };
    }, [client, key, laneId, socketUrl, data.live_enabled, visible]);

    useEffect(() => {
        for (const event of cursor.take(data.events)) emitActivity({
            agentId: `site-builder:${laneId}`, agentName: 'Website builder', source: 'agent',
            target: { kind: 'cms', screenId, label: `Website lane ${laneId}` }, action: `cms_${event.kind}`,
            timestamp: Date.now(), meta: { eventId: event.id, revision: event.revision, opCount: event.op_count },
        });
    }, [cursor, data.events, laneId, screenId]);

    const save = async (op: PageOp) => {
        if (saving.current || uncertain || !data.page) return;
        saving.current = true;
        // The package must observe pending before even a very fast rejection,
        // so it can retain a raw inspector draft and expose conflict controls.
        flushSync(() => setPending(true));
        setProblem(null);
        const started = performance.now();
        try {
            // Cancel older reads before the POST; they cannot replace its accepted state.
            await client.cancelQueries({ queryKey: key });
            const result = await transport.write(data.page.revision, op);
            if (result.snapshot) client.setQueryData(key, result.snapshot);
            if (result.kind !== 'accepted') setProblem({ result, op });
            setUncertain(result.kind === 'unknown');
            setMetrics((m) => ({ ...m, lastSaveMs: performance.now() - started,
                accepted: m.accepted + Number(result.kind === 'accepted'), conflicts: m.conflicts + Number(result.kind === 'conflict'),
                unknown: m.unknown + Number(result.kind === 'unknown') }));
        } catch {
            setProblem({ result: { kind: 'unknown' }, op });
            setUncertain(true);
            setMetrics((m) => ({ ...m, unknown: m.unknown + 1 }));
        } finally {
            saving.current = false;
            setPending(false);
        }
    };

    const refresh = async () => {
        if (fontUnavailable) {
            window.location.reload();
            return;
        }
        const result = await query.refetch();
        if (result.isSuccess) setUncertain(false);
    };
    const activity: AgentActivity[] = data.events.map((event) => ({
        id: String(event.id), at: Date.parse(`${event.created_at.replace(' ', 'T')}Z`), kind: 'info',
        source: event.actor === 'agent' ? 'Website builder' : event.actor === 'human' ? 'Human' : event.actor,
        text: event.kind === 'changed' ? `Accepted ${event.op_count} page ${event.op_count === 1 ? 'change' : 'changes'}.` : event.kind === 'finished' ? 'Review snapshot frozen. Live editing remains available.' : 'Page initialized.',
        detail: { revision: event.revision, delivery: event.delivery },
    }));

    return <div className="space-y-4" data-site-live={laneId}>
        <div className="flex flex-wrap items-center gap-3" aria-live="polite">
            <Badge color={subscribed ? 'green' : 'amber'} variant="soft">{subscribed ? 'Live updates' : visible ? 'Periodic refresh' : 'Paused while hidden'}</Badge>
            <Badge color={data.lane.status === 'running' ? 'violet' : 'zinc'} variant="soft">{data.lane.status === 'running' ? 'Builder running' : data.lane.status}</Badge>
            {isAgentActive && <span className="text-sm text-violet-600" data-builder-active>Builder just updated this page</span>}
            <span className="text-sm text-zinc-500">{pending ? 'Saving…' : uncertain ? 'Save outcome unknown' : 'Server state loaded'}</span>
            <Button size="sm" variant="ghost" onClick={() => void refresh()} disabled={pending || query.isFetching} data-action="site-refresh">{fontUnavailable ? 'Reload view' : 'Refresh state'}</Button>
        </div>
        {query.isError && <Callout color="amber">The page could not be refreshed. Your current view and drafts are retained. Refresh state to reconnect.</Callout>}
        {problem && <Callout color="amber">
            <p>{problem.result.kind === 'unknown' ? 'The save was not acknowledged. It may have reached the server. Refresh state before editing again.'
                : problem.result.kind === 'conflict' ? 'The page changed before your save. The current server state is shown; your proposal is retained below.'
                    : 'The server refused this edit. Your proposal is retained below.'}</p>
            <pre className="mt-2 max-h-40 overflow-auto whitespace-pre-wrap break-words text-xs" data-retained-site-op>{JSON.stringify(problem.op, null, 2)}</pre>
        </Callout>}
        {fontUnavailable ? <Callout color="red" role="alert" data-site-font-error>Required font unavailable. An operator must restore the pinned font assets before this page can be displayed. Reload the view after the repair.</Callout> : data.page ? <div className="overflow-x-auto" data-site-editor style={{ fontFamily: 'var(--cms-font-body, inherit)' }}>
            <div className="h-[70vh] min-h-[520px] min-w-[900px]">
                <Editor value={data.page.doc} icons={data.page.icons} imageResolver={imageResolver} fontResolver={fontState?.resolver} onOp={(op) => void save(op)} disabled={pending || uncertain || query.isError} />
            </div>
        </div> : <Card className="p-6"><p>The builder has not initialized this page yet. This view will follow the run when it does.</p></Card>}
        {data.page?.finished && <p className="text-sm text-zinc-500">Review uses its frozen snapshot. Your edits here change the live page.</p>}
        <div className="grid gap-4 lg:grid-cols-2">
            <AgentPanel agent={{ name: 'Page activity' }} activity={activity} busy={data.lane.status === 'running'} className="max-h-80 min-h-48" />
            <Card className="p-4 text-sm" data-site-live-metrics>
                <h2 className="mb-3 font-semibold">This session</h2>
                <dl className="grid grid-cols-2 gap-2">
                    <dt>Page reads</dt><dd>{metrics.reads}</dd>
                    <dt>Failed reads</dt><dd>{metrics.failedReads}</dd>
                    <dt>Accepted edits</dt><dd>{metrics.accepted}</dd>
                    <dt>Conflicting edits</dt><dd>{metrics.conflicts}</dd>
                    <dt>Unknown saves</dt><dd>{metrics.unknown}</dd>
                    <dt>Update notifications</dt><dd>{metrics.notifications}</dd>
                    <dt>Subscriptions / reconnects</dt><dd>{metrics.acknowledgements}</dd>
                    <dt>Last read</dt><dd>{Math.round(metrics.lastReadMs)} ms</dd>
                    <dt>Last save acknowledgement</dt><dd>{Math.round(metrics.lastSaveMs)} ms</dd>
                    <dt>Notification to fresh state</dt><dd>{metrics.lastSyncMs === null ? '—' : `${Math.round(metrics.lastSyncMs)} ms`}</dd>
                </dl>
                <p className="mt-3 text-xs text-zinc-500" data-socket-state={socketState}>Counters cover this open view. Activity shows the latest 50 server events.</p>
            </Card>
        </div>
    </div>;
}
