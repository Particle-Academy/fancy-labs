import { useEffect, useRef, useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Badge, Button, Callout, Card, Progress, Table } from '@particle-academy/react-fancy';
import { follow } from '@/lab/follow';
import { getJson, postJson, refusalOf, type Answer } from '@/lab/http';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { LaneInspector } from '@/lab/LaneInspector';
import { RunDelete } from '@/lab/RunDelete';
import { isControl } from '@/lab/lanes';
import { backoff } from '@/lab/pollBudget';
import { canCancel, canCancelLane, critiqueAbHeadline, critiqueAbLabel, critiqueAbRows, critiqueLabel, laneFromUrl, motifReuseCounts, motifReuseLabel, mergeLanes, pickLane, runStateTone, semanticApplies, tally, withLane } from '@/lab/status';
import { ControlBadge, LaneStatusBadge, VerdictChips } from '@/lab/Verdict';
import { type Run, type RunLane, type TestSpec } from '@/lab/types';
import { PageIntro } from '@/components/PageIntro';

/**
 * The run room: one run of a test — a single lane, or a queue of lanes run one
 * after another — and an inspector for whichever lane you are reading.
 *
 * ## The queue is shown in the order it runs
 *
 * Position order, with each lane's status: queued, running, clean, failed,
 * unjudged, cancelled. A queue that has not reached a lane yet can be
 * cancelled; the lane already running finishes, because it is a model
 * conversation already paid for and a result nobody reads is worse than a wait.
 *
 * ## A lane is addressable
 *
 * `?lane=<id>` opens the inspector on that lane, and choosing a lane writes it
 * back to the address. A lane's latest result on the test page links here that
 * way, so "look at this one" is a link rather than an instruction.
 *
 * ## Polled, on a budget
 *
 * The run's lanes are polled while the run is running, backing off from 1s to
 * 5s and pausing in a hidden tab (`pollBudget`). Genie's single php-cgi worker
 * exits after 500 requests; a room polled every second would take the site down
 * during the run it is watching.
 */

type Props = {
    run: Run;
    test: TestSpec;
};

type RunAnswer = Answer<{ run: Run }>;

export default function LabRun({ run: initial, test }: Props) {
    const page = usePage();
    const [run, setRun] = useState<Run>(initial);
    const [cancelling, setCancelling] = useState(false);
    const [cancellingLane, setCancellingLane] = useState<number | null>(null);
    const [notice, setNotice] = useState<string | null>(null);
    const current = useRef(run);
    current.current = run;

    const selectedId = pickLane(run.lanes, laneFromUrl(page.url));
    const selected = run.lanes.find((lane) => lane.id === selectedId) ?? null;
    const counts = tally(run.lanes);
    const running = run.state === 'running';

    // The run's lanes, while it runs.
    useEffect(() => {
        if (run.state !== 'running') return;

        let alive = true;
        const pace = backoff();

        follow<RunAnswer>({
            isCurrent: () => alive,
            schedule: (next) => pace.schedule(next),
            fetch: async () => {
                const answer = await getJson<{ run: Run }>(`/lab/runs/${run.id}/lanes`);

                // A dropped poll or a busy worker is not a failed run.
                if (answer.status === 0 || answer.status >= 500) throw new Error(`lanes ${answer.status}`);

                return answer;
            },
            onData: (answer) => {
                if (!answer.ok) {
                    setNotice(refusalOf(answer, 'This run could not be read.'));

                    return true;
                }

                const next = answer.json.run;
                const before = current.current.lanes;
                const lanes = mergeLanes(before, next.lanes);

                if (lanes.some((lane) => before.find((b) => b.id === lane.id)?.status !== lane.status)) pace.reset();

                setRun({ ...next, lanes });

                return next.state !== 'running';
            },
        });

        return () => {
            alive = false;
        };
    }, [run.id, run.state]);

    const select = (laneId: number) => {
        router.replace({ url: `${run.url}?lane=${laneId}`, preserveState: true, preserveScroll: true });
    };

    const takeLane = (lane: RunLane) => setRun((prev) => ({ ...prev, lanes: withLane(prev.lanes, lane) }));

    const cancel = async () => {
        setCancelling(true);
        setNotice(null);
        const answer = await postJson<{ run: Run }>(`/lab/runs/${run.id}/cancel`);
        setCancelling(false);

        if (!answer.ok) {
            setNotice(refusalOf(answer, 'The run could not be cancelled.'));

            return;
        }

        setRun((prev) => ({ ...answer.json.run, lanes: mergeLanes(prev.lanes, answer.json.run.lanes) }));
    };

    const cancelLane = async (lane: RunLane) => {
        const reason = window.prompt(`Why cancel lane ${lane.id} (${lane.label})? This is recorded in the lane's activity.`);
        if (reason === null || reason.trim() === '') {
            return;
        }
        setCancellingLane(lane.id);
        setNotice(null);
        const answer = await postJson<{ run: Run }>(`/lab/lanes/${lane.id}/cancel`, { reason });
        setCancellingLane(null);

        if (!answer.ok) {
            setNotice(refusalOf(answer, 'The lane could not be cancelled.'));

            return;
        }

        setRun((prev) => ({ ...answer.json.run, lanes: mergeLanes(prev.lanes, answer.json.run.lanes) }));
    };

    const allClean = counts.total > 0 && counts.clean === counts.total;

    return (
        <>
            <Head title={`flabs — run #${run.id} — ${test.title}`} />

            <LabChrome
                stats={
                    <>
                        <StickyStat label={run.mode === 'queue' ? 'queue' : 'single lane'} value={String(counts.total)} />
                        <StickyStat label="finished" value={`${counts.settled}/${counts.total}`} />
                        <StickyStat label="clean" value={`${counts.clean}/${counts.total}`} tone={allClean ? 'green' : 'zinc'} />
                        {counts.failed > 0 && <StickyStat label="failed" value={String(counts.failed)} tone="red" />}
                        {counts.unjudged > 0 && <StickyStat label="unjudged" value={String(counts.unjudged)} tone="amber" />}
                        <StickyStat label="digest" value={run.digest.slice(0, 12)} />
                    </>
                }
                band={
                    <Progress
                        value={counts.total === 0 ? 0 : (counts.settled / counts.total) * 100}
                        color={allClean ? 'green' : 'violet'}
                        aria-label={`${counts.settled} of ${counts.total} lanes finished`}
                    />
                }
            >
                <div className="space-y-4" data-testid="run-room" data-run-id={run.id} data-run-state={run.state}>
                    {run.review_policy === 'checks' && (
                        <Callout color="amber" data-testid="run-review-policy">
                            Checks and captures only · zero paid. Structural results and screenshots are recorded; model scores remain unjudged.
                        </Callout>
                    )}
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <Link href={test.url} className="text-xs text-zinc-500 hover:underline" data-action="back-to-test">
                                ← {test.title}
                            </Link>
                            <h1 className="mt-1 flex flex-wrap items-center gap-2 text-2xl font-bold text-zinc-900 dark:text-zinc-100">
                                Run #{run.id}
                                <Badge color={runStateTone(run.state)} variant="soft" className="text-[11px] uppercase" data-run-state={run.state}>
                                    {run.state}
                                </Badge>
                            </h1>
                            <PageIntro className="mb-1 mt-1" />
                            <div className="text-xs text-zinc-500">
                                {run.mode === 'queue'
                                    ? `A queue of ${counts.total} ${counts.total === 1 ? 'lane' : 'lanes'}, run one after another.`
                                    : 'One lane.'}{' '}
                                {test.key} · started {run.started_at ?? '—'}
                                {run.finished_at ? ` · finished ${run.finished_at}` : ''}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                        {canCancel(run.lanes) && (
                            <Button
                                color="red"
                                variant="ghost"
                                onClick={() => void cancel()}
                                disabled={cancelling}
                                data-action="cancel-run"
                                id={`cancel-run-${run.id}`}
                                title="Every lane that has not started is cancelled. A lane already running finishes."
                            >
                                {cancelling ? 'Cancelling…' : `Cancel ${counts.queued} queued ${counts.queued === 1 ? 'lane' : 'lanes'}`}
                            </Button>
                        )}
                        <RunDelete runId={run.id} testUrl={test.url} />
                        </div>
                    </div>

                    {notice && <Callout color="red">{notice}</Callout>}

                    {run.guidance && (
                        <Callout color="violet">
                            <div className="font-semibold">A steered run</div>
                            <p className="text-sm">
                                The builders were given this steer as well as the brief, so its verdicts are a different measurement from an
                                unsteered run&rsquo;s:
                            </p>
                            <p className="mt-1 whitespace-pre-wrap text-sm italic" data-testid="run-guidance">
                                {run.guidance}
                            </p>
                        </Callout>
                    )}

                    {run.digest !== test.digest && (
                        <Callout color="amber">
                            This run was judged against digest <span className="font-mono">{run.digest.slice(0, 12)}</span>; the test now reads{' '}
                            <span className="font-mono">{test.digest.slice(0, 12)}</span>.
                        </Callout>
                    )}

                    {run.critique_ab && (
                        <Card data-testid="critique-ab" data-made-worse={run.critique_ab.made_worse} data-judged={run.critique_ab.judged_pairs}>
                            <div className="p-4">
                                <div className="mb-2 flex flex-wrap items-baseline gap-2">
                                    <div className="text-xs uppercase tracking-wide text-zinc-500">Design critique A/B</div>
                                    <Badge color={run.critique_ab.made_worse > 0 ? 'amber' : 'zinc'} variant="soft" data-testid="critique-ab-headline">
                                        {critiqueAbHeadline(run.critique_ab)}
                                    </Badge>
                                    <span className="text-xs text-zinc-500">
                                        {run.critique_ab.improved} improved, {run.critique_ab.unchanged} unchanged, {run.critique_ab.unjudged} revised but unjudged,{' '}
                                        <span data-testid="critique-ab-revision-failed">{run.critique_ab.revision_failed ?? 0} revision failed</span>;{' '}
                                        {run.critique_ab.revised} of {run.critique_ab.lanes} lanes revised. Same as <span className="font-mono">lab:critique-ab {run.id}</span>.
                                    </span>
                                </div>
                                <Table className="overflow-x-auto" data-testid="critique-ab-arms">
                                    <Table.Head>
                                        <Table.Row>
                                            <Table.Cell header>Revision got</Table.Cell>
                                            <Table.Cell header>Lanes</Table.Cell>
                                            <Table.Cell header>Revised</Table.Cell>
                                            <Table.Cell header>Judged</Table.Cell>
                                            <Table.Cell header>Made worse</Table.Cell>
                                            <Table.Cell header>Improved</Table.Cell>
                                            <Table.Cell header>Mean delta</Table.Cell>
                                        </Table.Row>
                                    </Table.Head>
                                    <Table.Body>
                                        {critiqueAbRows(run.critique_ab).map((row) => (
                                            <Table.Row key={row.arm} data-testid={`critique-ab-arm-${row.arm}`} data-made-worse={row.worse}>
                                                <Table.Cell>{row.label}</Table.Cell>
                                                <Table.Cell>{row.lanes}</Table.Cell>
                                                <Table.Cell>{row.revised}</Table.Cell>
                                                <Table.Cell>{row.judged}</Table.Cell>
                                                <Table.Cell>{row.worse}</Table.Cell>
                                                <Table.Cell>{row.improved}</Table.Cell>
                                                <Table.Cell className="font-mono">{row.meanDelta}</Table.Cell>
                                            </Table.Row>
                                        ))}
                                    </Table.Body>
                                </Table>
                            </div>
                        </Card>
                    )}

                    <Card>
                        <div className="p-4">
                            <div className="mb-2 flex flex-wrap items-baseline gap-2">
                                <div className="text-xs uppercase tracking-wide text-zinc-500">{run.mode === 'queue' ? 'The queue, in order' : 'The lane'}</div>
                                {running && counts.running === 0 && counts.queued > 0 && (
                                    <span className="text-xs text-zinc-500">Waiting for a worker to pick up the next lane…</span>
                                )}
                            </div>

                            <Table className="overflow-x-auto" data-testid="run-lanes">
                                <Table.Head>
                                    <Table.Row>
                                        <Table.Cell header>#</Table.Cell>
                                        <Table.Cell header>Lane</Table.Cell>
                                        <Table.Cell header>Status</Table.Cell>
                                        <Table.Cell header>Verdicts</Table.Cell>
                                        <Table.Cell header>Finished</Table.Cell>
                                        <Table.Cell header>
                                            <span className="sr-only">Inspect</span>
                                        </Table.Cell>
                                    </Table.Row>
                                </Table.Head>
                                <Table.Body>
                                    {run.lanes.map((lane) => {
                                        const isSelected = lane.id === selectedId;

                                        return (
                                            <Table.Row
                                                key={lane.id}
                                                onClick={() => select(lane.id)}
                                                className={isSelected ? 'bg-violet-50 dark:bg-violet-950/30' : undefined}
                                                data-lane-id={lane.id}
                                                data-lane-status={lane.status}
                                                data-selected={isSelected ? 'true' : 'false'}
                                                aria-selected={isSelected}
                                            >
                                                <Table.Cell className="text-zinc-400">{lane.position}</Table.Cell>
                                                <Table.Cell>
                                                    <span className="flex flex-wrap items-center gap-1.5">
                                                        <span className="font-medium">{lane.label}</span>
                                                        {isControl(lane) && <ControlBadge />}
                                                    </span>
                                                    {lane.error && <span className="mt-0.5 line-clamp-1 block text-xs text-red-600">{lane.error}</span>}
                                                </Table.Cell>
                                                <Table.Cell>
                                                    <LaneStatusBadge status={lane.status} />
                                                    {lane.report?.site?.judged && lane.report.site.score !== null && <Badge color="zinc" variant="outline" data-score={lane.report.site.score}>Score {lane.report.site.score}</Badge>}
                                                    {lane.report?.site?.build_closing_refused && (
                                                        <Badge
                                                            color="amber"
                                                            variant="soft"
                                                            data-testid="build-closing-refused"
                                                            data-code={lane.report.site.build_closing_refused}
                                                            title="cms_finish said ready, then the builder's closing call was refused for budget. The page was judged as of that ready revision."
                                                        >
                                                            closing call refused: {lane.report.site.build_closing_refused}
                                                        </Badge>
                                                    )}
                                                    {motifReuseLabel(lane.report?.site?.motif_reuse) && (
                                                        <Badge
                                                            color={motifReuseCounts(lane.report?.site?.motif_reuse) ? 'amber' : 'zinc'}
                                                            variant="outline"
                                                            data-testid="motif-reuse"
                                                            data-count={lane.report?.site?.motif_reuse?.count ?? 'unmeasured'}
                                                            data-raw-count={lane.report?.site?.motif_reuse?.raw_count}
                                                            data-source={lane.report?.site?.motif_reuse?.source}
                                                            title={
                                                                (lane.report?.site?.motif_reuse?.raw_hits ?? lane.report?.site?.motif_reuse?.hits ?? [])
                                                                    .map(
                                                                        (hit) =>
                                                                            `${hit.node} reuses ${hit.motif} (${hit.example}, by ${hit.by})` +
                                                                            (hit.shown === false ? ' [not shown to this session: raw only]' : ''),
                                                                    )
                                                                    .join('\n') || `No node reuses a worked-example motif (pool: ${lane.report?.site?.motif_reuse?.source}).`
                                                            }
                                                        >
                                                            {motifReuseLabel(lane.report?.site?.motif_reuse)}
                                                        </Badge>
                                                    )}
                                                    {critiqueLabel(lane.report?.site?.critique) && (
                                                        <Badge
                                                            color={lane.report?.site?.critique?.revision_ran && !lane.report?.site?.critique?.revised_ready ? 'amber' : 'zinc'}
                                                            variant="outline"
                                                            data-testid="site-critique"
                                                            data-outcome={lane.report?.site?.critique?.outcome ?? ''}
                                                            title={`Critic ${lane.report?.site?.critique?.model ?? ''}, $${(lane.report?.site?.critic_cost ?? 0).toFixed(4)} (within the page limit)`}
                                                        >
                                                            {critiqueLabel(lane.report?.site?.critique)}
                                                        </Badge>
                                                    )}
                                                    {critiqueAbLabel(lane.report?.site?.critique?.ab) && (
                                                        <Badge
                                                            color={lane.report?.site?.critique?.ab?.worse ? 'amber' : 'zinc'}
                                                            variant="outline"
                                                            data-testid="site-critique-ab"
                                                            data-worse={String(lane.report?.site?.critique?.ab?.worse ?? '')}
                                                            data-arm={lane.report?.site?.critique?.arm ?? ''}
                                                            title={`Revision arm: ${lane.report?.site?.critique?.arm === 'text_only' ? 'items as text only' : lane.report?.site?.critique?.arm === 'screenshot' ? 'items with their captures' : 'unknown'}. The page before the revision was judged by the same reviewer ($${(lane.report?.site?.critique?.ab?.before_review_cost ?? 0).toFixed(4)}).`}
                                                        >
                                                            {critiqueAbLabel(lane.report?.site?.critique?.ab)}
                                                        </Badge>
                                                    )}
                                                    {canCancelLane(lane) && (
                                                        <Button
                                                            size="xs"
                                                            color="red"
                                                            variant="ghost"
                                                            onClick={(event) => {
                                                                event.stopPropagation();
                                                                void cancelLane(lane);
                                                            }}
                                                            disabled={cancellingLane === lane.id}
                                                            data-action="cancel-lane"
                                                            id={`cancel-lane-${lane.id}`}
                                                            title="Cancel this one lane (a stuck worker). Asks for a reason, which is audited. Deletes nothing."
                                                        >
                                                            {cancellingLane === lane.id ? 'Cancelling…' : lane.status === 'running' ? 'Cancel stuck lane' : 'Cancel lane'}
                                                        </Button>
                                                    )}
                                                </Table.Cell>
                                                <Table.Cell>
                                                    <VerdictChips structural={lane.structural} semantic={lane.semantic} semanticApplies={semanticApplies(run.lab, lane.builder)} laneStatus={lane.status} />
                                                </Table.Cell>
                                                <Table.Cell className="whitespace-nowrap text-xs text-zinc-500">{lane.finished_at ?? '—'}</Table.Cell>
                                                <Table.Cell className="text-right">
                                                    <Button
                                                        size="xs"
                                                        variant="ghost"
                                                        active={isSelected}
                                                        onClick={(e) => {
                                                            e.stopPropagation();
                                                            select(lane.id);
                                                        }}
                                                        data-action="inspect-lane"
                                                        data-lane-id={lane.id}
                                                        id={`inspect-lane-${lane.id}`}
                                                    >
                                                        {isSelected ? 'Inspecting' : 'Inspect'}
                                                    </Button>
                                                </Table.Cell>
                                            </Table.Row>
                                        );
                                    })}
                                </Table.Body>
                            </Table>
                        </div>
                    </Card>

                    {selected && <LaneInspector key={selected.id} lane={selected} lab={run.lab} test={test} onLane={takeLane} />}
                </div>
            </LabChrome>
        </>
    );
}
