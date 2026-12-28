import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';

/**
 * Records > Storage: the lab's garbage collection (App\Lab\Gc\LabGc, `lab:gc`).
 * The drive's free space against the guard, usage by category, the latest dry
 * run (what the next sweep would remove, what it keeps and why), and every
 * sweep with each path it removed, kept or failed. The page reads; sweeping is
 * the command and the scheduler.
 */

type Category = 'cache' | 'temp' | 'run';

type Item = {
    category: Category;
    kind: string;
    path: string | null;
    run_id?: number | null;
    test_id?: number;
    bytes?: number;
    files?: number;
    why?: string;
    result?: 'removed' | 'kept' | 'failed';
    error?: string | null;
};

type Report = {
    id: number;
    mode: 'dry-run' | 'daily' | 'manual' | 'urgent';
    status: 'running' | 'ok' | 'partial' | 'failed';
    started_at: string;
    finished_at: string | null;
    freed_bytes: number;
    actor: string | null;
    disk_free_before: number | null;
    disk_free_after: number | null;
    remove?: Item[];
    keep?: Item[];
    done?: Item[];
    errors?: string[];
    usage?: { category: string; bytes: number; files: number }[];
    totals?: Record<Category, { items: number; bytes: number }>;
    counts?: Record<Category, { removed: number; kept: number; failed: number; bytes: number }>;
};

type Settings = {
    keep_latest_runs: number;
    run_retention_days: number;
    cache_idle_days: number;
    temp_age_hours: number;
    guard_free_gb: number;
    urgent_cooldown_minutes: number;
};

type Props = {
    disk: { path: string; free: number | null; total: number | null; threshold: number; below: boolean | null };
    settings: Settings;
    urgentSettings: Settings;
    categories: Record<Category, string>;
    report: Report | null;
    previewStale: boolean;
    sweeps: Report[];
    needs: { kind: string; text: string; href: string }[];
};

const size = (bytes: number | null | undefined) => {
    if (bytes === null || bytes === undefined) return 'unknown';
    if (bytes < 1024) return `${bytes} B`;
    if (bytes < 1024 ** 2) return `${(bytes / 1024).toFixed(1)} KB`;
    if (bytes < 1024 ** 3) return `${(bytes / 1024 ** 2).toFixed(1)} MB`;
    return `${(bytes / 1024 ** 3).toFixed(2)} GB`;
};

const STATUS_COLOR: Record<Report['status'], 'green' | 'amber' | 'red' | 'zinc'> = { ok: 'green', partial: 'amber', failed: 'red', running: 'zinc' };

function what(item: Item) {
    if (item.category === 'run' && item.run_id) {
        return (
            <Link href={`/runs/${item.run_id}`} className="text-violet-600 hover:underline">
                run #{item.run_id}
            </Link>
        );
    }
    return <span className="font-mono text-xs break-all">{item.path}</span>;
}

function ItemTable({ items, id, showBytes = true }: { items: Item[]; id: string; showBytes?: boolean }) {
    return (
        <Table className="overflow-x-auto" data-testid={id}>
            <Table.Head>
                <Table.Row>
                    <Table.Cell header>Category</Table.Cell>
                    <Table.Cell header>Kind</Table.Cell>
                    <Table.Cell header>What</Table.Cell>
                    {showBytes && <Table.Cell header>Size</Table.Cell>}
                    <Table.Cell header>Why</Table.Cell>
                </Table.Row>
            </Table.Head>
            <Table.Body>
                {items.map((item, i) => (
                    <Table.Row key={`${item.path ?? item.run_id}-${i}`} data-category={item.category} data-result={item.result}>
                        <Table.Cell>
                            <Badge color="zinc" variant="outline" size="sm">
                                {item.category}
                            </Badge>
                        </Table.Cell>
                        <Table.Cell className="text-xs">{item.kind}</Table.Cell>
                        <Table.Cell>{what(item)}</Table.Cell>
                        {showBytes && (
                            <Table.Cell className="whitespace-nowrap text-xs">
                                {size(item.bytes)}
                                {item.files !== undefined && <span className="text-zinc-500"> ({item.files} files)</span>}
                            </Table.Cell>
                        )}
                        <Table.Cell className="text-xs">
                            {item.result && (
                                <Badge color={item.result === 'removed' ? 'green' : item.result === 'failed' ? 'red' : 'amber'} variant="soft" size="sm" className="mr-1">
                                    {item.result}
                                </Badge>
                            )}
                            {item.error ?? item.why}
                        </Table.Cell>
                    </Table.Row>
                ))}
            </Table.Body>
        </Table>
    );
}

export default function Storage({ disk, settings, urgentSettings, categories, report, previewStale, sweeps, needs }: Props) {
    const wouldFree = report?.totals ? Object.values(report.totals).reduce((n, t) => n + t.bytes, 0) : null;
    const usageTotal = report?.usage ? report.usage.reduce((n, u) => n + u.bytes, 0) : 0;
    const lastSweep = sweeps[0] ?? null;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Free on the drive" value={size(disk.free)} tone={disk.below ? 'red' : 'zinc'} />
                    <StickyStat label="Next sweep would free" value={wouldFree === null ? 'no dry run yet' : size(wouldFree)} />
                    <StickyStat label="Last sweep freed" value={lastSweep ? size(lastSweep.freed_bytes) : 'none yet'} />
                </>
            }
        >
            <Head title="Storage" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Storage</h1>
            <PageIntro />

            {needs.length > 0 && (
                <Callout color={disk.below ? 'red' : 'amber'} className="mb-4" data-testid="storage-needs">
                    <ul className="space-y-1 text-sm">
                        {needs.map((n, i) => (
                            <li key={i}>{n.text.charAt(0).toUpperCase() + n.text.slice(1)}.</li>
                        ))}
                    </ul>
                </Callout>
            )}

            <Card className="mb-4 p-4" data-testid="storage-disk">
                <h2 className="mb-2 text-sm font-semibold">The drive and the rules</h2>
                <p className="text-sm">
                    <strong>{size(disk.free)}</strong> free of {size(disk.total)} on the drive holding <code>{disk.path}</code>. Below{' '}
                    <strong>{size(disk.threshold)}</strong> the guard (every ten minutes) runs an urgent sweep.
                </p>
                <ul className="mt-2 list-disc pl-5 text-sm text-zinc-600 dark:text-zinc-300">
                    <li>
                        Never removed: a run a lab certificate cites, a run queued or running, a run a calibration or the judging record holds, and the latest{' '}
                        {settings.keep_latest_runs} runs of every test.
                    </li>
                    <li>
                        Build caches go after {settings.cache_idle_days} days unused (urgent: {urgentSettings.cache_idle_days}), never the current one.
                    </li>
                    <li>
                        Temp and scratch go after {settings.temp_age_hours} hours (urgent: {urgentSettings.temp_age_hours}), never while a build holds its lock.
                    </li>
                    <li>
                        Runs go after {settings.run_retention_days} days (urgent: {urgentSettings.run_retention_days}), through the same delete as{' '}
                        <Link href="/records/deletions" className="text-violet-600 hover:underline">
                            Run deletions
                        </Link>
                        .
                    </li>
                    <li>Nothing outside the lab&rsquo;s storage directory is touched, and no link is followed.</li>
                </ul>
                <p className="mt-2 text-xs text-zinc-500">
                    Commands: <code>php artisan lab:gc --dry-run</code>, <code>php artisan lab:gc</code>, <code>php artisan lab:gc --guard</code>. Limits are
                    settings (<code>lab.gc</code>).
                </p>
            </Card>

            {report === null ? (
                <Callout color="zinc" className="mb-4">
                    No dry run yet. The scheduler runs one every six hours; <code>php artisan lab:gc --dry-run</code> runs one now.
                </Callout>
            ) : (
                <>
                    <Card className="mb-4 p-4" data-testid="storage-usage">
                        <h2 className="mb-1 text-sm font-semibold">Usage by category</h2>
                        <p className="mb-2 text-xs text-zinc-500">
                            Measured by dry run #{report.id} at {report.started_at}. {size(usageTotal)} in the lab&rsquo;s storage.
                        </p>
                        <Table>
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Category</Table.Cell>
                                    <Table.Cell header>Size</Table.Cell>
                                    <Table.Cell header>Files</Table.Cell>
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {(report.usage ?? []).map((u) => (
                                    <Table.Row key={u.category}>
                                        <Table.Cell>{u.category}</Table.Cell>
                                        <Table.Cell>{size(u.bytes)}</Table.Cell>
                                        <Table.Cell>{u.files}</Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    </Card>

                    <Card className="mb-4 p-4" data-testid="storage-next">
                        <h2 className="mb-1 text-sm font-semibold">What the next sweep would remove</h2>
                        {previewStale && (
                            <Callout color="amber" className="mb-2 text-sm">
                                A sweep has run since this dry run, so some of this is already gone. The next dry run refreshes it.
                            </Callout>
                        )}
                        <div className="mb-2 flex flex-wrap gap-2">
                            {(Object.keys(categories) as Category[]).map((c) => (
                                <Badge key={c} color="zinc" variant="soft">
                                    {categories[c]}: {report.totals?.[c]?.items ?? 0} ({size(report.totals?.[c]?.bytes ?? 0)})
                                </Badge>
                            ))}
                        </div>
                        {(report.errors ?? []).length > 0 && (
                            <Callout color="red" className="mb-2 text-sm">
                                {(report.errors ?? []).map((e, i) => (
                                    <div key={i}>{e}</div>
                                ))}
                            </Callout>
                        )}
                        {(report.remove ?? []).length === 0 ? (
                            <p className="text-sm text-zinc-500">Nothing: everything in the lab&rsquo;s storage is inside its limits.</p>
                        ) : (
                            <ItemTable items={report.remove ?? []} id="storage-remove" />
                        )}
                        <Accordion type="multiple" className="mt-2">
                            <Accordion.Item value="kept">
                                <Accordion.Trigger className="text-sm">Kept, and why ({(report.keep ?? []).length})</Accordion.Trigger>
                                <Accordion.Content>
                                    <ItemTable items={report.keep ?? []} id="storage-keep" showBytes={false} />
                                </Accordion.Content>
                            </Accordion.Item>
                        </Accordion>
                    </Card>
                </>
            )}

            <Card className="p-4" data-testid="storage-sweeps">
                <h2 className="mb-2 text-sm font-semibold">Sweeps</h2>
                {sweeps.length === 0 ? (
                    <p className="text-sm text-zinc-500">No sweep has run yet.</p>
                ) : (
                    <Accordion type="multiple">
                        {sweeps.map((s) => (
                            <Accordion.Item key={s.id} value={`sweep-${s.id}`}>
                                <Accordion.Trigger className="text-sm">
                                    <span className="flex flex-wrap items-center gap-2">
                                        <span>#{s.id}</span>
                                        <Badge color="zinc" variant="outline" size="sm">
                                            {s.mode}
                                        </Badge>
                                        <Badge color={STATUS_COLOR[s.status]} variant="soft" size="sm">
                                            {s.status}
                                        </Badge>
                                        <span>freed {size(s.freed_bytes)}</span>
                                        <span className="text-xs text-zinc-500">{s.started_at}</span>
                                    </span>
                                </Accordion.Trigger>
                                <Accordion.Content>
                                    <p className="mb-2 text-xs text-zinc-500">
                                        {s.actor ?? 'unknown'}; free before {size(s.disk_free_before)}, after {size(s.disk_free_after)}.{' '}
                                        {s.counts &&
                                            (Object.keys(s.counts) as Category[])
                                                .map((c) => `${c}: ${s.counts![c].removed} removed, ${s.counts![c].kept} kept, ${s.counts![c].failed} failed`)
                                                .join('; ')}
                                    </p>
                                    {(s.errors ?? []).length > 0 && (
                                        <Callout color="red" className="mb-2 text-sm">
                                            {(s.errors ?? []).map((e, i) => (
                                                <div key={i}>{e}</div>
                                            ))}
                                        </Callout>
                                    )}
                                    {(s.done ?? []).length > 0 ? <ItemTable items={s.done ?? []} id={`sweep-${s.id}-done`} /> : <p className="text-sm">Nothing to remove.</p>}
                                </Accordion.Content>
                            </Accordion.Item>
                        ))}
                    </Accordion>
                )}
            </Card>
        </LabChrome>
    );
}
