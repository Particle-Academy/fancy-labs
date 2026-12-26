import { Head, Link, router, usePage } from '@inertiajs/react';
import { Badge, Button, Callout, Card, CheckboxGroup, Input, Progress, Select, Table, Text } from '@particle-academy/react-fancy';
import { useState } from 'react';
import { PageIntro } from '@/components/PageIntro';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { BurnChart, SpendOverTimeChart } from '@/lab/SpendChartPanels';
import type { SpendSeries } from '@/lab/spendCharts';

/**
 * Spend: every paid model call the lab made (App\Lab\Spend), the budgets that
 * cap them, and the alert levels on those budgets (owner, 2026-11-15).
 *
 * Every change here is the same change `lab:budget` and `lab:alert` make, and
 * is recorded with who made it and from where. Nothing on this page spends.
 */

type Match = { labs: string[]; kinds: string[]; purposes: string[]; models: string[] };
type Budget = {
    id: number;
    name: string;
    cap_usd: number;
    period: string;
    period_label: string;
    match: Match;
    approval: string | null;
    note: string | null;
    created_by: string;
    created_via: string;
    created_at: string;
    archived_at: string | null;
    archived_by: string | null;
    spent_usd: number;
    pending_usd: number;
    used_percent: number | null;
};
type Alert = {
    id: number;
    budget_id: number | null;
    budget: string | null;
    period_label: string;
    mode: 'percent' | 'amount';
    threshold: number;
    limit_usd: number | null;
    spent_usd: number;
    created_by: string;
    created_via: string;
    created_at: string;
    removed_at: string | null;
    removed_by: string | null;
    fired_this_period: boolean;
    fired_at: string | null;
};
type Firing = {
    id: number;
    alert_id: number;
    budget: string | null;
    mode: 'percent' | 'amount';
    threshold: number;
    period_key: string;
    spent_usd: number;
    limit_usd: number;
    fired_at: string;
    acknowledged_at: string | null;
    acknowledged_by: string | null;
};
type Call = {
    id: number;
    at: string;
    lab: string | null;
    kind: string | null;
    purpose: string;
    model: string;
    run_id: number | null;
    lane_id: number | null;
    test_id: number | null;
    cost_usd: number | null;
    reserved_usd: number | null;
    approval: string | null;
    budget: string | null;
    source: string;
};
type Spend = {
    totals: { all: number; month: number; today: number; reserved: number; unpriced: number; calls: number; unlinked: number; backfilled: number };
    series: SpendSeries;
    recent: Call[];
    budgets: Budget[];
    alerts: Alert[];
    firings: Firing[];
    backfill: null | {
        ran_at: string;
        attributed: number;
        documents: Record<string, number>;
        unbooked_model_lanes: Record<string, number>;
    };
    options: { periods: string[]; labs: string[]; kinds: string[]; models: string[] };
};

const usd = (v: number | null) => (v === null ? 'unpriced' : `$${v.toFixed(v !== 0 && Math.abs(v) < 1 ? 4 : 2)}`);
const level = (a: { mode: string; threshold: number }) => (a.mode === 'percent' ? `${a.threshold}%` : `$${a.threshold.toFixed(2)}`);
const describe = (m: Match) => {
    const parts = (Object.entries(m) as [string, string[]][]).filter(([, v]) => v.length > 0).map(([k, v]) => `${k}: ${v.join(', ')}`);
    return parts.length === 0 ? 'every paid call' : parts.join('; ');
};
const list = (s: string) =>
    s
        .split(',')
        .map((x) => x.trim())
        .filter((x) => x !== '');

export default function SpendPage({ spend }: { spend: Spend }) {
    const errors = (usePage().props as { errors?: Record<string, string> }).errors ?? {};
    const [by, setBy] = useState<'kind' | 'model'>('kind');
    const t = spend.totals;
    const active = spend.budgets.filter((b) => b.archived_at === null);
    const unacknowledged = spend.firings.filter((f) => f.acknowledged_at === null);

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="This month" value={usd(t.month)} />
                    <StickyStat label="Today" value={usd(t.today)} />
                    <StickyStat label="All time" value={usd(t.all)} />
                    <StickyStat label="Reserved now" value={usd(t.reserved)} title="Held for calls still in flight; never counted twice with what they then cost." />
                    <StickyStat label="Unpriced calls" value={String(t.unpriced)} tone={t.unpriced > 0 ? 'amber' : 'zinc'} />
                    <StickyStat label="Alerts to look at" value={String(unacknowledged.length)} tone={unacknowledged.length > 0 ? 'amber' : 'green'} />
                </>
            }
        >
            <Head title="Spend" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Spend</h1>
            <PageIntro />
            <p className="mb-4 text-sm text-zinc-500">
                Every paid model call the lab makes, from sites, documents, judging, critics, calibrations and Charlotte, with its real cost from the tokens
                the provider reported. A call that would take a matching budget past its cap is refused before it runs. The same changes as{' '}
                <code>lab:budget</code>, <code>lab:alert</code> and <code>lab:spend</code>.
            </p>

            {errors.spend && (
                <Callout color="red" className="mb-4" data-testid="spend-error">
                    {errors.spend}
                </Callout>
            )}
            {t.unlinked > 0 && (
                <Callout color="zinc" className="mb-4" data-testid="spend-unlinked">
                    {t.unlinked} of {t.calls} recorded calls name neither an approval nor a budget. Site runs before a budget existed are the usual reason: add a
                    budget that matches them and every new call is linked to it.
                </Callout>
            )}

            <Card className="mb-4">
                <Card.Body>
                    <div className="mb-2 flex flex-wrap items-end justify-between gap-3">
                        <div>
                            <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">Spend over time</h2>
                            <Text size="xs" color="muted">
                                Settled real cost per day, the last {spend.series.days.length} days.
                            </Text>
                        </div>
                        <div className="w-48">
                            <Select
                                id="spend-chart-by"
                                label="Split by"
                                value={by}
                                onValueChange={(v) => setBy(v === 'model' ? 'model' : 'kind')}
                                list={[
                                    { value: 'kind', label: 'What it was for' },
                                    { value: 'model', label: 'Model' },
                                ]}
                            />
                        </div>
                    </div>
                    <SpendOverTimeChart series={spend.series} by={by} />
                </Card.Body>
            </Card>

            <Card className="mb-4" id="budgets">
                <Card.Body className="space-y-4">
                    <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">Budgets</h2>
                    {active.length === 0 ? (
                        <Callout color="zinc" data-testid="spend-no-budgets">
                            No budget yet. Every call is still held to its run&rsquo;s own caps (the sites session and page caps, a judging approval&rsquo;s cap).
                        </Callout>
                    ) : (
                        <BurnChart budgets={spend.budgets} />
                    )}
                    <Table className="overflow-x-auto" data-testid="spend-budgets">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Budget</Table.Cell>
                                <Table.Cell header>Matches</Table.Cell>
                                <Table.Cell header>Used</Table.Cell>
                                <Table.Cell header>Spent / reserved / cap</Table.Cell>
                                <Table.Cell header>Added</Table.Cell>
                                <Table.Cell header>Change</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {spend.budgets.map((b) => (
                                <BudgetRow key={b.id} budget={b} />
                            ))}
                        </Table.Body>
                    </Table>
                    <AddBudget options={spend.options} />
                </Card.Body>
            </Card>

            <Card className="mb-4" id="alerts">
                <Card.Body className="space-y-4">
                    <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">Alert levels</h2>
                    <Text size="sm" color="muted">
                        An alert fires once per period, the first time settled spend reaches its level, and waits in the &ldquo;Needs you?&rdquo; banner until it
                        is acknowledged.
                    </Text>
                    <Table className="overflow-x-auto" data-testid="spend-alerts">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>Watches</Table.Cell>
                                <Table.Cell header>Level</Table.Cell>
                                <Table.Cell header>Fires at</Table.Cell>
                                <Table.Cell header>Spent</Table.Cell>
                                <Table.Cell header>This period</Table.Cell>
                                <Table.Cell header>Added</Table.Cell>
                                <Table.Cell header>Change</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {spend.alerts.map((a) => (
                                <Table.Row key={a.id} data-alert={a.id}>
                                    <Table.Cell>{a.budget === null ? 'Total lab spend' : `Budget "${a.budget}"`}</Table.Cell>
                                    <Table.Cell>{level(a)}</Table.Cell>
                                    <Table.Cell>{a.limit_usd === null ? 'budget archived' : usd(a.limit_usd)}</Table.Cell>
                                    <Table.Cell>
                                        {usd(a.spent_usd)} {a.period_label}
                                    </Table.Cell>
                                    <Table.Cell>
                                        {a.removed_at !== null ? (
                                            <Badge color="zinc" variant="outline" size="sm">
                                                removed by {a.removed_by}
                                            </Badge>
                                        ) : a.fired_this_period ? (
                                            <Badge color="amber" size="sm">
                                                fired {a.fired_at}
                                            </Badge>
                                        ) : (
                                            <Badge color="green" variant="soft" size="sm">
                                                not reached
                                            </Badge>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell>
                                        {a.created_by} ({a.created_via}), {a.created_at}
                                    </Table.Cell>
                                    <Table.Cell>
                                        {a.removed_at === null && (
                                            <Button
                                                id={`spend-alert-remove-${a.id}`}
                                                size="sm"
                                                variant="ghost"
                                                color="red"
                                                onClick={() => window.confirm('Remove this alert? It stays on record.') && router.delete(`/lab/spend/alerts/${a.id}`)}
                                            >
                                                Remove
                                            </Button>
                                        )}
                                    </Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                    <AddAlert budgets={active} />

                    <h3 className="pt-2 font-semibold text-zinc-900 dark:text-zinc-100">Fired</h3>
                    {spend.firings.length === 0 ? (
                        <Text size="sm" color="muted">
                            No alert has fired.
                        </Text>
                    ) : (
                        <Table className="overflow-x-auto" data-testid="spend-firings">
                            <Table.Body>
                                {spend.firings.map((f) => (
                                    <Table.Row key={f.id} id={`alert-firing-${f.id}`}>
                                        <Table.Cell>
                                            {level(f)} on {f.budget === null ? 'total lab spend' : `"${f.budget}"`}
                                        </Table.Cell>
                                        <Table.Cell>{f.period_key}</Table.Cell>
                                        <Table.Cell>
                                            {usd(f.spent_usd)} reached a {usd(f.limit_usd)} level
                                        </Table.Cell>
                                        <Table.Cell>{f.fired_at}</Table.Cell>
                                        <Table.Cell>
                                            {f.acknowledged_at === null ? (
                                                <Button id={`spend-firing-ack-${f.id}`} size="sm" color="violet" onClick={() => router.post(`/lab/spend/firings/${f.id}/acknowledge`)}>
                                                    Acknowledge
                                                </Button>
                                            ) : (
                                                <Text size="xs" color="muted">
                                                    acknowledged by {f.acknowledged_by}, {f.acknowledged_at}
                                                </Text>
                                            )}
                                        </Table.Cell>
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    )}
                </Card.Body>
            </Card>

            <Card className="mb-4">
                <Card.Body>
                    <h2 className="mb-2 font-semibold text-zinc-900 dark:text-zinc-100">Recent paid calls</h2>
                    <Table className="overflow-x-auto text-sm" data-testid="spend-recent">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>When</Table.Cell>
                                <Table.Cell header>For</Table.Cell>
                                <Table.Cell header>Purpose</Table.Cell>
                                <Table.Cell header>Model</Table.Cell>
                                <Table.Cell header>Run / lane</Table.Cell>
                                <Table.Cell header>Cost</Table.Cell>
                                <Table.Cell header>Reserved</Table.Cell>
                                <Table.Cell header>Under</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {spend.recent.map((c) => (
                                <Table.Row key={c.id} data-call={c.id}>
                                    <Table.Cell>{c.at}</Table.Cell>
                                    <Table.Cell>
                                        {c.kind ?? 'unattributed'}
                                        {c.source === 'backfill' && (
                                            <Badge className="ml-1" color="zinc" variant="outline" size="sm">
                                                backfilled
                                            </Badge>
                                        )}
                                    </Table.Cell>
                                    <Table.Cell>{c.purpose}</Table.Cell>
                                    <Table.Cell>{c.model}</Table.Cell>
                                    <Table.Cell>
                                        {c.run_id !== null ? (
                                            <Link href={`/runs/${c.run_id}`} className="text-violet-600 hover:underline dark:text-violet-400">
                                                run {c.run_id}
                                            </Link>
                                        ) : (
                                            '-'
                                        )}
                                        {c.lane_id !== null && ` / lane ${c.lane_id}`}
                                    </Table.Cell>
                                    <Table.Cell>{usd(c.cost_usd)}</Table.Cell>
                                    <Table.Cell>{c.reserved_usd === null ? '-' : usd(c.reserved_usd)}</Table.Cell>
                                    <Table.Cell>{[c.approval, c.budget && `budget "${c.budget}"`].filter(Boolean).join(', ') || '-'}</Table.Cell>
                                </Table.Row>
                            ))}
                        </Table.Body>
                    </Table>
                </Card.Body>
            </Card>

            {spend.backfill && (
                <Card data-testid="spend-backfill">
                    <Card.Body>
                        <h2 className="mb-1 font-semibold text-zinc-900 dark:text-zinc-100">Backfill</h2>
                        <Text size="sm" color="muted">
                            <code>lab:spend backfill</code>, {spend.backfill.ran_at}: attributed {spend.backfill.attributed} older rows; recovered{' '}
                            {spend.backfill.documents.builds_recovered} document builds and {spend.backfill.documents.rubric_reviews_recovered} rubric reviews (
                            {usd(spend.backfill.documents.recovered_usd)}). Not recoverable: {spend.backfill.documents.builds_unrecoverable} document builds
                            whose lane kept no usage, {spend.backfill.documents.semantic_reviews_unrecoverable} document semantic reviews (their usage was
                            never stored), and {spend.backfill.unbooked_model_lanes.flow ?? 0} flow and {spend.backfill.unbooked_model_lanes.sites ?? 0} site
                            model lanes that recorded no cost anywhere.
                        </Text>
                    </Card.Body>
                </Card>
            )}
        </LabChrome>
    );
}

function BudgetRow({ budget: b }: { budget: Budget }) {
    const [cap, setCap] = useState(String(b.cap_usd));
    const used = b.used_percent ?? 0;

    return (
        <Table.Row data-budget={b.id}>
            <Table.Cell>
                <div className="font-medium">{b.name}</div>
                <Text size="xs" color="muted">
                    {b.period.replace('_', '-')}
                    {b.approval && `, approved ${b.approval}`}
                    {b.archived_at && `, archived by ${b.archived_by}`}
                </Text>
            </Table.Cell>
            <Table.Cell>{describe(b.match)}</Table.Cell>
            <Table.Cell>
                <div className="w-40">
                    <Progress value={Math.min(100, used)} color={used >= 100 ? 'red' : used >= 80 ? 'amber' : 'violet'} aria-label={`${used}% of ${b.name} used`} />
                    <Text size="xs" color="muted">
                        {used}% {b.period_label}
                    </Text>
                </div>
            </Table.Cell>
            <Table.Cell>
                {usd(b.spent_usd)} / {usd(b.pending_usd)} / {usd(b.cap_usd)}
            </Table.Cell>
            <Table.Cell>
                {b.created_by} ({b.created_via})
            </Table.Cell>
            <Table.Cell>
                {b.archived_at === null && (
                    <div className="flex items-end gap-2">
                        <div className="w-24">
                            <Input id={`spend-budget-cap-${b.id}`} label="Cap (USD)" type="number" value={cap} onValueChange={setCap} />
                        </div>
                        <Button id={`spend-budget-recap-${b.id}`} size="sm" onClick={() => router.post(`/lab/spend/budgets/${b.id}/cap`, { cap_usd: cap })}>
                            Set cap
                        </Button>
                        <Button
                            id={`spend-budget-archive-${b.id}`}
                            size="sm"
                            variant="ghost"
                            color="red"
                            onClick={() => window.confirm(`Archive "${b.name}"? It stops refusing calls; it stays on record.`) && router.post(`/lab/spend/budgets/${b.id}/archive`)}
                        >
                            Archive
                        </Button>
                    </div>
                )}
            </Table.Cell>
        </Table.Row>
    );
}

function AddBudget({ options }: { options: Spend['options'] }) {
    const [name, setName] = useState('');
    const [cap, setCap] = useState('');
    const [period, setPeriod] = useState('monthly');
    const [labs, setLabs] = useState<string[]>([]);
    const [kinds, setKinds] = useState<string[]>([]);
    const [purposes, setPurposes] = useState('');
    const [models, setModels] = useState('');
    const [approval, setApproval] = useState('');

    return (
        <div className="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid="spend-add-budget">
            <h3 className="text-sm font-semibold">Add a budget</h3>
            <div className="grid gap-3 sm:grid-cols-4">
                <Input id="spend-budget-name" label="Name" value={name} onValueChange={setName} placeholder="Charlotte quality" />
                <Input id="spend-budget-cap" label="Cap (USD)" type="number" value={cap} onValueChange={setCap} placeholder="20" />
                <Select id="spend-budget-period" label="Period" value={period} onValueChange={setPeriod} list={options.periods.map((p) => ({ value: p, label: p.replace('_', '-') }))} />
                <Input id="spend-budget-approval" label="Approval (optional)" value={approval} onValueChange={setApproval} placeholder="q_..." />
            </div>
            <CheckboxGroup name="spend-budget-labs" data-testid="spend-budget-labs" label="Labs (none = all)" orientation="horizontal" value={labs} onValueChange={setLabs} list={options.labs.map((l) => ({ value: l, label: l }))} />
            <CheckboxGroup name="spend-budget-kinds" data-testid="spend-budget-kinds" label="Kinds (none = all)" orientation="horizontal" value={kinds} onValueChange={setKinds} list={options.kinds.map((k) => ({ value: k, label: k }))} />
            <div className="grid gap-3 sm:grid-cols-2">
                <Input id="spend-budget-purposes" label="Purposes, comma separated (optional)" value={purposes} onValueChange={setPurposes} placeholder="site_build, site_review" />
                <Input id="spend-budget-models" label="Models, comma separated (optional)" value={models} onValueChange={setModels} placeholder="opus" />
            </div>
            <Button
                id="spend-budget-add"
                color="violet"
                disabled={name.trim() === '' || cap === ''}
                onClick={() =>
                    router.post('/lab/spend/budgets', { name, cap_usd: cap, period, labs, kinds, purposes: list(purposes), models: list(models), approval: approval || null })
                }
            >
                Add budget
            </Button>
        </div>
    );
}

function AddAlert({ budgets }: { budgets: Budget[] }) {
    const [target, setTarget] = useState(budgets[0] ? String(budgets[0].id) : 'total');
    const [mode, setMode] = useState<'percent' | 'amount'>(budgets[0] ? 'percent' : 'amount');
    const [threshold, setThreshold] = useState('80');
    const [period, setPeriod] = useState('monthly');
    const total = target === 'total';

    return (
        <div className="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800" data-testid="spend-add-alert">
            <h3 className="text-sm font-semibold">Add an alert</h3>
            <div className="grid gap-3 sm:grid-cols-4">
                <Select
                    id="spend-alert-target"
                    label="Watches"
                    value={target}
                    onValueChange={(v) => {
                        setTarget(v);
                        if (v === 'total') setMode('amount');
                    }}
                    list={[...budgets.map((b) => ({ value: String(b.id), label: `Budget "${b.name}"` })), { value: 'total', label: 'Total lab spend' }]}
                />
                <Select
                    id="spend-alert-mode"
                    label="Level is"
                    value={mode}
                    onValueChange={(v) => setMode(v === 'amount' ? 'amount' : 'percent')}
                    list={total ? [{ value: 'amount', label: 'an amount (USD)' }] : [{ value: 'percent', label: 'a percent of the cap' }, { value: 'amount', label: 'an amount (USD)' }]}
                />
                <Input id="spend-alert-threshold" label={mode === 'percent' ? 'Percent' : 'USD'} type="number" value={threshold} onValueChange={setThreshold} />
                {total && (
                    <Select
                        id="spend-alert-period"
                        label="Period"
                        value={period}
                        onValueChange={setPeriod}
                        list={['daily', 'monthly', 'one_off'].map((p) => ({ value: p, label: p.replace('_', '-') }))}
                    />
                )}
            </div>
            <Button
                id="spend-alert-add"
                color="violet"
                disabled={threshold === ''}
                onClick={() => router.post('/lab/spend/alerts', { budget_id: total ? null : Number(target), mode, threshold, period: total ? period : null })}
            >
                Add alert
            </Button>
        </div>
    );
}
