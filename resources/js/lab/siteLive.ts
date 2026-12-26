import type { FontAsset, IconSet, ImageAsset, PageDoc, PageOp } from '@particle-academy/fancy-cms-ui';

export type SitePageEvent = {
    id: number; revision: string; kind: string; actor: string; op_count: number;
    delivery: string; attempts: number; failure_code: string | null; created_at: string;
};
export type SiteLiveSnapshot = {
    lane: { id: number; run_id: number; status: string };
    page: { doc: PageDoc; revision: string; finished: boolean; icons: IconSet; images?: Record<string, ImageAsset>; fonts?: Record<string, FontAsset>; font_error?: { code: 'font_unavailable' } | null } | null;
    events: SitePageEvent[];
    live_enabled: boolean;
};
export type SiteWriteResult = {
    kind: 'accepted' | 'conflict' | 'refused' | 'unknown' | 'busy';
    snapshot?: SiteLiveSnapshot;
    code?: string;
};

const record = (value: unknown): value is Record<string, unknown> => value !== null && typeof value === 'object' && !Array.isArray(value);

function snapshotOf(value: unknown, laneId: number): SiteLiveSnapshot | undefined {
    if (!record(value) || !record(value.lane) || value.lane.id !== laneId || !Number.isSafeInteger(value.lane.run_id)
        || typeof value.lane.status !== 'string' || typeof value.live_enabled !== 'boolean' || !Array.isArray(value.events) || value.events.length > 50) return;
    if (!value.events.every((e) => record(e) && Number.isSafeInteger(e.id) && typeof e.actor === 'string' && typeof e.kind === 'string'
        && typeof e.revision === 'string' && Number.isSafeInteger(e.op_count) && typeof e.created_at === 'string')) return;
    if (value.page !== null) {
        const page = value.page;
        if (!record(page) || typeof page.revision !== 'string' || typeof page.finished !== 'boolean' || !record(page.icons) || !record(page.doc)
            || typeof page.doc.id !== 'string' || !Number.isSafeInteger(page.doc.seq) || !record(page.doc.nodes)
            || !record(page.doc.meta) || !record(page.doc.theme) || !Array.isArray(page.doc.breakpoints)) return;
    }
    return value as SiteLiveSnapshot;
}

/** HTTP only; Fancy query owns the single authoritative document cache. Never retries writes. */
export class SiteLiveTransport {
    private saving = false;
    private readonly laneId: number;
    private readonly csrf: () => string;
    private readonly fetcher: typeof fetch;
    private readonly timeoutMs: number;

    constructor(laneId: number, csrf: () => string, fetcher: typeof fetch = globalThis.fetch, timeoutMs = 8000) {
        this.laneId = laneId; this.csrf = csrf; this.fetcher = fetcher; this.timeoutMs = timeoutMs;
    }

    async read(): Promise<SiteLiveSnapshot> {
        const { response, json } = await this.request('GET');
        const snapshot = snapshotOf(json, this.laneId);
        if (!response.ok || !snapshot) throw new Error(`The page could not be read (${response.status}).`);
        return snapshot;
    }

    async write(basedOn: string, op: PageOp): Promise<SiteWriteResult> {
        if (this.saving) return { kind: 'busy' };
        this.saving = true;
        try {
            const { response, json } = await this.request('POST', { basedOn, ops: [op] });
            const snapshot = snapshotOf(json, this.laneId);
            const code = record(json) && record(json.error) && typeof json.error.code === 'string' ? json.error.code : undefined;
            if (response.ok) return snapshot?.page ? { kind: 'accepted', snapshot } : { kind: 'unknown' };
            if (response.status === 409 && snapshot) return { kind: 'conflict', snapshot, code };
            // A 5xx can happen AFTER the server committed. Do not label it rejected.
            if (response.status >= 500) return { kind: 'unknown', code };
            return { kind: 'refused', snapshot, code: code ?? `http_${response.status}` };
        } catch {
            return { kind: 'unknown' };
        } finally {
            this.saving = false;
        }
    }

    private async request(method: 'GET' | 'POST', body?: unknown): Promise<{ response: Response; json: unknown }> {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), this.timeoutMs);
        try {
            const response = await this.fetcher.call(globalThis, `/lab/sites/${this.laneId}/live${method === 'POST' ? '/ops' : ''}`, {
                method, credentials: 'same-origin', redirect: 'error', cache: 'no-store', signal: controller.signal,
                headers: { Accept: 'application/json', ...(method === 'POST' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.csrf() } : {}) },
                body: method === 'POST' ? JSON.stringify(body) : undefined,
            });
            // Failed non-JSON writes still have unknown outcomes; never manufacture success.
            const json: unknown = await response.json().catch(() => null);
            return { response, json };
        } finally {
            clearTimeout(timer);
        }
    }
}

export function livePollDelay({ visible, pending, subscribed, active, failures }: {
    visible: boolean; pending: boolean; subscribed: boolean; active: boolean; failures: number;
}): number | false {
    if (!visible || pending) return false;
    return Math.min(60000, (subscribed ? 30000 : active ? 5000 : 15000) * 2 ** Math.min(4, Math.max(0, failures)));
}

/** Old history stays in the feed, but never impersonates activity happening now. */
export class SiteActivityCursor {
    private through: number | null = null;

    take(events: SitePageEvent[]): SitePageEvent[] {
        const before = this.through;
        this.through = Math.max(this.through ?? 0, ...events.map((event) => event.id));
        return before === null ? [] : events.filter((event) => event.id > before && event.actor === 'agent');
    }
}
