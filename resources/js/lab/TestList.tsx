import { Link, router } from '@inertiajs/react';
import { Badge, Button, Table } from '@particle-academy/react-fancy';
import { isControl } from './lanes';
import { semanticApplies } from './status';
import { TestStatus } from './TestStatus';
import { LatestRunOutcome } from './LatestRunOutcome';
import { ControlBadge, LaneStatusBadge, VerdictChips } from './Verdict';
import type { TestSummary } from './types';

/**
 * A lab's tests: every one, whatever its status, in ONE list.
 *
 * The labs used to list hardcoded scenarios with a run button beside a separate
 * list of tests that could only be linked to, so the same instrument had two
 * presentations and two ways to run. Now a test is a row — its status, who
 * wrote it, and each lane with how it last ran — and it runs from its own page,
 * where its lanes are.
 *
 * A draft is listed like any other test. One the Overseer just wrote has to be
 * visible in the lab that will run it, or nobody reviews it.
 *
 * @param kindTone  optional colour for a required kind (the flow lab colours
 *                  them by coverage)
 */
export function TestList({
    tests,
    kindTone,
}: {
    tests: TestSummary[];
    kindTone?: (kind: string) => 'green' | 'amber' | 'zinc';
}) {
    if (tests.length === 0) {
        return (
            <div className="rounded-lg border border-dashed border-zinc-300 p-4 text-sm text-zinc-500 dark:border-zinc-700" data-testid="tests-empty">
                No tests yet. Describe one above, or ask the Overseer — it will appear here as a draft for you to review.
            </div>
        );
    }

    return (
        <Table className="overflow-x-auto" data-testid="tests">
            <Table.Head>
                <Table.Row>
                    <Table.Cell header>Test</Table.Cell>
                    <Table.Cell header>Latest run</Table.Cell>
                    <Table.Cell header>Spec</Table.Cell>
                    <Table.Cell header>Lanes · last result</Table.Cell>
                    <Table.Cell header>
                        <span className="sr-only">Open</span>
                    </Table.Cell>
                    <Table.Cell header>
                        <span className="sr-only">Brief</span>
                    </Table.Cell>
                </Table.Row>
            </Table.Head>
            <Table.Body>
                {tests.map((test) => (
                    <Table.Row
                        key={test.id}
                        onClick={() => router.visit(test.url)}
                        data-test-id={test.id}
                        data-status={test.status}
                        data-author={test.author}
                        tray={<Brief test={test} kindTone={kindTone} />}
                        trayTriggerPosition="end"
                    >
                        <Table.Cell className="align-top">
                            <Link href={test.url} className="font-medium hover:underline" onClick={(e) => e.stopPropagation()} data-action="open-test">
                                {test.title}
                            </Link>
                            <div className="mt-0.5 flex flex-wrap items-center gap-1 text-xs text-zinc-500">
                                <span className="font-mono">{test.slug ?? test.key}</span>
                                {test.lab === 'documents' && (
                                    <span>
                                        · {test.package ?? 'unknown writer'} · {test.kind}
                                    </span>
                                )}
                                {test.lab === 'flow' && test.expectsPause && (
                                    <Badge color="blue" variant="soft" className="text-[10px]">
                                        pauses
                                    </Badge>
                                )}
                            </div>
                        </Table.Cell>
                        <Table.Cell className="align-top">
                            <LatestRunOutcome history={test.runHistory} />
                        </Table.Cell>
                        <Table.Cell className="align-top">
                            <TestStatus test={test} />
                        </Table.Cell>
                        <Table.Cell className="align-top">
                            {test.lanes.length === 0 ? (
                                <span className="text-xs text-zinc-500">no lanes</span>
                            ) : (
                                <ul className="space-y-1">
                                    {test.lanes.map((lane) => (
                                        <li key={lane.id} className="flex flex-wrap items-center gap-1.5 text-xs" data-lane-id={lane.id}>
                                            <span className="text-zinc-700 dark:text-zinc-300">{lane.label}</span>
                                            {isControl(lane) && <ControlBadge />}
                                            {lane.latest === null ? (
                                                <span className="text-zinc-400">{test.runHistory?.totalRuns > 0 ? 'no linked result' : 'never run'}</span>
                                            ) : (
                                                <Link
                                                    href={lane.latest.url}
                                                    className="inline-flex items-center gap-1 hover:opacity-80"
                                                    onClick={(e) => e.stopPropagation()}
                                                    title={`Run #${lane.latest.runId}${lane.latest.finishedAt ? `, ${lane.latest.finishedAt}` : ''}`}
                                                    data-action="open-lane-result"
                                                >
                                                    <LaneStatusBadge status={lane.latest.status} />
                                                    {lane.latest.score !== null && <Badge color="zinc" variant="outline" data-score={lane.latest.score}>{lane.latest.score}</Badge>}
                                                    <VerdictChips structural={lane.latest.structural} semantic={lane.latest.semantic} semanticApplies={semanticApplies(test.lab, lane.latest.builder)} laneStatus={lane.latest.status} />
                                                </Link>
                                            )}
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </Table.Cell>
                        <Table.Cell className="align-top text-right">
                            <Button href={test.url} as={Link} size="xs" variant="ghost" onClick={(e) => e.stopPropagation()} data-action="open-test" data-test-id={test.id} id={`open-test-${test.id}`}>
                                Open →
                            </Button>
                        </Table.Cell>
                    </Table.Row>
                ))}
            </Table.Body>
        </Table>
    );
}

/** The spec, a click away: shown before any run, because that is when it was written. */
function Brief({ test, kindTone }: { test: TestSummary; kindTone?: (kind: string) => 'green' | 'amber' | 'zinc' }) {
    return (
        <div className="space-y-3 px-4 py-3" data-testid={`brief-${test.id}`}>
            <p className="whitespace-pre-line text-sm text-zinc-600 dark:text-zinc-400">{test.brief}</p>
            <div className="grid gap-2 sm:grid-cols-2">
                <Expectation label="Expected — structural" text={test.structural} />
                <Expectation label="Expected — semantic" text={test.semantic} />
            </div>
            {test.mustUseKinds.length > 0 && (
                <div className="flex flex-wrap gap-1">
                    {test.mustUseKinds.map((kind) => (
                        <Badge key={kind} variant="soft" color={kindTone ? kindTone(kind) : 'zinc'} className="font-mono text-[11px]">
                            {kind}
                        </Badge>
                    ))}
                </div>
            )}
        </div>
    );
}

function Expectation({ label, text }: { label: string; text: string }) {
    return (
        <div className="rounded-lg border border-zinc-200 p-2.5 dark:border-zinc-800">
            <div className="text-[10px] font-semibold uppercase tracking-wide text-zinc-500">{label}</div>
            <p className="mt-1 text-xs text-zinc-600 dark:text-zinc-400">{text}</p>
        </div>
    );
}
