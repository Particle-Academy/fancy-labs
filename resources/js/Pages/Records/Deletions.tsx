import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * Every deleted run: one audit line per delete, from `lab:run-delete` or the
 * run room's "Delete run" (App\Lab\Lanes\RunDeletion). The run's rows and files
 * are gone; this keeps who removed what, when, and what the run had cost.
 */

type Deletion = {
    id: number;
    run_id: number;
    test_id: number | null;
    lab: string;
    via: 'cli' | 'ui' | 'gc';
    actor: string | null;
    deleted_at: string;
    summary: {
        label: string;
        rows: Record<string, number>;
        files: number;
        bytes: number;
        paths: string[];
        kept_shared: { path: string; why: string }[];
        failed: string[];
        spend_usd: number;
    };
};

const kb = (bytes: number) => (bytes < 1024 ? `${bytes} B` : bytes < 1048576 ? `${(bytes / 1024).toFixed(1)} KB` : `${(bytes / 1048576).toFixed(1)} MB`);

export default function Deletions({ deletions }: { deletions: Deletion[] }) {
    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Runs deleted" value={String(deletions.length)} />
                    <StickyStat label="Files removed" value={String(deletions.reduce((n, d) => n + d.summary.files, 0))} />
                </>
            }
        >
            <Head title="Run deletions" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Run deletions</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                One line per deleted run, from <code>lab:run-delete</code> or a run page&rsquo;s &ldquo;Delete run&rdquo;. A running run, and a run a lab
                certificate cites, are refused and never appear here.
            </p>

            {deletions.length === 0 ? (
                <Callout color="zinc">No run has been deleted.</Callout>
            ) : (
                <Card>
                    <Table className="overflow-x-auto" data-testid="run-deletions">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Run</Table.Cell>
                                <Table.Cell header>Lab</Table.Cell>
                                <Table.Cell header>Via</Table.Cell>
                                <Table.Cell header>Rows</Table.Cell>
                                <Table.Cell header>Files</Table.Cell>
                                <Table.Cell header>Spend kept on record</Table.Cell>
                                <Table.Cell header>Deleted</Table.Cell>
                                <Table.Cell header>What went</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {deletions.map((d) => (
                                <Table.Row key={d.id} data-run-id={d.run_id} data-via={d.via}>
                                    <Table.Cell className="font-medium">{d.summary.label}</Table.Cell>
                                    <Table.Cell>
                                        {d.lab}
                                        {d.test_id !== null && (
                                            <Link href={`/tests/${d.test_id}`} className="ml-1 text-xs text-violet-600 hover:underline">
                                                test #{d.test_id}
                                            </Link>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell>
                                        <Badge color="zinc" variant="outline">{d.via}</Badge>
                                        {d.actor && <div className="text-xs text-zinc-500">{d.actor}</div>}
                                    </Table.Cell>
                                    <Table.Cell>{Object.values(d.summary.rows).reduce((a, b) => a + b, 0)}</Table.Cell>
                                    <Table.Cell>
                                        {d.summary.files} ({kb(d.summary.bytes)})
                                        {d.summary.failed.length > 0 && <Badge color="red" variant="soft" className="ml-1">{d.summary.failed.length} not removed</Badge>}
                                    </Table.Cell>
                                    <Table.Cell className="font-mono text-xs">${d.summary.spend_usd.toFixed(4)}</Table.Cell>
                                    <Table.Cell className="whitespace-nowrap text-xs text-zinc-500">{d.deleted_at}</Table.Cell>
                                    <Table.Cell>
                                        <Accordion type="multiple">
                                            <Accordion.Item value={`d-${d.id}`}>
                                                <Accordion.Trigger className="text-xs">Details</Accordion.Trigger>
                                                <Accordion.Content>
                                                    <ul className="text-xs">
                                                        {Object.entries(d.summary.rows)
                                                            .filter(([, n]) => n > 0)
                                                            .map(([table, n]) => (
                                                                <li key={table}>
                                                                    {n} in <code>{table}</code>
                                                                </li>
                                                            ))}
                                                        {d.summary.paths.map((p) => (
                                                            <li key={p} className="font-mono">{p}</li>
                                                        ))}
                                                        {d.summary.kept_shared.map((s) => (
                                                            <li key={s.path} className="font-mono text-amber-700">kept {s.path}: {s.why}</li>
                                                        ))}
                                                    </ul>
                                                </Accordion.Content>
                                            </Accordion.Item>
                                        </Accordion>
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </Card>
            )}
        </LabChrome>
    );
}
