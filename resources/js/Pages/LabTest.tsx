import { useEffect, useState } from 'react';
import { Head, Link, router } from '@inertiajs/react';
import { Badge, Button, Callout, Card, CHAT_CONTENT_POLICY, CodeView, ContentRenderer, Input, Modal, Textarea } from '@particle-academy/react-fancy';
import { follow } from '@/lab/follow';
import { deleteJson, postJson, refusalOf, reloadProps } from '@/lab/http';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { LaneEditor } from '@/lab/LaneEditor';
import { backoff } from '@/lab/pollBudget';
import { RunsTable } from '@/lab/RunsTable';
import { RunHistory } from '@/lab/RunHistory';
import { statusLabel, TestStatus } from '@/lab/TestStatus';
import { labInfo, type ChainEntry, type LaneCatalog, type PageLane, type Reference, type Run, type RunHistory as History, type TestApproval, type TestSpec } from '@/lab/types';
import { PageIntro } from '@/components/PageIntro';

/**
 * One test's own page: the spec, the gate, and the lanes it runs through.
 *
 * ## A test is a brief
 *
 * Every test is the spec of a measurement — the brief handed to the builder and
 * the two expectations written BEFORE anything runs. The ones flabs ships with,
 * the ones a person drafts and the ones the Overseer drafts are the same thing
 * in the same store, and this page is the same for all of them.
 *
 * ## Why the gate is a page and the chat is not
 *
 * A chat confirmation approves a SENTENCE about a test. This page approves the
 * test: the frozen words, the digest a run is judged against and — for a
 * documents test — each reference image beside the description built from it.
 * Request approval and approve are a person's, here; the Overseer holds neither.
 *
 * ## Lanes are configured here, at any status
 *
 * Which runtime, and which builder — a model, or a control. Run one now, or
 * several as a queue. Editing never needs approval; running does.
 */

type Props = {
    test: TestSpec;
    digestIntact: boolean;
    canRun: boolean;
    approval: TestApproval | null;
    lanes: PageLane[];
    catalog: LaneCatalog;
    runs: Run[];
    runHistory: History;
    references: Reference[];
    chain: ChainEntry[];
};

export default function LabTest({ test, digestIntact, canRun, approval, lanes, catalog, runs, runHistory, references, chain }: Props) {
    const anyRunning = runs.some((run) => run.state === 'running');

    // While a run of this test is going, keep its row and each lane's last
    // result current. Background reloads on the poll budget, and only while
    // something is running: an idle test page asks for nothing.
    useEffect(() => {
        if (!anyRunning) return;

        let alive = true;
        const pace = backoff();

        follow<void>({
            isCurrent: () => alive,
            schedule: (next) => pace.schedule(next),
            fetch: () => reloadProps(['runs', 'lanes', 'runHistory'], { background: true }),
            onData: () => false,
        });

        return () => {
            alive = false;
        };
    }, [anyRunning]);

    return (
        <>
            <Head title={`flabs — ${test.title}`} />

            <LabChrome
                stats={
                    <>
                        <StickyStat label="status" value={statusLabel(test.status)} tone={test.status === 'approved' ? 'green' : 'zinc'} />
                        <StickyStat label="revision" value={String(test.revision)} />
                        <StickyStat label="lanes" value={String(lanes.length)} />
                        <StickyStat label="runs" value={String(runs.length)} />
                        {anyRunning && <StickyStat label="running now" value={String(runs.filter((run) => run.state === 'running').length)} tone="amber" />}
                        <StickyStat label="digest" value={test.digest.slice(0, 12)} tone={digestIntact ? 'zinc' : 'red'} />
                    </>
                }
            >
                <div className="space-y-4" data-testid="lab-test" data-test-id={test.id} data-status={test.status}>
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <Link href={labInfo(test.lab).href} className="text-xs text-zinc-500 hover:underline" data-action="back-to-lab">
                                ← {labInfo(test.lab).name}
                            </Link>
                            <h1 className="mt-1 text-2xl font-bold text-zinc-900 dark:text-zinc-100">{test.title}</h1>
                            <PageIntro className="mb-1 mt-1" />
                            <div className="flex flex-wrap items-center gap-1.5 text-xs text-zinc-500">
                                <span>{test.lab === 'documents' ? `${test.package ?? 'unknown writer'} · ${test.kind}` : test.lab === 'sites' ? 'fancy-cms page' : 'fancy-flow workflow'}</span>
                                <span>· {test.key}</span>
                                {test.slug && (
                                    <Badge color="zinc" variant="outline" className="font-mono text-[10px]">
                                        {test.slug}
                                    </Badge>
                                )}
                            </div>
                        </div>
                        <TestStatus test={test} />
                    </div>

                    {!digestIntact && (
                        <Callout color="red">
                            <div className="font-semibold">The words no longer match the digest</div>
                            This test was changed outside the gate. A verdict from it could not name the words it was judged against. Draft a
                            new revision instead of running it.
                        </Callout>
                    )}

                    <Gate test={test} approval={approval} />

                    <SpecCard test={test} />

                    {references.length > 0 && <ReferencesCard references={references} />}

                    <RunHistory history={runHistory} />
                    <LaneEditor test={test} lanes={lanes} catalog={catalog} canRun={canRun} digestIntact={digestIntact} hasRuns={runs.length > 0} />

                    <Card data-testid="test-runs">
                        <div className="p-4">
                            <div className="mb-2 text-xs uppercase tracking-wide text-zinc-500">Runs</div>
                            <RunsTable runs={runs} />
                        </div>
                    </Card>

                    {chain.length > 0 && (
                        <Card data-testid="revision-chain">
                            <div className="p-4">
                                <div className="text-xs uppercase tracking-wide text-zinc-500">Earlier revisions</div>
                                <ul className="mt-2 space-y-1 text-sm">
                                    {chain.map((c) => (
                                        <li key={c.id} className="flex flex-wrap items-baseline gap-2" data-revision={c.revision}>
                                            <span className="font-mono text-xs text-zinc-500">rev {c.revision}</span>
                                            <Link href={`/tests/${c.id}`} className="hover:underline">
                                                {c.title}
                                            </Link>
                                            <span className="font-mono text-xs text-zinc-400">{c.digest.slice(0, 12)}</span>
                                            <span className="text-xs text-zinc-400">{c.createdAt}</span>
                                        </li>
                                    ))}
                                </ul>
                            </div>
                        </Card>
                    )}

                    {test.status === 'approved' && <SupersedeTest test={test} />}
                    <DeleteTest test={test} runs={runs.length} revisions={chain.length} />
                </div>
            </LabChrome>
        </>
    );
}

/** draft → awaiting approval → approved, and the one step a person can take next. */
function Gate({ test, approval }: { test: TestSpec; approval: TestApproval | null }) {
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const step = async (path: 'request-approval' | 'approve') => {
        setBusy(true);
        setError(null);
        const answer = await postJson(`/lab/tests/${test.id}/${path}`);

        if (!answer.ok) {
            setError(refusalOf(answer, 'That step was refused.'));
            setBusy(false);

            return;
        }

        // The server is the only source for the status. Patching local state is
        // how a page ends up showing a step that did not happen.
        router.reload({ onFinish: () => setBusy(false) });
    };

    return (
        <Card data-testid="gate">
            <div className="flex flex-wrap items-center gap-3 p-4">
                <ol className="flex items-center gap-2 text-xs">
                    {(['draft', 'awaiting_approval', 'approved'] as const).map((s, i) => (
                        <li key={s} className="flex items-center gap-2">
                            {i > 0 && <span className="text-zinc-400">→</span>}
                            <span className={test.status === s ? 'font-semibold text-zinc-900 dark:text-zinc-100' : 'text-zinc-400'}>{statusLabel(s)}</span>
                        </li>
                    ))}
                </ol>

                <div className="ml-auto flex items-center gap-2">
                    {test.status === 'draft' && (
                        <Button size="sm" onClick={() => void step('request-approval')} disabled={busy} data-action="request-approval" data-testid="request-approval" id="request-approval">
                            Request approval
                        </Button>
                    )}
                    {test.status === 'awaiting_approval' && (
                        <Button size="sm" color="green" onClick={() => void step('approve')} disabled={busy} data-action="approve" data-testid="approve" id="approve">
                            Approve — it will be frozen
                        </Button>
                    )}
                    {test.status === 'approved' && <span className="text-sm text-green-700 dark:text-green-400">Approved and frozen. Its lanes can run.</span>}
                    {test.status === 'superseded' && !test.supersededBy && <span className="text-sm text-zinc-500">Superseded by a later revision; it cannot run.</span>}
                    {test.status === 'superseded' && test.supersededBy && (
                        <span className="text-sm text-zinc-500" data-testid="superseded-by" data-superseded-by={test.supersededBy.id}>
                            Superseded by{' '}
                            <Link href={`/tests/${test.supersededBy.id}`} className="font-medium underline" id="superseded-by-link">
                                #{test.supersededBy.id} {test.supersededBy.title}
                            </Link>
                            : {test.supersededBy.reason} ({test.supersededBy.actor}, {test.supersededBy.at}). It keeps its runs and no longer gates certification.
                        </span>
                    )}
                </div>
            </div>
            {approval && <Approver approval={approval} />}
            {error && (
                <div className="px-4 pb-4">
                    <Callout color="red">{error}</Callout>
                </div>
            )}
        </Card>
    );
}

/**
 * Who signed the test off. An approval from before approvers were recorded says
 * so, rather than implying nobody approved it.
 */
function Approver({ approval }: { approval: TestApproval }) {
    const who = approval.approvedBy
        ? (approval.approvedBy.name ?? approval.approvedBy.email ?? `deleted account #${approval.approvedBy.id}`)
        : null;

    // An agent approved this zero-paid test under the owner's ruling: say so, and which ruling.
    if (approval.agent) {
        const ruling = approval.agent.ruling;
        const short = ruling ? ruling.question.slice(0, 10) : null;
        return (
            <div className="flex flex-wrap items-center gap-2 px-4 pb-4 text-xs text-zinc-500" data-testid="approver" data-recorded="true" data-agent-approved="true">
                <Badge color="violet" size="sm">agent-approved</Badge>
                <span>
                    by agent{' '}
                    <span className="font-medium text-zinc-700 dark:text-zinc-300" data-testid="approver-name">
                        {approval.agent.name}
                    </span>
                    {short && (
                        <span title={`${ruling!.question} · answer ${ruling!.answer}: "${ruling!.text}" (${ruling!.at})`}>
                            {' '}under owner ruling {short}
                        </span>
                    )}
                </span>
                {approval.approvedAt && <span>· {approval.approvedAt}</span>}
            </div>
        );
    }

    return (
        <div className="px-4 pb-4 text-xs text-zinc-500" data-testid="approver" data-recorded={approval.recorded ? 'true' : 'false'}>
            Approved by{' '}
            {who ? (
                <span className="font-medium text-zinc-700 dark:text-zinc-300" data-testid="approver-name">
                    {who}
                </span>
            ) : (
                <span className="italic">not recorded</span>
            )}
            {approval.approvedAt && <span> · {approval.approvedAt}</span>}
        </div>
    );
}

/** The brief and both expectations — written before anything runs, and shown that way. */
function SpecCard({ test }: { test: TestSpec }) {
    const flow = test.lab === 'flow';
    const input = JSON.stringify(test.input ?? {}, null, 2);

    return (
        <Card data-testid="test-spec">
            <div className="space-y-3 p-4">
                <div>
                    <div className="text-xs uppercase tracking-wide text-zinc-500">The brief</div>
                    <p className="mt-1 whitespace-pre-wrap text-sm text-zinc-700 dark:text-zinc-300">{test.brief}</p>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid="expected-structural">
                        <div className="text-xs uppercase tracking-wide text-zinc-500">{flow ? 'Structural — the graph' : 'Structural — true of the file'}</div>
                        <p className="mt-1 text-sm text-zinc-700 dark:text-zinc-300">{test.structural}</p>
                    </div>
                    <div className="rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid="expected-semantic">
                        <div className="text-xs uppercase tracking-wide text-zinc-500">Semantic — what a person must see</div>
                        <p className="mt-1 text-sm text-zinc-700 dark:text-zinc-300">{test.semantic}</p>
                    </div>
                </div>

                {flow && (
                    <>
                        <div className="flex flex-wrap items-center gap-1" data-testid="required-kinds">
                            <span className="mr-1 text-xs uppercase tracking-wide text-zinc-500">Must use</span>
                            {test.mustUseKinds.length === 0 && <span className="text-xs text-zinc-500">no required kinds</span>}
                            {test.mustUseKinds.map((kind) => (
                                <Badge key={kind} variant="soft" className="font-mono text-[11px]">
                                    {kind}
                                </Badge>
                            ))}
                            {test.expectsPause ? (
                                <Badge color="blue" variant="soft" className="text-[10px]">
                                    pauses for a person
                                </Badge>
                            ) : (
                                <Badge color="zinc" variant="outline" className="text-[10px]">
                                    runs without pausing
                                </Badge>
                            )}
                            <Badge color={test.hasReferenceGraph ? 'violet' : 'zinc'} variant="outline" className="text-[10px]">
                                {test.hasReferenceGraph ? 'has a reference graph (control)' : 'no reference graph'}
                            </Badge>
                        </div>

                        <div>
                            <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">Input — what the graph is run with</div>
                            <CodeView value={input} readOnly language="plaintext" minHeight={40} maxHeight={240} />
                        </div>
                    </>
                )}

                <div className="font-mono text-[11px] text-zinc-400" title="A run is judged against exactly these words.">
                    sha256 {test.digest} · {test.createdAt}
                </div>
            </div>
        </Card>
    );
}

function ReferencesCard({ references }: { references: Reference[] }) {
    return (
        <Card data-testid="references">
            <div className="space-y-3 p-4">
                <div className="text-xs uppercase tracking-wide text-zinc-500">Reference images — the builders receive only the text beside each</div>
                {references.map((r) => (
                    <div key={r.id} className="flex flex-wrap gap-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid={`reference-${r.id}`}>
                        <img src={r.url} alt={`Reference ${r.id}`} className="h-32 w-32 shrink-0 rounded border object-cover" />
                        <div className="min-w-0 flex-1 text-sm">
                            {r.error !== null ? (
                                <Callout color="red">Could not describe it: {r.error}</Callout>
                            ) : (
                                <div className="max-h-64 overflow-auto">
                                    {/* The description is the Overseer's markdown. */}
                                    <ContentRenderer value={r.description ?? 'Not described yet.'} format="markdown" sanitize={CHAT_CONTENT_POLICY} />
                                </div>
                            )}
                        </div>
                    </div>
                ))}
            </div>
        </Card>
    );
}

/**
 * Deleting takes a confirmation in a dialog, never `window.confirm`: a native
 * dialog blocks the page and freezes any agent driving the browser.
 */
/**
 * The twin of `lab:supersede`: retire this approved test in favour of another
 * approved test that replaces it. Kept with its runs (a certificate's evidence),
 * it stops gating certification; the change is audited like an amendment.
 */
function SupersedeTest({ test }: { test: TestSpec }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [by, setBy] = useState('');
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);

    const supersede = async () => {
        setBusy(true);
        setError(null);
        const answer = await postJson(`/lab/tests/${test.id}/supersede`, { by: Number(by.replace(/^test-/, '')), reason });

        if (!answer.ok) {
            setError(refusalOf(answer, 'The test was not superseded.'));
            setBusy(false);

            return;
        }

        // The server is the only source for the status.
        router.reload({ onFinish: () => { setBusy(false); setOpen(false); } });
    };

    return (
        <div className="flex items-center gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-800">
            <Button size="sm" variant="ghost" onClick={() => setOpen(true)} data-action="supersede-test" data-testid="supersede" id="supersede-test">
                Supersede this test
            </Button>

            <Modal open={open} onClose={() => (busy ? undefined : setOpen(false))} size="md" data-testid="supersede-dialog">
                <Modal.Header>Supersede “{test.title}”?</Modal.Header>
                <Modal.Body>
                    <div className="space-y-3 text-sm">
                        <p>
                            It stops being approved, so it no longer gates certification. Its row and runs stay, so every certificate that cites them still reads. The change is audited.
                        </p>
                        <Input id="supersede-by" data-field="supersede-by" label="Replaced by (an approved test's id)" value={by} onValueChange={setBy} placeholder="86" />
                        <Textarea id="supersede-reason" data-field="supersede-reason" rows={2} value={reason} onChange={(e) => setReason(typeof e === 'string' ? e : e.target.value)} placeholder="Why, for the audit" />
                        {error && <Callout color="red">{error}</Callout>}
                    </div>
                </Modal.Body>
                <Modal.Footer>
                    <Button size="sm" variant="ghost" onClick={() => setOpen(false)} disabled={busy} id="supersede-cancel">
                        Cancel
                    </Button>
                    <Button size="sm" onClick={() => void supersede()} disabled={busy || by.trim() === '' || reason.trim() === ''} data-action="confirm-supersede" id="supersede-confirm">
                        Supersede
                    </Button>
                </Modal.Footer>
            </Modal>
        </div>
    );
}

function DeleteTest({ test, runs, revisions }: { test: TestSpec; runs: number; revisions: number }) {
    const [open, setOpen] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [done, setDone] = useState<string | null>(null);
    const [refusals, setRefusals] = useState<string[]>([]);

    const remove = async () => {
        setBusy(true);
        setError(null);
        setRefusals([]);
        const answer = await deleteJson<{ redirect?: string; revisions?: number; runs?: number; files?: number; refusals?: string[] }>(`/lab/tests/${test.id}`);

        if (!answer.ok) {
            setError(refusalOf(answer, 'The test could not be deleted.'));
            setRefusals(Array.isArray(answer.json.refusals) ? answer.json.refusals : []);
            setBusy(false);

            return;
        }

        const { json } = answer;
        setDone(`Deleted ${json.revisions ?? 0} revision(s), ${json.runs ?? 0} run(s) and ${json.files ?? 0} document(s).`);
        router.visit(typeof json.redirect === 'string' ? json.redirect : labInfo(test.lab).href);
    };

    return (
        <div className="flex items-center gap-2 border-t border-zinc-200 pt-3 dark:border-zinc-800">
            <Button size="sm" variant="ghost" color="red" onClick={() => setOpen(true)} data-action="delete-test" data-testid="delete" id="delete-test">
                Delete this test
            </Button>

            <Modal open={open} onClose={() => (busy ? undefined : setOpen(false))} size="md" data-testid="delete-dialog">
                <Modal.Header>Delete “{test.title}”?</Modal.Header>
                <Modal.Body>
                    <div className="space-y-2 text-sm">
                        <p>
                            This deletes the test{revisions > 0 ? `, its ${revisions} earlier ${revisions === 1 ? 'revision' : 'revisions'}` : ''}, its lanes, its{' '}
                            {runs} {runs === 1 ? 'run' : 'runs'} and every file those runs wrote (documents, captures, run directories, saved sites).
                        </p>
                        <p className="text-zinc-500">It cannot be undone. Each run gets an audit line under Records, Run deletions.</p>
                        {error && (
                            <Callout color="red" data-testid="delete-test-refused">
                                {error}
                                {refusals.length > 0 && (
                                    <ul className="mt-1 list-disc pl-5">
                                        {refusals.map((why) => (
                                            <li key={why}>{why}</li>
                                        ))}
                                    </ul>
                                )}
                            </Callout>
                        )}
                        {done && <Callout color="green">{done}</Callout>}
                    </div>
                </Modal.Body>
                <Modal.Footer>
                    <div className="flex justify-end gap-2">
                        <Button variant="ghost" onClick={() => setOpen(false)} disabled={busy} data-action="keep-test" id="keep-test">
                            Keep it
                        </Button>
                        <Button color="red" onClick={() => void remove()} disabled={busy} data-action="confirm-delete-test" data-testid="confirm-delete" id="confirm-delete-test">
                            {busy ? 'Deleting…' : 'Delete it all'}
                        </Button>
                    </div>
                </Modal.Footer>
            </Modal>
        </div>
    );
}
