import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Callout, Card, CodeView, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { ArtifactFiles, type ArtifactFile } from '@/lab/ArtifactFiles';
import { PointSubject } from './Points';
import { PageIntro } from '@/components/PageIntro';

/**
 * One scoring point: what judging:collect gathered (captures at every width,
 * the rendered and SSR HTML, inspection, gates, measures, logs), the seeded
 * defect it carries if any, and every pass and score judging:score or
 * judging:matrix ran on it, each score linked to its transcript.
 */

type Gate = { id: string; name: string; status: string; detail: string };
type Item = { id: string; p: number; [k: string]: unknown };
type Score = { id: number; unit: string; criterion: string; judge: string; model: string; variant: string; rubric_version: number; repeat: number; score: number | null; cost_usd: number | null; error: string | null };
type Pass = {
    id: number;
    purpose: string;
    calibration_id: number | null;
    target_round: number;
    gateway: string;
    state: string;
    repeats: number;
    error: string | null;
    created_at: string;
    finished_at: string | null;
    result: { q: number | null; verdict: string; gates_pass: boolean } | null;
    scores: Score[];
};
type Props = {
    point: { id: number; kind: string; brief: string; lane_id: number | null; round: number; builder_model: string | null; created_at: string; site_digest: string; gates: Gate[]; items: Item[]; done: boolean; dir_exists: boolean };
    defect: { defect_id: string; severity: string; target_kind: string; target_id: string; change: unknown; reason: string; created_by: string } | null;
    checklist: { slug: string; version: number; digest: string; reviewed_by: string | null; items: unknown[] } | null;
    calibrations: { id: number; arm: string | null }[];
    captures: (ArtifactFile & { url: string })[];
    files: (ArtifactFile & { url: string })[];
    unclassified: string[];
    scratch: number;
    passes: Pass[];
};

export default function JudgingPoint({ point, defect, checklist, calibrations, captures, files, unclassified, scratch, passes }: Props) {
    const scores = passes.reduce((n, p) => n + p.scores.length, 0);

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Point" value={String(point.id)} />
                    <StickyStat label="Gates" value={point.done ? 'all pass' : 'not all pass'} tone={point.done ? 'green' : 'amber'} />
                    <StickyStat label="Files" value={String(files.length)} />
                    <StickyStat label="Passes" value={String(passes.length)} />
                    <StickyStat label="Scores" value={String(scores)} />
                </>
            }
        >
            <Head title={`Scoring point ${point.id}`} />
            <div className="mb-1 flex flex-wrap items-baseline gap-3">
                <h1 className="text-xl font-semibold text-zinc-900 dark:text-zinc-100">Scoring point {point.id}</h1>
                <Link href="/judging/points" className="text-sm text-violet-600 hover:underline">
                    Every point
                </Link>
                {point.lane_id !== null && (
                    <Link href={`/judging/lanes/${point.lane_id}`} className="text-sm text-violet-600 hover:underline">
                        Lane {point.lane_id} judging
                    </Link>
                )}
            </div>
            <PageIntro className="mb-2" />
            <p className="mb-4 text-sm text-zinc-500">
                <PointSubject p={{ ...point, defect: defect ? `${defect.defect_id} ${defect.severity} (${defect.target_id})` : null }} /> of <span className="font-mono">{point.brief}</span>, collected {point.created_at}
                {point.builder_model ? `, built by ${point.builder_model}` : ''}. Site digest <span className="font-mono">{point.site_digest.slice(0, 16)}</span>.
                {calibrations.length > 0 && <> In calibration {calibrations.map((c) => `${c.id}${c.arm ? ` (arm ${c.arm})` : ''}`).join(', ')}.</>}
            </p>

            {!point.dir_exists && <Callout color="red" className="mb-4">This point&apos;s artifact directory is gone from disk; only what the database holds is shown.</Callout>}

            {defect && (
                <Card className="mb-4" data-testid="point-defect">
                    <div className="space-y-2 p-4">
                        <h2 className="font-semibold">
                            Seeded defect <span className="font-mono">{defect.defect_id}</span> ({defect.severity}), targets {defect.target_kind}{' '}
                            <span className="font-mono">{defect.target_id}</span>
                        </h2>
                        <p className="text-sm">{defect.reason}</p>
                        <p className="text-xs text-zinc-500">Seeded by {defect.created_by}. The change applied to the reference site:</p>
                        <CodeView value={JSON.stringify(defect.change, null, 2)} readOnly language="plaintext" minHeight={40} maxHeight={240} />
                    </div>
                </Card>
            )}

            <Card className="mb-4" data-testid="point-gates">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Gates</h2>
                    <Table className="text-xs">
                        <Table.Body>
                            {point.gates.map((g) => (
                                <Table.Row key={g.id} data-gate={g.id} data-status={g.status}>
                                    <Table.Cell className="font-mono">{g.id}</Table.Cell>
                                    <Table.Cell>{g.name}</Table.Cell>
                                    <Table.Cell>
                                        <Badge color={g.status === 'pass' ? 'green' : 'red'} variant="soft" size="sm">
                                            {g.status}
                                        </Badge>
                                    </Table.Cell>
                                    <Table.Cell className="text-zinc-600 dark:text-zinc-400">{g.detail}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                    {point.items.length > 0 && (
                        <div className="mt-3 flex flex-wrap gap-1.5" data-testid="point-items">
                            {point.items.map((i) => (
                                <Badge key={i.id} color={i.p >= 1 ? 'zinc' : 'amber'} variant="soft" size="sm">
                                    {i.id} p={i.p}
                                </Badge>
                            ))}
                        </div>
                    )}
                    {checklist && (
                        <p className="mt-2 text-xs text-zinc-500">
                            Brief checklist v{checklist.version} ({checklist.items.length} items, digest <span className="font-mono">{checklist.digest.slice(0, 12)}</span>),{' '}
                            {checklist.reviewed_by ? `reviewed by ${checklist.reviewed_by}` : 'not reviewed by a person yet'}.{' '}
                            <Link href="/judging/catalog" className="text-violet-600 hover:underline">
                                Read it
                            </Link>
                        </p>
                    )}
                </div>
            </Card>

            <Card className="mb-4" data-testid="point-captures">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Captures</h2>
                    {captures.length === 0 && <p className="text-sm text-zinc-500">No captures on disk.</p>}
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {captures.map((c) => (
                            <figure key={c.path} className="min-w-0 rounded border p-2" data-capture={c.path}>
                                <a href={c.url} target="_blank" rel="noreferrer">
                                    <img src={c.url} alt={`${c.path}`} loading="lazy" className="max-h-64 w-full object-cover object-top" />
                                </a>
                                <figcaption className="mt-1 truncate font-mono text-[11px] text-zinc-500">{c.path}</figcaption>
                            </figure>
                        ))}
                    </div>
                </div>
            </Card>

            <Card className="mb-4" data-testid="point-files">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Every file collected</h2>
                    <ArtifactFiles files={files} unclassified={unclassified} scratch={scratch} idPrefix={`point-${point.id}`} />
                </div>
            </Card>

            <Card data-testid="point-passes">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Passes and scores</h2>
                    {passes.length === 0 && <p className="text-sm text-zinc-500">Never scored: judging:score or judging:matrix.</p>}
                    <Accordion type="multiple">
                        {passes.map((p) => (
                            <Accordion.Item key={p.id} value={`pass-${p.id}`}>
                                <Accordion.Trigger className="py-2 text-sm" data-pass={p.id}>
                                    Pass {p.id}: {p.purpose}
                                    {p.calibration_id !== null ? ` (calibration ${p.calibration_id})` : ''}, target round {p.target_round}, {p.gateway}, {p.state}, {p.scores.length} scores
                                    {p.result && (
                                        <Badge color={p.result.verdict === 'DONE' ? 'green' : 'amber'} variant="soft" size="sm" className="ml-2">
                                            {p.result.verdict} Q={p.result.q ?? '-'}
                                        </Badge>
                                    )}
                                </Accordion.Trigger>
                                <Accordion.Content>
                                    {p.error && <Callout color="red">{p.error}</Callout>}
                                    <Table className="overflow-x-auto text-xs">
                                        <Table.Head>
                                            <Table.Row>
                                                <Table.Cell header>#</Table.Cell>
                                                <Table.Cell header>Criterion</Table.Cell>
                                                <Table.Cell header>Unit</Table.Cell>
                                                <Table.Cell header>Judge</Table.Cell>
                                                <Table.Cell header>Variant</Table.Cell>
                                                <Table.Cell header>Repeat</Table.Cell>
                                                <Table.Cell header>Score</Table.Cell>
                                                <Table.Cell header>Cost</Table.Cell>
                                            </Table.Row>
                                        </Table.Head>
                                        <Table.Body>
                                            {p.scores.map((s) => (
                                                <Table.Row key={s.id} data-score={s.id}>
                                                    <Table.Cell>
                                                        <Link href={`/judging/scores/${s.id}`} className="font-mono text-violet-600 hover:underline" id={`score-link-${s.id}`}>
                                                            {s.id}
                                                        </Link>
                                                    </Table.Cell>
                                                    <Table.Cell className="font-mono">{s.criterion}</Table.Cell>
                                                    <Table.Cell className="font-mono">{s.unit}</Table.Cell>
                                                    <Table.Cell className="font-mono" title={s.model}>
                                                        {s.judge}
                                                    </Table.Cell>
                                                    <Table.Cell className="font-mono">
                                                        {s.variant} v{s.rubric_version}
                                                    </Table.Cell>
                                                    <Table.Cell className="font-mono">{s.repeat}</Table.Cell>
                                                    <Table.Cell className="font-mono">{s.error ? <span className="text-red-600">rejected</span> : (s.score ?? '-')}</Table.Cell>
                                                    <Table.Cell className="font-mono">{s.cost_usd === null ? '-' : `$${s.cost_usd.toFixed(5)}`}</Table.Cell>
                                                </Table.Row>
                                            ))}
                                        </Table.Body>
                                    </Table>
                                </Accordion.Content>
                            </Accordion.Item>
                        ))}
                    </Accordion>
                </div>
            </Card>
        </LabChrome>
    );
}
