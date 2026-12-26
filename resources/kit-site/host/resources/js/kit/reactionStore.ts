/**
 * The host's reaction state: ONE store per page, keyed by content id, read by
 * both the ContentReaction controls (the reader) and, when the lab mounts it,
 * the agent's bridge (copilot.ts). A host that keeps the human's state and the
 * agent's state in two places is a host where they disagree, so they share this.
 *
 * Counts are the aggregate as the reader sees it: the other readers' counts the
 * page was given (`base`), plus this reader's own reactions.
 */
import { useEffect, useSyncExternalStore } from 'react';

export type ReactionMode = 'multi' | 'single';

export interface ReactionContent {
    id: string;
    title: string;
    mode: ReactionMode;
    /** The other readers' counts, by key. */
    base: Record<string, number>;
    /** This reader's active keys. */
    value: string[];
}

const contents = new Map<string, ReactionContent>();
const listeners = new Set<() => void>();
const mounted = new Set<string>();
const mountListeners = new Set<(id: string, on: boolean) => void>();

const emit = () => {
    for (const l of listeners) l();
};

export const reactionStore = {
    get(id: string): ReactionContent | undefined {
        return contents.get(id);
    },
    /** Mounted contents, in mount order. */
    list(): ReactionContent[] {
        return [...mounted].map((id) => contents.get(id)).filter((c): c is ReactionContent => c !== undefined);
    },
    set(id: string, value: string[]): void {
        const current = contents.get(id);
        if (!current) throw new Error(`No reactions on "${id}".`);
        contents.set(id, { ...current, value: [...value] });
        emit();
    },
    /** The aggregate the reader sees: others plus mine. */
    counts(id: string): Record<string, number> {
        const c = contents.get(id);
        if (!c) return {};
        const out = { ...c.base };
        for (const key of c.value) out[key] = (out[key] ?? 0) + 1;
        return out;
    },
    subscribe(listener: () => void): () => void {
        listeners.add(listener);
        return () => listeners.delete(listener);
    },
    /** Told when a content mounts or unmounts; fires at once for the mounted ones. */
    onMount(listener: (id: string, on: boolean) => void): () => void {
        mountListeners.add(listener);
        for (const id of mounted) listener(id, true);
        return () => mountListeners.delete(listener);
    },
};

const EMPTY: string[] = [];

/** A content's active keys, registered with the store while the control is mounted. */
export function useReactionContent(init: Omit<ReactionContent, 'value'> & { value?: string[] }): string[] {
    if (!contents.has(init.id)) {
        contents.set(init.id, { ...init, value: init.value ?? [] });
    }
    useEffect(() => {
        mounted.add(init.id);
        for (const l of mountListeners) l(init.id, true);
        return () => {
            mounted.delete(init.id);
            for (const l of mountListeners) l(init.id, false);
        };
    }, [init.id]);

    return useSyncExternalStore(
        reactionStore.subscribe,
        () => contents.get(init.id)?.value ?? EMPTY,
        () => init.value ?? EMPTY,
    );
}
