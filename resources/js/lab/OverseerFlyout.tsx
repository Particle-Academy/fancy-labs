import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Avatar, Badge, Button, Callout, Drawer, type PromptAttachment, type PromptDraft } from '@particle-academy/react-fancy';
import type { Row, ToolEntry } from '@particle-academy/fancy-chat-js';
import { AgentComposer, AgentThread, ToolRow, createHttpTransport, useAgentThread, type SendOutcome } from '@particle-academy/fancy-chat-ui';
import { csrfToken, postJson, send as request } from './http';
import { budgetedTransport, messageParts, resolveOverseerRef } from './overseerChat';
import { backoff } from './pollBudget';
import { labInfo } from './types';

/**
 * The Overseer, reachable from ANYWHERE: a trigger and a flyout, not a page.
 *
 * ## It is the Fancy agent chat framework, dogfooded
 *
 * Owner, 2026-11-15: "the overseer agent should be using the fancy chat so we
 * have a real dogfooded test." The thread is fancy-chat-ui's `AgentThread`
 * over fancy-chat-js's projection, fed by fancy-chat-php's log at /lab/chat;
 * the composer is `AgentComposer`; an approval is an `ApprovalCard` and a
 * question a `QuestionForm`, both decided by the person only (the server takes
 * the actor from the lab, never from a request, and refuses a non-human one).
 *
 * What it kept from the chat it replaces, each now a contract row rather than
 * a hand-rolled post: the person's message at once (with the images attached),
 * each image's description, every thinking step, every tool call with its
 * arguments and (on demand) its full result, the reply as rendered markdown, a
 * cut-off turn said so, a crash named, the pending-tests link, and New.
 *
 * ## Polling is still budgeted
 *
 * Genie serves flabs through one php-cgi worker. The transport's own SSE and
 * long-poll both hold a request, so the lab polls it on its backoff budget,
 * only while a turn is in flight (`overseerChat.budgetedTransport`).
 */

/** A test in one of the labs, as the session payload carries it. */
export type LabTestSummary = {
    id: number;
    lab: 'documents' | 'flow';
    title: string;
    kind: string | null;
    status: string;
    revision: number;
    digest: string;
    url: string;
};

function readAsDataUrl(file: File): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(reader.error ?? new Error('The image could not be read.'));
        reader.readAsDataURL(file);
    });
}

/** The opener. Present on every lab page, so the Overseer is never somewhere you have to navigate to. */
function Trigger({ onClick, busy }: { onClick: () => void; busy: boolean }) {
    return (
        <button
            type="button"
            onClick={onClick}
            data-testid="overseer-trigger"
            className="fixed bottom-5 right-5 z-40 flex items-center gap-3 rounded-2xl border border-violet-500/60 bg-white/95 px-4 py-3 text-left shadow-lg backdrop-blur transition hover:border-violet-400 hover:shadow-xl dark:bg-zinc-950/95"
        >
            <Avatar fallback="O" size="md" status={busy ? 'busy' : 'online'} />
            <span className="leading-tight">
                <span className="block text-sm font-semibold text-zinc-900 dark:text-zinc-100">Overseer</span>
                <span className="block text-xs text-zinc-500">{busy ? 'Working…' : 'Sets up Flow and Documents tests'}</span>
            </span>
        </button>
    );
}

/** The empty state asks a QUESTION; each chip sends itself. */
function EmptyState({ onPick }: { onPick: (text: string) => void }) {
    const suggestions = ['Push the deck writer on visual craft', 'A flow that retries a failing call, then tells someone', 'What can our writers NOT express?'];

    return (
        <div className="mx-auto max-w-lg px-6 py-10 text-center" data-testid="overseer-empty">
            <div className="mb-5 flex justify-center">
                <Avatar fallback="O" size="xl" />
            </div>
            <h2 className="text-3xl font-bold text-zinc-900 dark:text-zinc-100">What should we learn?</h2>
            <p className="mt-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                Describe what you want tested, in the Documents lab or the Flow lab. I&rsquo;ll shape the brief, write both expectations before
                anything runs, and draft the test straight into its lab for you to review and approve there.
            </p>
            <div className="mt-5 flex flex-wrap justify-center gap-2">
                {suggestions.map((s) => (
                    <Button key={s} size="sm" variant="ghost" onClick={() => onPick(s)}>
                        {s}
                    </Button>
                ))}
            </div>
            <p className="mt-6 text-xs text-zinc-500">
                Paste, drop or attach an image of a document whose craft you want matched. The builders never see it &mdash; they get a
                description of it, which is posted here.
            </p>
        </div>
    );
}

/**
 * A tool row with its result on demand. AgentThread renders ToolRow without the
 * host's `renderOutput`, so the lab renders the row itself to reach it.
 */
function OverseerToolRow({ entry, threadId }: { entry: ToolEntry; threadId: string }) {
    const [output, setOutput] = useState<{ output: string; truncated: boolean; originalLength: number } | { error: string } | null>(null);
    const [open, setOpen] = useState(false);

    useEffect(() => {
        if (!open || output !== null || entry.outcome === null) return;
        void request<{ output: string; truncated: boolean; originalLength: number }>(
            'GET',
            `/lab/overseer/tool-output/${encodeURIComponent(threadId)}/${encodeURIComponent(entry.toolCallId)}`,
        ).then(({ ok, json }) => setOutput(ok ? json : { error: String(json.error ?? 'The result could not be loaded.') }));
    }, [open, output, entry.outcome, entry.toolCallId, threadId]);

    return (
        <ToolRow
            entry={entry}
            expanded={open}
            onExpandedChange={setOpen}
            renderOutput={() =>
                entry.outcome === null ? null : (
                    <div className="mt-2 text-xs" data-testid="overseer-tool-output">
                        <div className="mb-0.5 uppercase tracking-wide text-zinc-400">
                            Result
                            {output && 'truncated' in output && output.truncated
                                ? ` (first 4,000 of ${output.originalLength.toLocaleString()} characters)`
                                : ''}
                        </div>
                        <pre className="max-h-64 overflow-auto whitespace-pre-wrap rounded bg-zinc-50 p-2 font-mono text-[11px] dark:bg-zinc-900">
                            {output === null ? 'Loading…' : 'error' in output ? output.error : output.output}
                        </pre>
                    </div>
                )
            }
        />
    );
}

/** One thread's conversation. Remounted on a new thread, so nothing of the old one leaks. */
function OverseerConversation({ threadId, onSettled, onBusy }: { threadId: string; onSettled: () => void; onBusy: (busy: boolean) => void }) {
    const transport = useMemo(
        () =>
            budgetedTransport(
                createHttpTransport({
                    baseUrl: '/lab/chat',
                    threadId,
                    mode: 'poll',
                    headers: () => ({ 'X-CSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' }),
                }),
                backoff,
            ),
        [threadId],
    );
    const chat = useAgentThread({ transport });
    const [follow, setFollow] = useState(true);
    const [drafts, setDrafts] = useState<Record<string, PromptDraft>>({});
    const [outcome, setOutcome] = useState<SendOutcome | null>(null);
    const busy = chat.activeTurn !== null;
    const parked = chat.activeTurn?.state === 'awaiting-human';
    const wasBusy = useRef(false);

    // Poll only while a turn is in flight; tell the page when one settles, so
    // the pending-tests link reflects what was just drafted.
    useEffect(() => {
        transport.setActive(busy && !parked);
        onBusy(busy);
        if (wasBusy.current && !busy) onSettled();
        wasBusy.current = busy;
    }, [busy, parked, transport, onSettled, onBusy]);

    const sendMessage = useCallback(
        async (text: string, attachments: PromptAttachment[]): Promise<void | { ok: false; error?: string }> => {
            setOutcome(null);
            const images = attachments.filter((a) => (a.type ?? '').startsWith('image/') && a.file);
            const others = attachments.filter((a) => !images.includes(a));
            if (others.length > 0) {
                return { ok: false, error: `Only images can be attached; ${others.map((a) => a.name).join(', ')} is not an image.` };
            }
            if (text.trim() === '' && images.length === 0) return;

            let refs: string[] = [];
            if (images.length > 0) {
                let encoded: string[];
                try {
                    encoded = await Promise.all(images.map((a) => readAsDataUrl(a.file as File)));
                } catch (e) {
                    return { ok: false, error: e instanceof Error ? e.message : String(e) };
                }
                const { ok, json } = await postJson('/lab/overseer/references', { images: encoded });
                if (!ok) return { ok: false, error: String(json.error ?? 'The images could not be attached.') };
                refs = (json.references as { ref: string }[]).map((r) => r.ref);
            }

            try {
                const result = await chat.send({ parts: messageParts(text, refs) as never });
                setOutcome(result.delivery === 'sent' ? null : { delivery: result.delivery });
                setFollow(true);
            } catch (e) {
                return { ok: false, error: e instanceof Error ? e.message : String(e) };
            }
        },
        [chat],
    );

    const empty = chat.rows.length === 0;

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="overseer-conversation" data-thread={threadId}>
            {empty ? (
                <div className="flex-1 overflow-auto">
                    <EmptyState onPick={(text) => void sendMessage(text, [])} />
                </div>
            ) : (
                <div className="min-h-0 flex-1" data-testid="overseer-transcript">
                    <AgentThread
                        rows={chat.rows}
                        state={chat.state}
                        follow={follow}
                        onFollowChange={setFollow}
                        onDecide={chat.decide}
                        onAnswer={chat.answer}
                        partViewProps={{ resolveRef: resolveOverseerRef as never }}
                        renderRow={(row: Row) => (row.kind === 'tool' ? <OverseerToolRow entry={row} threadId={threadId} /> : undefined)}
                        labels={{ composerPlaceholder: 'Tell the Overseer what you want to learn or test…' }}
                    />
                </div>
            )}

            {busy && (
                <div className="flex items-center gap-2 px-1 py-2 text-xs text-zinc-500" data-testid="overseer-working">
                    <Badge color={parked ? 'amber' : 'violet'} variant="soft" size="sm" dot>
                        {parked ? 'Waiting for you' : 'Working'}
                    </Badge>
                    {parked
                        ? 'The Overseer is waiting on a decision above.'
                        : 'Each step appears here as it finishes. A message sent now waits its turn.'}
                </div>
            )}

            <div className="pt-2">
                <AgentComposer
                    threadId={threadId}
                    drafts={drafts}
                    onDraftsChange={setDrafts}
                    onSend={({ text, attachments }) => sendMessage(text, attachments)}
                    outcome={outcome}
                    budgetTokens={12_000}
                    placeholder={busy ? 'The Overseer is working; this will wait its turn…' : 'Tell the Overseer what you want to learn or test…'}
                />
            </div>
        </div>
    );
}

export function OverseerFlyout() {
    const [open, setOpen] = useState(false);
    const [threadId, setThreadId] = useState<string | null>(null);
    const [tests, setTests] = useState<LabTestSummary[]>([]);
    const [loadError, setLoadError] = useState<string | null>(null);
    const [attempt, setAttempt] = useState(0);
    const [busy, setBusy] = useState(false);
    const loaded = useRef(false);

    const refreshSession = useCallback(async () => {
        const { ok, status, json } = await request<{ threadId: string; tests: LabTestSummary[] }>('GET', '/lab/overseer/session');
        if (!ok) throw new Error(String(json.error ?? `the server answered ${status}`));
        setThreadId(json.threadId);
        setTests(json.tests ?? []);
    }, []);

    // Loaded when the flyout FIRST opens: every lab page mounts this, and most visits never open it.
    useEffect(() => {
        if (!open || loaded.current) return;
        loaded.current = true;
        refreshSession()
            .then(() => setLoadError(null))
            .catch((e: unknown) => {
                // Named, and RETRYABLE. Never an empty thread.
                loaded.current = false;
                setLoadError(e instanceof Error ? e.message : String(e));
            });
    }, [open, attempt, refreshSession]);

    const onSettled = useCallback(() => void refreshSession().catch(() => {}), [refreshSession]);

    const startNewConversation = async () => {
        const { ok, json } = await postJson('/lab/overseer/new-conversation');
        if (!ok) {
            setLoadError(String(json.error ?? 'A new conversation could not be started.'));

            return;
        }
        setThreadId(String(json.threadId));
        if (Array.isArray(json.tests)) setTests(json.tests as LabTestSummary[]);
    };

    const pendingTests = tests.filter((t) => t.status === 'draft' || t.status === 'awaiting_approval');
    const pending = pendingTests.length;

    return (
        <>
            <Trigger onClick={() => setOpen(true)} busy={busy} />

            {/* `xl` is 32rem; widened to 44rem on a large screen so tool results
                and drafted briefs are legible. The drawer caps itself at 90vw. */}
            <Drawer open={open} onClose={() => setOpen(false)} side="right" size="xl" className="lg:w-[44rem]">
                <Drawer.Header>
                    <div className="flex items-center gap-3">
                        <Avatar fallback="O" size="md" status={busy ? 'busy' : 'online'} />
                        <div className="leading-tight">
                            <div className="font-semibold text-zinc-900 dark:text-zinc-100">Overseer</div>
                            <div className="text-xs text-zinc-500">Coordinator &middot; Flow + Documents labs &middot; durable memory</div>
                        </div>
                        {threadId !== null && (
                            <Button
                                size="sm"
                                variant="ghost"
                                onClick={() => void startNewConversation()}
                                data-testid="overseer-new-conversation"
                                title="Retires this thread and starts a fresh one. Nothing is deleted."
                            >
                                New
                            </Button>
                        )}
                    </div>
                </Drawer.Header>

                <Drawer.Body className="flex h-full min-h-0 flex-col">
                    {loadError !== null && (
                        <Callout color="red" title="The conversation could not be loaded">
                            {loadError}
                            <div className="mt-2">
                                <Button
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => {
                                        setLoadError(null);
                                        setAttempt((n) => n + 1);
                                    }}
                                >
                                    Try again
                                </Button>
                            </div>
                        </Callout>
                    )}

                    {pending > 0 && (
                        // The gate lives on each test's own page in its lab.
                        <a className="mb-2 block text-xs text-violet-600 underline" href={pendingTests[0]!.url} data-testid="overseer-pending">
                            {pending} {pending === 1 ? 'test is' : 'tests are'} waiting for your review in the {labInfo(pendingTests[0]!.lab).name} &rarr;
                        </a>
                    )}

                    {threadId !== null && <OverseerConversation key={threadId} threadId={threadId} onSettled={onSettled} onBusy={setBusy} />}
                </Drawer.Body>
            </Drawer>
        </>
    );
}
