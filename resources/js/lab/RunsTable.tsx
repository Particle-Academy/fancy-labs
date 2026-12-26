import { Link, router } from '@inertiajs/react';
import { Badge, Button, Table } from '@particle-academy/react-fancy';
import { laneStatusTone, runStateTone, tally } from './status';
import type { Run } from './types';

/**
 * Every run of a test, newest first: single lanes and queues in ONE history.
 *
 * Single runs used to live in a cache and a second table with a shape of their
 * own, beside a separate list of lane runs, so a person reading a test's
 * history had two to reconcile. Each row here is one run with each of its lanes
 * and their status, linking to the run room.
 */
export function RunsTable({ runs }: { runs: Run[] }) {
    if (runs.length === 0) {
        // "Never run" is a real state and is said out loud: blank space reads the
        // same as a history that failed to load.
        return (
            <div className="text-sm text-zinc-500" data-testid="runs-empty">
                Never run.
            </div>
        );
    }

    return (
        <Table className="overflow-x-auto" data-testid="runs">
            <Table.Head>
                <Table.Row>
                    <Table.Cell header>Run</Table.Cell>
                    <Table.Cell header>Mode</Table.Cell>
                    <Table.Cell header>State</Table.Cell>
                    <Table.Cell header>Lanes</Table.Cell>
                    <Table.Cell header>Started</Table.Cell>
                    <Table.Cell header>
                        <span className="sr-only">Open</span>
                    </Table.Cell>
                </Table.Row>
            </Table.Head>
            <Table.Body>
                {runs.map((run) => {
                    const counts = tally(run.lanes);

                    return (
                        <Table.Row key={run.id} onClick={() => router.visit(run.url)} data-run-id={run.id} data-run-state={run.state} data-run-mode={run.mode}>
                            <Table.Cell>
                                <Link href={run.url} className="font-medium hover:underline" onClick={(e) => e.stopPropagation()}>
                                    #{run.id}
                                </Link>
                            </Table.Cell>
                            <Table.Cell>
                                <span className="flex flex-wrap items-center gap-1">
                                    <Badge color="zinc" variant="outline" className="text-[10px]">
                                        {run.mode === 'queue' ? `queue of ${counts.total}` : 'single lane'}
                                    </Badge>
                                    {run.review_policy === 'checks' && <Badge color="amber" variant="soft" className="text-[10px]">checks only · zero paid</Badge>}
                                    {run.guidance && (
                                        <Badge color="violet" variant="soft" className="text-[10px]" title={`Steered: ${run.guidance}`}>
                                            steered
                                        </Badge>
                                    )}
                                </span>
                            </Table.Cell>
                            <Table.Cell>
                                <Badge color={runStateTone(run.state)} variant="soft" className="text-[10px] uppercase">
                                    {run.state}
                                </Badge>
                                <div className="mt-0.5 text-[11px] text-zinc-500">
                                    {counts.clean}/{counts.total} clean
                                </div>
                            </Table.Cell>
                            <Table.Cell>
                                <span className="flex flex-wrap gap-1">
                                    {run.lanes.map((lane) => (
                                        <Badge
                                            key={lane.id}
                                            color={laneStatusTone(lane.status)}
                                            variant="soft"
                                            className="text-[10px]"
                                            title={`${lane.label}: ${lane.status}`}
                                            data-lane-id={lane.id}
                                            data-lane-status={lane.status}
                                        >
                                            {lane.position}. {lane.label} · {lane.status}
                                            {lane.report?.site?.judged && lane.report.site.score !== null ? ` · ${lane.report.site.score}` : ''}
                                        </Badge>
                                    ))}
                                </span>
                            </Table.Cell>
                            <Table.Cell className="whitespace-nowrap text-xs text-zinc-500">{run.started_at ?? '—'}</Table.Cell>
                            <Table.Cell className="text-right">
                                <Button href={run.url} as={Link} size="xs" variant="ghost" onClick={(e) => e.stopPropagation()} data-action="open-run" data-run-id={run.id} id={`open-run-${run.id}`}>
                                    Open →
                                </Button>
                            </Table.Cell>
                        </Table.Row>
                    );
                })}
            </Table.Body>
        </Table>
    );
}
