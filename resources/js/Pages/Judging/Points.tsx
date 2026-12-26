import { Head, Link } from '@inertiajs/react';
import { Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';
import { GATE_NOTE, GateReading, type GateReadingData } from '@/lab/GateReading';

/** Every scoring point judging:collect made, with a link to each one's artifacts and scores. */

type Point = { id: number; kind: string; brief: string; lane_id: number | null; round: number; defect: string | null; done: boolean; not_passing: string[]; scores: number; created_at: string; reading: GateReadingData };

export function PointSubject({ p }: { p: Pick<Point, 'kind' | 'lane_id' | 'round' | 'defect'> }) {
    return <>{p.kind === 'lane' && p.lane_id !== null ? `lane ${p.lane_id}, round ${p.round}` : p.kind === 'defect' ? `planted flaw: ${p.defect}` : 'clean site, no flaw'}</>;
}

export default function JudgingPoints({ points, labels }: { points: Point[]; labels: { gates: Record<string, string> } }) {
    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Points" value={String(points.length)} />
                    <StickyStat label="Seeded defects" value={String(points.filter((p) => p.kind === 'defect').length)} />
                    <StickyStat label="Scores" value={String(points.reduce((n, p) => n + p.scores, 0))} />
                </>
            }
        >
            <Head title="Scoring points" />
            <div className="mb-4 flex flex-wrap items-baseline gap-3">
                <h1 className="text-xl font-semibold text-zinc-900 dark:text-zinc-100">Every scoring point</h1>
                <Link href="/judging" className="text-sm text-violet-600 hover:underline">
                    Back to judging
                </Link>
            </div>
            <PageIntro />
            <Card data-testid="all-points">
                <div className="p-4">
                    <p className="mb-2 text-xs text-zinc-500" data-testid="points-gate-note">{GATE_NOTE}</p>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>#</Table.Cell>
                                <Table.Cell header>Site</Table.Cell>
                                <Table.Cell header>Brief</Table.Cell>
                                <Table.Cell header>Automatic checks</Table.Cell>
                                <Table.Cell header>Scores</Table.Cell>
                                <Table.Cell header>Collected</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {points.map((p) => (
                                <Table.Row key={p.id} data-point={p.id}>
                                    <Table.Cell>
                                        <Link href={`/judging/points/${p.id}`} className="font-mono text-violet-600 hover:underline" id={`point-link-${p.id}`}>
                                            {p.id}
                                        </Link>
                                    </Table.Cell>
                                    <Table.Cell>
                                        <PointSubject p={p} />
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">{p.brief}</Table.Cell>
                                    <Table.Cell>
                                        <GateReading reading={p.reading} gateNames={labels.gates} />
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">{p.scores}</Table.Cell>
                                    <Table.Cell className="whitespace-nowrap">{p.created_at}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            </Card>
        </LabChrome>
    );
}
