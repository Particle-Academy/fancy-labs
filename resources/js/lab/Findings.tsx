import { useEffect, useRef, useState } from 'react';
import { Badge, Button, CHAT_CONTENT_POLICY, ContentRenderer, Textarea } from '@particle-academy/react-fancy';
import { postJson, refusalOf } from './http';

/**
 * The 0L findings, rendered as documents rather than dumped as text.
 *
 * ## Why this is not a `<pre>`
 *
 * It was one, and the result was unreadable: frontmatter, evidence lists,
 * headings, an operator note and a dismissal all arrived as undifferentiated
 * monospace inside a scrolling box. A finding written to be re-read months later
 * was harder to read on the page than in the file it came from.
 *
 * `ContentRenderer` renders markdown with the shared chat prose policy: images
 * become visible links, and styling cannot escape the prose. The body is written
 * by a model, and a finding is exactly the place where a tool's output becomes
 * a page.
 *
 * ## THE FINDING AND THE RESPONSE ARE DIFFERENT VOICES
 *
 * The body is the agent's account. The notes and the dismissal are a person's
 * response to it. Rendered as one block they read as one voice, and a reader
 * cannot tell the machine's claim from the human's judgement of it — which is
 * precisely the distinction that annotating and dismissing exist to record.
 *
 * So they are split at the source and rendered as attributed blocks, each with
 * the time it was written. The file on disk is unchanged and still holds all of
 * it in order; this is a READING of that file, not a second copy of it.
 *
 * ## Why dismissal keeps the file
 *
 * A model decided the finding was interesting, and will sometimes be wrong. Left
 * alone those accumulate, and a channel full of noise stops being read exactly
 * when the next real finding arrives — so someone must be able to say "not this
 * one".
 *
 * Dismissed, never deleted, and never without a reason: deleting destroys the
 * evidence for a judgement that might itself be wrong, and lets the same finding
 * be re-filed next run with nothing to show it was considered. A dismissed 0L
 * answers "did anyone look at this?"; an absent one cannot.
 */

export type Learning = {
    id: string;
    title: string;
    severity: string;
    filedAt: string;
    observedAt: string | null;
    languages: string | null;
    dismissed: boolean;
    dismissedReason: string | null;
    annotated: boolean;
    file: string;
    /** The agent's account, with frontmatter and human sections removed. */
    content: string;
    notes: { at: string; text: string }[];
    dismissal: { at: string; text: string } | null;
    body: string;
};

/** `2026-08-27T01:43:30+00:00` → `27 Aug, 01:43`. */
function when(stamp: string | null): string {
    if (!stamp) return '';

    const d = new Date(stamp);
    if (Number.isNaN(d.getTime())) return stamp;

    return d.toLocaleString(undefined, {
        day: 'numeric',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
    });
}

const SEVERITY: Record<string, 'red' | 'amber' | 'zinc'> = {
    urgent: 'red',
    notable: 'amber',
    info: 'zinc',
};

/**
 * @param focus  a finding to open on arrival (`?finding=0L-0001`), as a lane's
 *               filed finding links here. Shown even if it was dismissed: a
 *               link that opened on nothing would read as a finding that does
 *               not exist.
 */
export function Findings({ learnings: initial, focus = null }: { learnings: Learning[]; focus?: string | null }) {
    const focused = focus !== null && initial.some((l) => l.id === focus) ? focus : null;
    const [learnings, setLearnings] = useState(initial);
    const [showDismissed, setShowDismissed] = useState(() => initial.some((l) => l.id === focused && l.dismissed));
    const [openId, setOpenId] = useState<string | null>(focused);
    const focusRef = useRef<HTMLElement>(null);

    useEffect(() => {
        focusRef.current?.scrollIntoView({ block: 'start' });
    }, []);
    const [draft, setDraft] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<string | null>(null);
    const [outcome, setOutcome] = useState<Record<string, { ok: boolean; message: string }>>({});

    const live = learnings.filter((l) => !l.dismissed);
    const dismissed = learnings.filter((l) => l.dismissed);
    const shown = showDismissed ? learnings : live;

    async function act(id: string, action: 'annotate' | 'dismiss' | 'restore' | 'review') {
        const text = (draft[id] ?? '').trim();

        // Refused here as well as on the server. An empty reason is the thing
        // this feature exists to prevent, and letting a click through only to
        // fail is worse than not offering it. A review note is optional.
        if ((action === 'annotate' || action === 'dismiss') && text === '') return;

        setBusy(id);
        const payload = action === 'annotate' || action === 'review' ? { note: text } : action === 'dismiss' ? { reason: text } : {};
        const answer = await postJson<{ learnings?: Learning[]; message?: string }>(`/lab/learnings/${id}/${action}`, payload);

        if (Array.isArray(answer.json.learnings)) setLearnings(answer.json.learnings);

        if (action === 'review') {
            // Three outcomes, reported as they came back: sent; marked but no
            // inbox configured; marked but the send failed. "Marked on disk but
            // not delivered" is the one a boolean would hide.
            setOutcome((o) => ({ ...o, [id]: { ok: answer.ok, message: refusalOf(answer, answer.ok ? 'Sent for review.' : 'The review request failed.') } }));
        } else if (!answer.ok) {
            setOutcome((o) => ({ ...o, [id]: { ok: false, message: refusalOf(answer, 'That was refused.') } }));
        } else {
            setOutcome((o) => {
                const next = { ...o };
                delete next[id];

                return next;
            });
        }

        if (answer.ok && action !== 'restore') setDraft((d) => ({ ...d, [id]: '' }));
        setBusy(null);
    }

    if (learnings.length === 0) {
        return (
            <p className="mt-3 text-xs text-zinc-500">
                No findings. They are filed only when a run teaches something that outlives it — which is why an
                empty list is a good sign rather than a missing feature.
            </p>
        );
    }

    return (
        <div className="mt-3">
            <div className="flex items-center gap-3 text-xs text-zinc-500">
                <span>
                    {live.length} open{dismissed.length > 0 ? `, ${dismissed.length} dismissed` : ''}
                </span>
                {dismissed.length > 0 && (
                    <button
                        type="button"
                        onClick={() => setShowDismissed((v) => !v)}
                        className="underline underline-offset-2"
                        id="toggle-dismissed"
                    >
                        {showDismissed ? 'hide dismissed' : 'show dismissed'}
                    </button>
                )}
            </div>

            <div className="mt-3 space-y-2">
                {shown.map((learning) => {
                    const isOpen = openId === learning.id;

                    return (
                        <article
                            key={learning.id}
                            ref={learning.id === focused ? focusRef : undefined}
                            id={`finding-${learning.id}`}
                            data-finding-id={learning.id}
                            className={`overflow-hidden rounded-lg border ${
                                learning.dismissed
                                    ? 'border-zinc-200 bg-zinc-50/60 dark:border-zinc-800 dark:bg-zinc-900/40'
                                    : 'border-zinc-200 dark:border-zinc-800'
                            }`}
                        >
                            <button
                                type="button"
                                onClick={() => setOpenId(isOpen ? null : learning.id)}
                                className="flex w-full flex-wrap items-center gap-2 px-3 py-2.5 text-left"
                                id={`open-${learning.id}`}
                            >
                                <span className="text-xs text-zinc-400">{isOpen ? '▾' : '▸'}</span>
                                <Badge
                                    color={learning.dismissed ? 'zinc' : (SEVERITY[learning.severity] ?? 'zinc')}
                                    variant="soft"
                                    className="font-mono text-[10px]"
                                >
                                    {learning.id}
                                </Badge>
                                <span
                                    className={`text-sm ${
                                        learning.dismissed ? 'text-zinc-500 line-through decoration-zinc-400' : ''
                                    }`}
                                >
                                    {learning.title}
                                </span>

                                <span className="ml-auto flex items-center gap-1.5">
                                    {learning.notes.length > 0 && (
                                        <Badge variant="outline" className="text-[10px]">
                                            {learning.notes.length} note{learning.notes.length > 1 ? 's' : ''}
                                        </Badge>
                                    )}
                                    {learning.dismissed && (
                                        <Badge variant="outline" className="text-[10px]">
                                            dismissed
                                        </Badge>
                                    )}
                                    <span className="text-[10px] text-zinc-400">{when(learning.filedAt)}</span>
                                </span>
                            </button>

                            {isOpen && (
                                <div className="border-t border-zinc-200 dark:border-zinc-800">
                                    {/* Metadata as chips rather than as frontmatter text.
                                        `observed` is separate from `filed` on purpose: when
                                        the agent LOOKED is not when it WROTE, and a finding
                                        meant to be re-read months later needs the first. */}
                                    <div className="flex flex-wrap gap-x-4 gap-y-1 border-b border-zinc-200 px-4 py-2 text-[11px] text-zinc-500 dark:border-zinc-800">
                                        <span>
                                            severity{' '}
                                            <strong className="text-zinc-700 dark:text-zinc-300">
                                                {learning.severity}
                                            </strong>
                                        </span>
                                        <span>observed {when(learning.observedAt) || '—'}</span>
                                        <span>filed {when(learning.filedAt)}</span>
                                        {learning.languages && <span>about {learning.languages}</span>}
                                        <span className="ml-auto font-mono text-zinc-400">{learning.file}</span>
                                    </div>

                                    {/* THE AGENT'S ACCOUNT, as a document. */}
                                    <div className="px-4 py-3">
                                        <ContentRenderer
                                            value={learning.content}
                                            format="markdown"
                                            sanitize={CHAT_CONTENT_POLICY}
                                            className="prose prose-sm max-w-none prose-zinc dark:prose-invert prose-headings:mb-1.5 prose-headings:mt-4 prose-headings:text-xs prose-headings:font-semibold prose-headings:uppercase prose-headings:tracking-wide prose-headings:text-zinc-500 prose-p:my-1.5 prose-li:my-0.5 prose-code:text-[11px]"
                                        />
                                    </div>

                                    {/* THE HUMAN'S RESPONSE — visually a different voice,
                                        because it is a different author making a different
                                        kind of claim. */}
                                    {(learning.notes.length > 0 || learning.dismissal) && (
                                        <div className="space-y-2.5 border-t border-zinc-200 bg-zinc-50/70 px-4 py-3 dark:border-zinc-800 dark:bg-zinc-900/50">
                                            {learning.notes.map((note, i) => (
                                                <Response
                                                    key={i}
                                                    label="Operator note"
                                                    at={note.at}
                                                    text={note.text}
                                                    tone="blue"
                                                />
                                            ))}
                                            {learning.dismissal && (
                                                <Response
                                                    label="Dismissed"
                                                    at={learning.dismissal.at}
                                                    text={learning.dismissal.text}
                                                    tone="amber"
                                                />
                                            )}
                                        </div>
                                    )}

                                    <div className="border-t border-zinc-200 px-4 py-3 dark:border-zinc-800">
                                        {outcome[learning.id] && (
                                            <p
                                                className={`mb-2 text-[11px] ${outcome[learning.id]!.ok ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`}
                                                data-testid={`finding-outcome-${learning.id}`}
                                            >
                                                {outcome[learning.id]!.message}
                                            </p>
                                        )}
                                        {learning.dismissed ? (
                                            <Button
                                                variant="ghost"
                                                onClick={() => act(learning.id, 'restore')}
                                                disabled={busy === learning.id}
                                                id={`restore-${learning.id}`}
                                            >
                                                Reopen — a judgement can be wrong both ways
                                            </Button>
                                        ) : (
                                            <>
                                                <Textarea
                                                    value={draft[learning.id] ?? ''}
                                                    onChange={(e) =>
                                                        setDraft((d) => ({
                                                            ...d,
                                                            [learning.id]: typeof e === 'string' ? e : e.target.value,
                                                        }))
                                                    }
                                                    rows={2}
                                                    placeholder="Your note, the reason this should be dismissed, or what a reviewer should look at…"
                                                    id={`note-${learning.id}`}
                                                />
                                                <div className="mt-2 flex flex-wrap items-center gap-2">
                                                    <Button
                                                        onClick={() => act(learning.id, 'annotate')}
                                                        disabled={
                                                            busy === learning.id || !(draft[learning.id] ?? '').trim()
                                                        }
                                                        id={`annotate-${learning.id}`}
                                                    >
                                                        Add note
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        onClick={() => act(learning.id, 'review')}
                                                        disabled={busy === learning.id}
                                                        id={`review-${learning.id}`}
                                                        data-action="review-finding"
                                                        title="Push this finding to a reviewing agent. The note is optional."
                                                    >
                                                        Send to review
                                                    </Button>
                                                    <Button
                                                        variant="ghost"
                                                        onClick={() => act(learning.id, 'dismiss')}
                                                        disabled={
                                                            busy === learning.id || !(draft[learning.id] ?? '').trim()
                                                        }
                                                        id={`dismiss-${learning.id}`}
                                                    >
                                                        Dismiss with this reason
                                                    </Button>
                                                    <span className="text-[11px] text-zinc-500">
                                                        Nothing is deleted — the reason is written into the file.
                                                    </span>
                                                </div>
                                            </>
                                        )}
                                    </div>
                                </div>
                            )}
                        </article>
                    );
                })}
            </div>
        </div>
    );
}

function Response({
    label,
    at,
    text,
    tone,
}: {
    label: string;
    at: string;
    text: string;
    tone: 'blue' | 'amber';
}) {
    const accent = tone === 'blue' ? 'border-l-blue-400' : 'border-l-amber-400';

    return (
        <div className={`border-l-2 ${accent} pl-3`}>
            <div className="flex items-baseline gap-2">
                <span className="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">{label}</span>
                <span className="text-[10px] text-zinc-400">{when(at)}</span>
            </div>
            <p className="mt-0.5 text-sm text-zinc-700 dark:text-zinc-300">{text}</p>
        </div>
    );
}
