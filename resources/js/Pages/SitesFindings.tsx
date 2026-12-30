import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Card, CHAT_CONTENT_POLICY, ContentRenderer, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/** Local findings with unchanged historical marks and their audit. */

type Finding = { id: string; package: string; cause: string; gap: string; checks: { check: string; detail?: string[] }[]; known_red_tests: number[] };
type KnownRed = { test_id: number; finding_id: string; reason: string; marked_by: string; test_title: string | null };
type KnownRedEvent = { test_id: number; finding_id: string; action: string; actor: string; reason: string; created_at: string };

const causeTone = (cause: string) => (cause === 'defect' ? 'red' : cause === 'missing_feature' ? 'amber' : 'zinc');

export default function SitesFindings({
    findings,
    known_red,
    known_red_events,
    markdown,
    sources,
}: {
    findings: Finding[];
    known_red: KnownRed[];
    known_red_events: KnownRedEvent[];
    markdown: string | null;
    sources: string[];
}) {
    const defects = findings.filter((f) => f.cause === 'defect').length;
    const missing = findings.filter((f) => f.cause === 'missing_feature').length;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Findings" value={String(findings.length)} />
                    <StickyStat label="Defects" value={String(defects)} tone={defects > 0 ? 'red' : 'zinc'} />
                    <StickyStat label="Missing features" value={String(missing)} tone="amber" />
                    <StickyStat label="Known-red briefs" value={String(known_red.length)} />
                </>
            }
        >
            <Head title="Kit site findings" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Kit site findings</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                What the full-kit benchmark found in the kit, read from <span className="font-mono">{sources.join(' and ')}</span>. Only a missing feature can excuse a
                red brief (<code>lab:known-red</code>); a defect is a bug to fix.
            </p>

            {findings.length === 0 && (
                <Card className="mb-4" data-testid="findings-empty">
                    <p role="status" className="p-4 text-sm text-zinc-500">No findings have been configured for this lab. Historical marks remain in the audit below.</p>
                </Card>
            )}

            <Card data-testid="known-red">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Known-red briefs</h2>
                    {known_red.length === 0 ? (
                        <p className="text-sm text-zinc-500">None: every brief must pass outright.</p>
                    ) : (
                        <Table className="text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Test</Table.Cell>
                                    <Table.Cell header>Finding</Table.Cell>
                                    <Table.Cell header>Reason</Table.Cell>
                                    <Table.Cell header>Marked by</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {known_red.map((k) => (
                                    <Table.Row key={k.test_id} data-known-red={k.test_id}>
                                        <Table.Cell>
                                            <Link href={`/tests/${k.test_id}`} className="text-violet-600 hover:underline">
                                                test-{k.test_id} {k.test_title}
                                            </Link>
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">{k.finding_id}</Table.Cell>
                                        <Table.Cell>{k.reason}</Table.Cell>
                                        <Table.Cell>{k.marked_by}</Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                    {known_red_events.length > 0 && (
                        <div className="mt-3">
                            <div className="mb-1 text-xs uppercase tracking-wide text-zinc-500">Every mark and unmark</div>
                            <ul className="space-y-1 text-xs" data-testid="known-red-events">
                                {known_red_events.map((e, i) => (
                                    <li key={i}>
                                        {e.created_at} <span className="font-mono">{e.action}</span> test-{e.test_id} against {e.finding_id} by {e.actor}: {e.reason}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    )}
                </div>
            </Card>

            <Card className="mt-4" data-testid="findings-list">
                <div className="p-4">
                    <h2 className="mb-2 font-semibold">Recorded findings</h2>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Id</Table.Cell>
                                <Table.Cell header>Package</Table.Cell>
                                <Table.Cell header>Cause</Table.Cell>
                                <Table.Cell header>Gap</Table.Cell>
                                <Table.Cell header>Failures it explains</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {findings.map((f) => (
                                <Table.Row key={f.id} data-finding={f.id}>
                                    <Table.Cell className="font-mono">{f.id}</Table.Cell>
                                    <Table.Cell className="font-mono">{f.package}</Table.Cell>
                                    <Table.Cell>
                                        <Badge color={causeTone(f.cause)} variant="soft" size="sm">
                                            {f.cause.replaceAll('_', ' ')}
                                        </Badge>
                                    </Table.Cell>
                                    <Table.Cell>{f.gap}</Table.Cell>
                                    <Table.Cell className="font-mono">
                                        {f.checks.length === 0 ? '-' : f.checks.map((c) => `${c.check}${c.detail ? ` [${c.detail.join(', ')}]` : ''}`).join('; ')}
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </div>
            </Card>

            {markdown && (
                <Card className="mt-4" data-testid="findings-doc">
                    <Accordion>
                        <Accordion.Item value="doc">
                            <Accordion.Trigger className="px-4 py-3 font-semibold">The local findings, in full</Accordion.Trigger>
                            <Accordion.Content>
                                <div className="px-4 pb-4">
                                    <ContentRenderer value={markdown} format="markdown" sanitize={CHAT_CONTENT_POLICY} className="text-sm" />
                                </div>
                            </Accordion.Content>
                        </Accordion.Item>
                    </Accordion>
                </Card>
            )}
        </LabChrome>
    );
}
