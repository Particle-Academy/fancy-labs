import { useEffect, useRef, useState } from 'react';
import { Link } from '@inertiajs/react';
import { Accordion, Badge, Button, Callout, Card, CHAT_CONTENT_POLICY, CodeView, ContentRenderer, Textarea, useAccordion } from '@particle-academy/react-fancy';
import { FlowCanvas } from '@particle-academy/fancy-flow';
import { DocumentEvidence } from './DocumentEvidence';
import { SiteEvidence } from './SiteEvidence';
import { KitRunEvidence } from './KitRunEvidence';
import { SiteReservationCharges } from './SiteReservationCharges';
import { candidateOf } from './candidate';
import { follow } from './follow';
import { toFlow, type WorkflowSchema } from './graph';
import { getJson, postJson, refusalOf, type Answer } from './http';
import { isControl } from './lanes';
import { backoff } from './pollBudget';
import { findingUrl, isSettled, semanticApplies, zeroLearningOutcome, type ZeroLearningResult } from './status';
import { ControlBadge, LaneStatusBadge, Verdict } from './Verdict';
import type { Activity, LabName, LaneReport, RunLane, TestSpec } from './types';

/**
 * One lane of a run: its steps as they happen, its two verdicts, and what it
 * produced.
 *
 * ## Polled by cursor, and only while there is news
 *
 * The steps come from `GET /lab/lanes/{id}/activity?after=<cursor>`, on the
 * poll budget. It keeps asking while the lane is running or a page came back
 * with steps in it, and stops once a settled lane has nothing more to say. A
 * queued lane is read once and then left alone: the run room re-opens the loop
 * when the lane's status changes, which is also what catches the last steps a
 * lane writes as it settles.
 *
 * Genie serves flabs through one php-cgi worker that exits after 500 requests,
 * so a lane waiting its turn in a long queue must not be asked for news every
 * five seconds.
 */

const isKitLane = (report: LaneReport | null): boolean => report?.kind === 'pdf-reader-python' || report?.kind === 'kit-site' || report?.kind === 'kit-copilot' || report?.kind === 'sidecar-auth' || report?.kind === 'passkeys' || report?.kind === 'cowork' || report?.kind === 'agent-chat' || report?.kind === 'cli' || report?.kind === 'fun-lab' || report?.kind === 'sign' || report?.kind === 'template' || report?.kind === 'pixel' || report?.kind === 'graph' || report?.kind === 'map' || report?.kind === 'screens' || report?.kind === 'http-guard' || report?.kind === 'git-adapter' || report?.kind === 'laravel-jobs' || report?.kind === 'laravel-host' || report?.kind === 'connector-forward' || report?.kind === 'inertia-server' || report?.kind === 'language-twins' || report?.kind === 'advisor';

type ActivityAnswer = Answer<{ lane: RunLane; activities: Activity[] }>;

export function LaneInspector({
    lane,
    lab,
    test,
    onLane,
}: {
    lane: RunLane;
    lab: LabName;
    test: Pick<TestSpec, 'structural' | 'semantic'>;
    /** A fresher copy of the lane arrived with its steps; the run room decides whether to keep it. */
    onLane: (lane: RunLane) => void;
}) {
    const [activities, setActivities] = useState<Activity[]>([]);
    const [lost, setLost] = useState<string | null>(null);
    const cursor = useRef(0);
    const feed = useRef<HTMLDivElement>(null);
    const report = useRef(onLane);
    report.current = onLane;

    useEffect(() => {
        let alive = true;
        const pace = backoff();

        follow<ActivityAnswer>({
            immediate: true,
            isCurrent: () => alive,
            schedule: (next) => pace.schedule(next),
            fetch: async () => {
                const answer = await getJson<{ lane: RunLane; activities: Activity[] }>(`/lab/lanes/${lane.id}/activity?after=${cursor.current}`);

                // Unreachable or a 5xx is a busy worker, not a lost lane: try again.
                if (answer.status === 0 || answer.status >= 500) throw new Error(`activity ${answer.status}`);

                return answer;
            },
            onData: (answer) => {
                if (!answer.ok) {
                    setLost(refusalOf(answer, 'This lane could not be read.'));

                    return true;
                }

                const { lane: fresh, activities: page } = answer.json;

                if (page.length > 0) {
                    // The cursor moves BEFORE the state update, so a loop that
                    // replaces this one asks from here and never repeats a step.
                    cursor.current = page[page.length - 1]!.id;
                    setActivities((prev) => [...prev, ...page]);
                    pace.reset();
                }

                report.current(fresh);

                return page.length === 0 && fresh.status !== 'running';
            },
        });

        return () => {
            alive = false;
        };
    }, [lane.id, lane.status]);

    useEffect(() => {
        feed.current?.scrollTo({ top: feed.current.scrollHeight });
    }, [activities.length]);

    const result: LaneReport = lane.report ?? {};
    const control = isControl(lane);
    const madeBy = packageOf(lane.stack);
    const candidate = candidateOf(lane.stack);
    const kindsUsed = Array.isArray(result.kinds_used) ? (result.kinds_used as unknown[]).map(String) : null;
    const learningId = typeof result.learning_id === 'string' && result.learning_id !== '' ? result.learning_id : null;

    // The graph the verdicts are ABOUT is the one the lane stored: what the
    // builder exported, or the reference a control ran. The last draft snapshot
    // from the activity is only a fallback — for a lane still building, or one
    // that never exported — and is labelled as such, because a draft is not
    // necessarily what was judged.
    const exported = result.exported !== null && typeof result.exported === 'object' ? (result.exported as WorkflowSchema) : null;
    const snapshot = [...activities].reverse().find((a) => a.kind === 'graph')?.detail?.schema as WorkflowSchema | undefined;
    const graph = exported ?? snapshot ?? null;
    const graphSource = exported ? (control ? 'reference' : 'exported') : snapshot ? 'snapshot' : null;
    const flow = graph ? toFlow(graph) : null;

    return (
        <Card data-testid="lane-inspector" data-lane-id={lane.id} id={`lane-inspector-${lane.id}`}>
            <div className="grid gap-4 p-4 lg:grid-cols-2">
                <div className="min-w-0">
                    <div className="mb-2 flex flex-wrap items-center gap-2">
                        <span className="text-xs text-zinc-400">#{lane.position}</span>
                        <span className="font-semibold">{lane.label}</span>
                        {control && <ControlBadge />}
                        {candidate && (
                            <Badge color="amber" variant="soft" data-testid="lane-candidate" data-commit={candidate.commit} title={candidate.label}>
                                candidate {candidate.short}
                            </Badge>
                        )}
                        <LaneStatusBadge status={lane.status} />
                    </div>
                    {madeBy && (
                        <div className="mb-2 font-mono text-[11px] text-zinc-500" data-testid="lane-package">
                            {lab === 'flow' ? 'ran on' : 'written by'} {madeBy}
                        </div>
                    )}
                    {candidate && (
                        <Callout color="amber" className="mb-2 text-xs" data-testid="lane-candidate-note">
                            Written by a pre-release {candidate.label}, installed with lab:install-candidate.
                        </Callout>
                    )}
                    {control && (
                        <p className="mb-2 text-xs text-zinc-500">
                            A control: no model built this. It is the reference, run through the same runtime and the same checker, so a
                            red model lane beside a green control is about the model and not the lab.
                        </p>
                    )}

                    {lost && <Callout color="red">{lost}</Callout>}

                    {lab === 'sites' && (
                        <div className="mb-3 flex flex-wrap gap-4 text-sm">
                            <Link href={`/sites/${lane.id}/live`} className="text-violet-600 hover:underline" data-action="open-live-site">Open the live page →</Link>
                            {lane.saved_site_url && (
                                <Link href={lane.saved_site_url} className="text-violet-600 hover:underline" data-action="open-saved-site" data-lane-id={lane.id}>
                                    View the saved site, as a visitor sees it →
                                </Link>
                            )}
                        </div>
                    )}

                    <div ref={feed} className="max-h-[32rem] overflow-auto rounded border bg-zinc-50 p-2 dark:bg-zinc-900/50" data-testid="lane-activity">
                        {activities.length === 0 && <div className="text-xs text-zinc-500">No steps yet.</div>}
                        <Accordion type="multiple">
                            {activities.map((a) => (
                                <ActivityRow key={a.id} activity={a} />
                            ))}
                        </Accordion>
                    </div>
                </div>

                <div className="min-w-0 space-y-3">
                    <div>
                        <Verdict which="structural" outcome={lane.structural} reasoning={lane.structural_reasoning} expected={test.structural} />
                        <Verdict
                            which="semantic"
                            outcome={lane.semantic}
                            reasoning={lane.semantic_reasoning}
                            expected={test.semantic}
                            applies={semanticApplies(lab, lane.builder)}
                        />
                    </div>

                    {lane.error && (
                        <Callout color="red">
                            <div className="font-semibold">The lane errored</div>
                            <div className="whitespace-pre-wrap text-sm">{lane.error}</div>
                        </Callout>
                    )}

                    {isSettled(lane.status) && <ReportToFancy laneId={lane.id} errored={Boolean(lane.error)} />}

                    {lab === 'documents' && lane.report && <DocumentEvidence report={lane.report} control={control ? lane.reference : null} laneId={lane.id} />}
                    {/* A kit lane (kit-site, kit-copilot) is judged by its checks, not a site
                        review: its evidence is the run directory it wrote. */}
                    {lab === 'sites' && isKitLane(lane.report) && <KitRunEvidence laneId={lane.id} settled={isSettled(lane.status)} />}
                    {lab === 'sites' && lane.report && !isKitLane(lane.report) && <SiteEvidence report={lane.report} control={control ? lane.reference : null} laneId={lane.id} />}
                    {lab === 'sites' && <SiteReservationCharges charges={lane.reservation_charges} />}

                    {lab === 'flow' && kindsUsed && (
                        <div>
                            <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">Kinds used</div>
                            <div className="flex flex-wrap gap-1" data-testid="lane-kinds-used">
                                {kindsUsed.length === 0 && <span className="text-xs text-zinc-500">none</span>}
                                {kindsUsed.map((kind) => (
                                    <Badge key={kind} variant="soft" className="font-mono text-[11px]">
                                        {kind}
                                    </Badge>
                                ))}
                            </div>
                        </div>
                    )}

                    {lab === 'flow' && learningId && <FiledFinding id={learningId} laneId={lane.id} />}

                    {lab === 'flow' && flow && flow.nodes.length > 0 && (
                        <div>
                            <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">
                                {graphSource === 'reference'
                                    ? 'The reference graph this control ran'
                                    : graphSource === 'exported'
                                      ? 'The graph the verdicts are about'
                                      : 'The builder’s last draft — not exported'}{' '}
                                ({flow.nodes.length} nodes · {flow.edges.length} edges)
                            </div>
                            <div className="rounded border" data-testid="lane-graph" data-graph-source={graphSource ?? undefined}>
                                <FlowCanvas nodes={flow.nodes} edges={flow.edges} height={300} showControls showMinimap={false} background zoomOnWheel={false} />
                            </div>
                        </div>
                    )}

                    {lane.stack && (
                        // The versions are what separate "the package regressed"
                        // from "the model got luckier", so they stay readable from
                        // the lane that produced the verdict.
                        <Accordion>
                            <Accordion.Item value="stack">
                                <Accordion.Trigger className="py-2 text-xs uppercase tracking-wide text-zinc-500">The stack it ran against</Accordion.Trigger>
                                <Accordion.Content>
                                    <CodeView value={JSON.stringify(lane.stack, null, 2)} readOnly language="plaintext" minHeight={60} maxHeight={320} />
                                </Accordion.Content>
                            </Accordion.Item>
                        </Accordion>
                    )}
                </div>
            </div>
        </Card>
    );
}

/**
 * The 0L this lane filed, with the one action worth having on it.
 *
 * A finding you have to go and find is one you read later or not at all. Every
 * built flow lane files one, pass or fail, and the id comes back on the lane,
 * so the record appears where the lane is being read — with a link to it in the
 * Findings tab, addressed by the id `LearningStore` finds it by.
 */
function FiledFinding({ id, laneId }: { id: string; laneId: number }) {
    const [note, setNote] = useState('');
    const [sending, setSending] = useState(false);
    const [result, setResult] = useState<{ ok: boolean; message: string } | null>(null);

    const pushForReview = async () => {
        setSending(true);
        const answer = await postJson(`/lab/learnings/${encodeURIComponent(id)}/review`, { note });
        // Three outcomes, reported as they came back: sent; marked but no inbox
        // configured; marked but the send failed. The middle one looks like
        // success from outside, and a boolean would hide it.
        setResult({ ok: answer.ok, message: refusalOf(answer, answer.ok ? 'Sent for review.' : 'The review request failed.') });
        setSending(false);
    };

    return (
        <div className="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid="filed-finding" data-learning-id={id}>
            <div className="flex flex-wrap items-center gap-2">
                <Badge variant="soft" className="font-mono text-[10px]">
                    {id}
                </Badge>
                <span className="text-xs text-zinc-500">filed for this lane</span>
                <Button href={findingUrl(id)} as={Link} size="xs" variant="ghost" className="ml-auto" data-action="open-finding" data-learning-id={id} id={`open-finding-${laneId}`}>
                    Read it in Findings →
                </Button>
            </div>

            <Textarea
                id={`review-note-${laneId}`}
                label="What should the reviewer look at? (optional)"
                labelHidden
                value={note}
                onValueChange={setNote}
                rows={2}
                placeholder="What should the reviewer look at? (optional)"
                className="mt-2"
                disabled={sending}
            />

            <div className="mt-2 flex flex-wrap items-center gap-2">
                <Button size="sm" onClick={() => void pushForReview()} disabled={sending} data-action="review-finding" data-learning-id={id} id={`review-finding-${laneId}`}>
                    {sending ? 'Sending…' : 'Send to review'}
                </Button>
                {result && (
                    <span className={`text-[11px] ${result.ok ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`} data-testid="filed-finding-outcome">
                        {result.message}
                    </span>
                )}
            </div>
        </div>
    );
}

/**
 * Tell the fancy agent something about this lane is wrong: a [0L] issue on the
 * lab's repo, and a DM.
 *
 * A lane whose BUILD crashed is reported automatically; this is for everything
 * else a person can see and the lab cannot -- a verdict that reads wrong, a
 * document that looks broken, a step that should not have happened. The lane's
 * own record is attached server-side, so the note only has to say what is wrong.
 */
/**
 * One click files this lane as a [0L]. Nothing to type: the issue carries the
 * test, both verdicts, what was observed and the steps. Pressing it again on a
 * lane already filed links the existing issue instead of filing another.
 */
function ReportToFancy({ laneId, errored }: { laneId: number; errored: boolean }) {
    const [sending, setSending] = useState(false);
    const [result, setResult] = useState<{ ok: boolean; message: string; url: string | null } | null>(null);

    const report = async () => {
        setSending(true);
        const answer = await postJson<ZeroLearningResult>(`/lab/lanes/${laneId}/report`, {});
        setResult(zeroLearningOutcome(answer.status, answer.json));
        setSending(false);
    };

    return (
        <div className="flex flex-wrap items-center gap-2" data-testid="report-0l" data-lane-id={laneId}>
            <Button
                size="xs"
                variant="ghost"
                onClick={() => void report()}
                disabled={sending || result?.ok === true}
                data-action="report-0l"
                id={`report-0l-${laneId}`}
            >
                {sending ? 'Recording…' : 'Report as [0L]'}
            </Button>
            {result ? (
                <span className={`text-[11px] ${result.ok ? 'text-green-600 dark:text-green-400' : 'text-amber-600 dark:text-amber-400'}`} data-testid="report-0l-outcome">
                    {result.message}{' '}
                    {result.url && (
                        <a href={result.url} target="_blank" rel="noreferrer" className="underline">
                            Open the issue →
                        </a>
                    )}
                </span>
            ) : (
                <span className="text-[11px] text-zinc-500">
                    Files this lane&apos;s results as an issue and tells the fancy agent.
                    {errored && ' A crashed build was already reported on its own; see the steps.'}
                </span>
            )}
        </div>
    );
}
/**
 * The package that did the lane's work: the flow engine that ran the graph, or
 * the documents writer that wrote the file. A verdict is about that code.
 */
function packageOf(stack: Record<string, unknown> | null): string | null {
    const p = (stack?.engine ?? stack?.writer) as { name?: string; version?: string | null } | undefined;

    return p?.name ? `${p.name}${p.version ? ` ${p.version}` : ''}` : null;
}

const EXPANDABLE = ['tool_call', 'tool_result', 'thought'];

/** One step. Tool calls, results and thoughts open to show what they carried. */
function ActivityRow({ activity: a }: { activity: Activity }) {
    const tone = a.level === 'good' ? 'text-green-700 dark:text-green-400' : a.level === 'bad' ? 'text-red-600' : 'text-zinc-700 dark:text-zinc-300';
    const line = (
        <span className="flex min-w-0 flex-1 gap-2 text-left text-xs font-normal">
            <span className="w-16 shrink-0 font-mono text-zinc-400">{a.at?.slice(11, 19)}</span>
            <span className={`min-w-0 flex-1 ${tone}`}>{a.summary}</span>
        </span>
    );

    if (a.detail === null || !EXPANDABLE.includes(a.kind)) {
        return (
            <div className="flex py-0.5" data-activity-id={a.id} data-activity-kind={a.kind}>
                {line}
            </div>
        );
    }

    return (
        <Accordion.Item value={String(a.id)} className="border-b-0">
            <div data-activity-id={a.id} data-activity-kind={a.kind}>
                <Accordion.Trigger className="gap-2 py-0.5">{line}</Accordion.Trigger>
                <Accordion.Content className="pb-1">
                    <ActivityDetail activity={a} />
                </Accordion.Content>
            </div>
        </Accordion.Item>
    );
}

/**
 * A tool's arguments or result, readable. A result is logged as the text the
 * tool returned (often JSON, cut at 1200 bytes), so it is pretty-printed when it
 * parses and shown as it is when it does not — a cut-off JSON body is still
 * worth reading.
 */
function pretty(value: unknown): string {
    if (typeof value === 'string') {
        try {
            return JSON.stringify(JSON.parse(value), null, 2);
        } catch {
            return value;
        }
    }

    return JSON.stringify(value, null, 2) ?? '';
}

/** Rendered only while open: a long run has hundreds of steps, and most are never opened. */
function ActivityDetail({ activity: a }: { activity: Activity }) {
    const { openItems } = useAccordion();

    if (!openItems.includes(String(a.id)) || a.detail === null) return null;

    return (
        <div className="ml-16 mt-1">
            {a.kind === 'thought' ? (
                <ContentRenderer value={String(a.detail.text ?? '')} format="markdown" sanitize={CHAT_CONTENT_POLICY} className="text-xs" />
            ) : (
                <CodeView
                    value={pretty(a.kind === 'tool_call' ? a.detail.arguments : a.detail.result)}
                    readOnly
                    language="plaintext"
                    minHeight={40}
                    maxHeight={256}
                />
            )}
        </div>
    );
}
