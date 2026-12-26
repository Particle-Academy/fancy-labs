import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Card, CodeView, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * What judging:rubrics, judging:checklist and judging:defects froze: every
 * rubric version and variant, every checklist version and its review, and
 * every seeded-defect site with the change it applies and why.
 */

type Rubric = { id: number; rubric_id: string; version: number; variant: string; digest: string; definition: unknown; created_at: string };
type Checklist = { id: number; brief: string; version: number; digest: string; derivation: string; items: unknown[]; reviewed_by: string | null; reviewed_at: string | null; created_at: string };
type Defect = { id: number; brief: string; defect_id: string; severity: string; target_kind: string; target_id: string; change: unknown; reason: string; created_by: string; created_at: string; point_ids: number[] };

export default function JudgingCatalog({ rubrics, checklists, defects }: { rubrics: Rubric[]; checklists: Checklist[]; defects: Defect[] }) {
    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Rubric versions" value={String(rubrics.length)} />
                    <StickyStat label="Checklists" value={String(checklists.length)} />
                    <StickyStat label="Seeded defects" value={String(defects.length)} />
                </>
            }
        >
            <Head title="Judging catalog" />
            <div className="mb-4 flex flex-wrap items-baseline gap-3">
                <h1 className="text-xl font-semibold text-zinc-900 dark:text-zinc-100">Rubrics, checklists and seeded defects</h1>
                <Link href="/judging" className="text-sm text-violet-600 hover:underline">
                    Back to judging
                </Link>
            </div>
            <PageIntro />

            <Card className="mb-4" data-testid="catalog-rubrics">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Frozen rubric versions</h2>
                    <Accordion type="multiple">
                        {rubrics.map((r) => (
                            <Accordion.Item key={r.id} value={`rubric-${r.id}`}>
                                <Accordion.Trigger className="py-2 text-sm" data-rubric={`${r.rubric_id}-v${r.version}-${r.variant}`}>
                                    <span className="font-mono">
                                        {r.rubric_id} v{r.version} {r.variant}
                                    </span>
                                    <span className="ml-2 font-mono text-xs text-zinc-500">{r.digest.slice(0, 16)}</span>
                                    <span className="ml-2 text-xs text-zinc-500">frozen {r.created_at}</span>
                                </Accordion.Trigger>
                                <Accordion.Content>
                                    <CodeView value={JSON.stringify(r.definition, null, 2)} readOnly language="plaintext" minHeight={60} maxHeight={480} />
                                </Accordion.Content>
                            </Accordion.Item>
                        ))}
                    </Accordion>
                </div>
            </Card>

            <Card className="mb-4" data-testid="catalog-checklists">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Checklists</h2>
                    <Accordion type="multiple">
                        {checklists.map((c) => (
                            <Accordion.Item key={c.id} value={`checklist-${c.id}`}>
                                <Accordion.Trigger className="py-2 text-sm" data-checklist={`${c.brief}-v${c.version}`}>
                                    <span className="font-mono">
                                        {c.brief} v{c.version}
                                    </span>
                                    <span className="ml-2 text-xs text-zinc-500">{c.items.length} items</span>
                                    <Badge color={c.reviewed_by ? 'green' : 'amber'} variant="soft" size="sm" className="ml-2">
                                        {c.reviewed_by ? `reviewed by ${c.reviewed_by}` : 'not reviewed'}
                                    </Badge>
                                </Accordion.Trigger>
                                <Accordion.Content>
                                    <p className="mb-1 text-xs text-zinc-500">
                                        Digest <span className="font-mono">{c.digest}</span>, derived {c.derivation}, frozen {c.created_at}
                                        {c.reviewed_at ? `, reviewed ${c.reviewed_at}` : ''}.
                                    </p>
                                    <CodeView value={JSON.stringify(c.items, null, 2)} readOnly language="plaintext" minHeight={60} maxHeight={480} />
                                </Accordion.Content>
                            </Accordion.Item>
                        ))}
                    </Accordion>
                </div>
            </Card>

            <Card data-testid="catalog-defects">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Seeded-defect sites</h2>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Brief</Table.Cell>
                                <Table.Cell header>Defect</Table.Cell>
                                <Table.Cell header>Severity</Table.Cell>
                                <Table.Cell header>Targets</Table.Cell>
                                <Table.Cell header>Why</Table.Cell>
                                <Table.Cell header>Points</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {defects.map((d) => (
                                <Table.Row key={d.id} data-defect={d.id}>
                                    <Table.Cell className="font-mono">{d.brief}</Table.Cell>
                                    <Table.Cell className="font-mono" title={JSON.stringify(d.change)}>
                                        {d.defect_id}
                                    </Table.Cell>
                                    <Table.Cell>{d.severity}</Table.Cell>
                                    <Table.Cell className="font-mono">
                                        {d.target_kind} {d.target_id}
                                    </Table.Cell>
                                    <Table.Cell>{d.reason}</Table.Cell>
                                    <Table.Cell>
                                        <div className="flex flex-wrap gap-1">
                                            {d.point_ids.map((id) => (
                                                <Link key={id} href={`/judging/points/${id}`} className="font-mono text-violet-600 hover:underline">
                                                    {id}
                                                </Link>
                                            ))}
                                        </div>
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            </Card>
        </LabChrome>
    );
}
