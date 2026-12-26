import { useState } from 'react';
import { Head, router } from '@inertiajs/react';
import { Badge, Button, Callout, Card, Select, Table, Textarea } from '@particle-academy/react-fancy';
import { postJson, refusalOf } from '@/lab/http';
import { LabChrome, StickyStat } from '@/lab/LabChrome';
import { PageIntro } from '@/components/PageIntro';
import { Term } from '@/components/Term';

/**
 * Website-quality judging for one lane: the three scoring points side by side
 * (DONE, after change-request round 1, after round 2).
 *
 * Each column shows the point's twelve gates, the judge panel's result against
 * that round's target (Q, and every criterion with its agreement), the
 * tester's change request VERBATIM, and the round's toward/away verdict with
 * the numbers it came from. Reading never launches judging: scoring is a
 * command (`judging:score`, `judging:round`), where a paid pass needs the
 * owner's approval. The one action here is submitting a change request.
 */

type Gate = { id: string; name: string; status: 'pass' | 'fail' | 'not_measured' | 'partial'; detail: string };
type Criterion = {
    name: string;
    method: string;
    weight: number;
    score: number | null;
    applicable: boolean;
    alpha: number | null;
    reliable: boolean;
    flags: string[];
    needs_human_review: boolean;
};
type Delta = { delta: number; eps: number; direction: 'up' | 'down' | 'flat'; targeted: boolean };
type RoundResult = {
    sat: number | null;
    fix_rate: number | null;
    a_current: number;
    a_previous_on_current_target: number;
    m: number;
    eps_m: number | null;
    verdict: 'TOWARD' | 'AWAY' | 'NEUTRAL';
    satisfied_with_regressions: boolean;
    deltas: Record<string, Delta>;
    regressions: { gates: string[]; items: string[]; criteria: string[]; total: number };
    trajectory: Record<string, number>;
    params: { mu: number; lambda: number; formula: string };
};
type Column = {
    round: number;
    label: string;
    point: { id: number; gates: Gate[]; done: boolean; items_failing: string[] } | null;
    result: { q: number | null; verdict: string; criteria: Record<string, Criterion>; excluded: string[] } | null;
    change_request: { text: string; tester: string; tester_kind: string; text_sha256: string; items: { id: string; kind: string; text: string; targets: string[] }[] } | null;
    round_result: RoundResult | null;
};
type Props = {
    lane: { id: number; brief: string; builder: string; model: string; status: string };
    columns: Column[];
    next_request: { round: number; open: boolean; why: string | null } | null;
    max_rounds: number;
};

const gateTone = (s: Gate['status']) => (s === 'pass' ? 'green' : s === 'fail' ? 'red' : 'amber');
const verdictTone = (v: string) => (v === 'TOWARD' || v === 'DONE' ? 'green' : v === 'AWAY' || v === 'NOT_DONE' ? 'red' : 'zinc');
const fmt = (n: number | null | undefined, d = 3) => (n === null || n === undefined ? '-' : n.toFixed(d));

export default function Judging({ lane, columns, next_request }: Props) {
    const done = columns[0]?.point?.done ?? false;

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Lane" value={`#${lane.id}`} />
                    <StickyStat label="Brief" value={lane.brief} />
                    <StickyStat label="DONE" value={columns[0]?.point ? (done ? 'yes' : 'no') : 'not collected'} tone={columns[0]?.point ? (done ? 'green' : 'red') : 'zinc'} />
                </>
            }
        >
            <Head title={`Judging: lane ${lane.id}`} />
            <div className="mb-4">
                <h1 className="text-xl font-semibold text-zinc-900 dark:text-zinc-100">Website quality: three scoring points</h1>
                <PageIntro className="mt-1" />
                <p className="mt-1 text-sm text-zinc-500">
                    <Term k="gate">Automatic checks</Term> are pass-or-fail code. Each <Term k="criterion">quality</Term> is the middle score of the
                    judge panel; when the judges <Term k="panelAgreement">disagree too much</Term> (below 0.667), that quality is left out of the overall
                    score and marked for a person to review. Each round is scored against the current version of the site.
                </p>
            </div>

            <div className="grid gap-4 lg:grid-cols-3" data-testid="judging-columns">
                {columns.map((c) => (
                    <JudgingColumn key={c.round} column={c} />
                ))}
            </div>

            {next_request && <ChangeRequestForm laneId={lane.id} next={next_request} />}
        </LabChrome>
    );
}

function JudgingColumn({ column }: { column: Column }) {
    const { point, result, change_request: cr, round_result: rr } = column;

    return (
        <Card data-testid={`judging-round-${column.round}`} data-round={column.round}>
            <div className="space-y-4 p-4">
                <div className="flex items-center justify-between gap-2">
                    <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">{column.label}</h2>
                    {point && (
                        <Badge color={point.done ? 'green' : 'red'} variant="soft">
                            {point.done ? 'DONE' : 'NOT DONE'}
                        </Badge>
                    )}
                </div>

                {cr && (
                    <div data-testid={`judging-request-${column.round}`}>
                        <div className="text-xs uppercase tracking-wide text-zinc-500">
                            Change request ({cr.tester_kind} {cr.tester})
                        </div>
                        <blockquote className="mt-1 whitespace-pre-wrap rounded border-l-2 border-violet-400 bg-zinc-50 p-2 text-sm dark:bg-zinc-900">{cr.text}</blockquote>
                        <ul className="mt-1 space-y-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                            {cr.items.map((i) => (
                                <li key={i.id}>
                                    <span className="font-mono">{i.id}</span> ({i.kind}) {i.text}
                                    {i.targets.length > 0 && <span className="text-zinc-400"> targets {i.targets.join(', ')}</span>}
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                {!point && <Callout color="zinc">Not collected yet: <code>judging:collect --lane --round={column.round}</code> after the builder reports DONE.</Callout>}

                {point && (
                    <div className="flex flex-wrap gap-1" data-testid={`judging-gates-${column.round}`}>
                        {point.gates.map((g) => (
                            <span key={g.id} title={`${g.name}: ${g.detail}`} data-gate={g.id} data-status={g.status}>
                                <Badge color={gateTone(g.status)} variant="soft" size="sm">
                                    {g.id}
                                </Badge>
                            </span>
                        ))}
                    </div>
                )}

                {point && !result && <Callout color="zinc">Not judged yet: <code>judging:score {point.id}</code>.</Callout>}

                {result && (
                    <div>
                        <div className="mb-1 flex items-baseline gap-2">
                            <span className="text-xs uppercase tracking-wide text-zinc-500">Q</span>
                            <span className="font-mono text-lg font-semibold" data-testid={`judging-q-${column.round}`}>
                                {fmt(result.q, 4)}
                            </span>
                            {result.excluded.length > 0 && <span className="text-xs text-amber-600">excluded: {result.excluded.join(', ')}</span>}
                        </div>
                        <Table className="overflow-x-auto text-xs">
                            <Table.Head>
                                <Table.Row>
                                    <Table.Cell header>Criterion</Table.Cell>
                                    <Table.Cell header>Score</Table.Cell>
                                    <Table.Cell header>Alpha</Table.Cell>
                                    {rr && <Table.Cell header>Delta</Table.Cell>}
                                </Table.Row>
                            </Table.Head>
                            <Table.Body>
                                {Object.entries(result.criteria).map(([id, c]) => (
                                    <Table.Row key={id} data-criterion={id} data-reliable={c.reliable ? 'true' : 'false'}>
                                        <Table.Cell>
                                            <span className="font-mono">{id}</span> {c.name}
                                            {c.needs_human_review && c.applicable && (
                                                <Badge color="amber" variant="soft" size="sm" className="ml-1">
                                                    review
                                                </Badge>
                                            )}
                                        </Table.Cell>
                                        <Table.Cell className="font-mono">{c.applicable ? fmt(c.score, 2) : 'n/a'}</Table.Cell>
                                        <Table.Cell className="font-mono">{fmt(c.alpha, 2)}</Table.Cell>
                                        {rr && (
                                            <Table.Cell className="font-mono">
                                                {rr.deltas[id] ? `${rr.deltas[id].delta >= 0 ? '+' : ''}${rr.deltas[id].delta.toFixed(2)} ${rr.deltas[id].direction}` : '-'}
                                            </Table.Cell>
                                        )}
                                    </Table.Row>
                                ))}
                            </Table.Body>
                        </Table>
                    </div>
                )}

                {rr && (
                    <div className="space-y-1 text-sm" data-testid={`judging-round-result-${column.round}`}>
                        <div className="flex items-center gap-2">
                            <Badge color={verdictTone(rr.verdict)} data-verdict={rr.verdict}>
                                {rr.verdict}
                            </Badge>
                            {rr.satisfied_with_regressions && (
                                <Badge color="amber" variant="soft">
                                    satisfied with regressions
                                </Badge>
                            )}
                        </div>
                        <div className="font-mono text-xs text-zinc-600 dark:text-zinc-400">
                            SAT {fmt(rr.sat, 2)} | FIX {fmt(rr.fix_rate, 2)} | A {fmt(rr.a_current)} (was {fmt(rr.a_previous_on_current_target)}) | M {fmt(rr.m)} | eps_M {fmt(rr.eps_m)}
                        </div>
                        <div className="text-xs text-zinc-600 dark:text-zinc-400">
                            Regressions: gates [{rr.regressions.gates.join(', ')}] items [{rr.regressions.items.join(', ')}] criteria [{rr.regressions.criteria.join(', ')}]
                        </div>
                        <div className="text-xs text-zinc-400">
                            {rr.params.formula}, mu {rr.params.mu}, lambda {rr.params.lambda}
                        </div>
                    </div>
                )}
            </div>
        </Card>
    );
}

function ChangeRequestForm({ laneId, next }: { laneId: number; next: { round: number; open: boolean; why: string | null } }) {
    const [testerKind, setTesterKind] = useState('human');
    const [text, setText] = useState('');
    const [items, setItems] = useState('[\n  {"text": "", "targets": ["C6"]}\n]');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const submit = async () => {
        setError(null);
        let parsed: unknown;
        try {
            parsed = JSON.parse(items);
        } catch {
            setError('Acceptance items must be a JSON list.');
            return;
        }
        setBusy(true);
        const answer = await postJson(`/lab/judging/lanes/${laneId}/change-requests`, { round: next.round, tester_kind: testerKind, text, items: parsed });
        setBusy(false);
        if (!answer.ok) {
            setError(refusalOf(answer, 'The change request was refused.'));
            return;
        }
        router.reload();
    };

    return (
        <Card className="mt-6" data-testid="judging-change-request-form">
            <div className="space-y-3 p-4">
                <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">Change request, round {next.round}</h2>
                {!next.open && <Callout color="amber">{next.why}</Callout>}
                <Select
                    id="judging-tester-kind"
                    label="Tester"
                    list={[
                        { value: 'human', label: 'A person (you)' },
                        { value: 'agent', label: 'An agent' },
                    ]}
                    value={testerKind}
                    onValueChange={setTesterKind}
                    disabled={!next.open || busy}
                />
                <Textarea
                    id="judging-request-text"
                    label="The request, stored verbatim"
                    value={text}
                    onValueChange={setText}
                    rows={4}
                    disabled={!next.open || busy}
                />
                <Textarea
                    id="judging-request-items"
                    label="Acceptance items (JSON)"
                    description='Each: {"text", "weight"?, "targets"?: ["C3".."C11"], "predicate"?: {"type": "text_present" | "text_absent" | "route_status", ...}}. With a predicate an item is decided by code; without one, by the panel.'
                    value={items}
                    onValueChange={setItems}
                    rows={5}
                    disabled={!next.open || busy}
                />
                {error && <Callout color="red">{error}</Callout>}
                <Button id="judging-submit-request" onClick={submit} disabled={!next.open || busy || text.trim() === ''}>
                    Record the change request
                </Button>
            </div>
        </Card>
    );
}
