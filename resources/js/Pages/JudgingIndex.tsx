import { Head, Link } from '@inertiajs/react';
import { Accordion, Badge, Callout, Card, Table } from '@particle-academy/react-fancy';
import { PageIntro } from '@/components/PageIntro';
import { CodeName, CodeNames, Term } from '@/components/Term';
import { CalibrationHistoryChart } from '@/lab/CalibrationHistoryChart';
import { GateReading, type GateReadingData } from '@/lab/GateReading';
import { LabChrome, StickyStat } from '@/lab/LabChrome';

/**
 * Website-quality judging: what the judge calibrations have concluded so far,
 * their history as a chart, and a card per calibration that leads with one
 * plain sentence (App\Lab\Judging\CalibrationOutcomes). The technical detail
 * (agreement tables, approval ids, the family rule) sits behind "Details".
 * Read-only: calibrations and scoring run from commands, where paid work needs
 * the owner's approval.
 *
 * Owner, 2026-11-15: he could not tell what the cards meant or whether he had
 * to do anything; "Stopped" everywhere read as something still wrong; and
 * "Gates: not passing" on every scoring point read as everything broken, when
 * most of those sites have a flaw planted on purpose.
 */

type Metric = {
    agreement: number | null;
    raw_exact?: number | null;
    raw_within_step?: number | null;
    repeat_sd: number | null;
    detection: number | null;
    detection_n: number;
    false_drop: number | null;
    false_drop_n: number;
    cost_usd_per_call: number | null;
    units: number;
};
type Selection = { selected: string | null; cost_usd_per_call: number | null; noise_floor: number | null; cleared: string[]; failed: Record<string, string[]>; note: string };
type Outcome = { ended: string; ended_label: string; tone: string; followed_by: number | null; resumed: boolean; verdict: string; needs_owner: { kind: string; action: string } | null };
type Calibration = {
    id: number;
    state: string;
    gateway: string;
    judges: Record<string, string>;
    judge_names: Record<string, string>;
    reference_panel: string[];
    variants: string[];
    criteria: string[] | null;
    repeats: number;
    point_ids: number[];
    approval_question: string | null;
    approval_answer: string | null;
    cap_usd: number | null;
    spent_usd: number;
    own_spent_usd: number;
    family_rule: { granularity: string; decided: string | null; judge_families?: Record<string, string> } | null;
    thresholds: { agreement: number; repeat_sd: number; detection: number; false_drop: number };
    metrics: Record<string, Record<string, Metric>>;
    panel: Record<string, { alpha: number | null; raw_pairwise_exact: number | null; units: number; statistic: string }> | null;
    plan: { calls: number; estimate_usd: number } | null;
    selection: Record<string, Selection> | null;
    error: string | null;
    resumes_id: number | null;
    arm: string | null;
    rubric_version: number | null;
    created_at: string;
    finished_at: string | null;
    outcome: Outcome;
};
type Reading = GateReadingData;
type Point = {
    id: number;
    kind: string;
    brief: string;
    lane_id: number | null;
    round: number;
    defect: string | null;
    defect_label: string | null;
    done: boolean;
    not_passing: string[];
    reading: Reading;
    created_at: string;
};
type Labels = { criteria: Record<string, string>; gates: Record<string, string> };
type Summary = { answer: string; running: number[]; activity: string };
type BadgeColor = 'green' | 'amber' | 'red' | 'zinc' | 'blue';

const f = (n: number | null | undefined, d = 3) => (n === null || n === undefined ? '-' : n.toFixed(d));
const tone = (t: string): BadgeColor => (['green', 'amber', 'red', 'zinc', 'blue'].includes(t) ? (t as BadgeColor) : 'zinc');

/**
 * The calibration at a glance, behind Details: what it decided, how much the
 * panel agreed with itself, the best single judge, and what it cost.
 */
function Headline({ c, labels }: { c: Calibration; labels: Labels }) {
    const rows = Object.entries(c.metrics).flatMap(([judge, byC]) => Object.entries(byC).map(([crit, m]) => ({ judge, crit, m })));
    const best = rows.filter((r) => r.m.agreement !== null).sort((a, b) => (b.m.agreement ?? 0) - (a.m.agreement ?? 0))[0];
    const selection = Object.entries(c.selection ?? {});
    const adopted = selection.filter(([, s]) => s.selected);
    const panel = Object.entries(c.panel ?? {})[0];
    const name = (j: string) => c.judge_names[j] ?? j;

    return (
        <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-md bg-zinc-50 px-3 py-2 dark:bg-zinc-900" data-testid={`calibration-${c.id}-headline`}>
            <StickyStat
                label="Decision"
                value={
                    selection.length === 0
                        ? 'none yet'
                        : adopted.length > 0
                          ? adopted.map(([crit, s]) => `${labels.criteria[crit] ?? crit}: ${name(s.selected ?? '')}`).join(', ')
                          : 'no judge passed'
                }
                tone={adopted.length > 0 ? 'green' : selection.length > 0 ? 'red' : 'zinc'}
            />
            {panel && (
                <StickyStat
                    label={`Panel agreeing with itself (${labels.criteria[panel[0]] ?? panel[0]})`}
                    value={f(panel[1].alpha, 2)}
                    tone={(panel[1].alpha ?? 0) >= 0.667 ? 'green' : 'red'}
                    title={`${panel[1].statistic}. 1 is perfect, 0 is chance; below 0.667 the panel is too unsure for its score to count.`}
                />
            )}
            {best && (
                <StickyStat
                    label="Best single judge's agreement"
                    value={`${f(best.m.agreement, 2)} (${name(best.judge)})`}
                    tone={(best.m.agreement ?? 0) >= c.thresholds.agreement ? 'green' : 'amber'}
                    title={`Cohen's kappa against the reference panel; pass line ${c.thresholds.agreement}. Exact match ${f(best.m.raw_exact, 2)}, within a step ${f(best.m.raw_within_step, 2)}.`}
                />
            )}
            {best && (
                <StickyStat
                    label="Flaws noticed / false alarms"
                    value={`${f(best.m.detection, 2)} / ${f(best.m.false_drop, 2)}`}
                    title={`n=${best.m.detection_n} / n=${best.m.false_drop_n}, for ${name(best.judge)}`}
                />
            )}
            {c.cap_usd !== null && <StickyStat label="Spend under this approval" value={`$${c.spent_usd.toFixed(2)} of $${c.cap_usd.toFixed(2)}`} tone="amber" />}
        </div>
    );
}

function CalibrationDetails({ c, labels }: { c: Calibration; labels: Labels }) {
    const name = (j: string) => c.judge_names[j] ?? j;

    return (
        <div className="space-y-3 pt-2">
            <Headline c={c} labels={labels} />
            <div className="text-xs text-zinc-600 dark:text-zinc-400">
                Qualities tested: {c.criteria ? <CodeNames codes={c.criteria} names={labels.criteria} /> : 'all'} · instruction variants {c.variants.join(', ')} · each
                site scored {c.repeats} times · <Term k="scoringPoint">sites scored</Term>{' '}
                <span className="inline-flex flex-wrap gap-1" data-testid={`calibration-${c.id}-points`}>
                    {c.point_ids.map((id) => (
                        <Link key={id} href={`/judging/points/${id}`} className="font-mono text-violet-600 hover:underline">
                            {id}
                        </Link>
                    ))}
                </span>
            </div>
            <div className="text-xs text-zinc-600 dark:text-zinc-400">
                Judges: {Object.entries(c.judges).map(([id, m]) => `${name(id)} (${m})`).join(', ')}; <Term k="referencePanel">reference panel</Term>{' '}
                {c.reference_panel.map(name).join(', ')}
            </div>
            {c.approval_question && (
                <div className="text-xs text-zinc-600 dark:text-zinc-400" data-testid={`calibration-${c.id}-spend`}>
                    Spent under this approval <span className="font-mono">${c.spent_usd.toFixed(4)}</span> of the approved cap{' '}
                    <span className="font-mono">${f(c.cap_usd, 2)}</span>, of which this calibration <span className="font-mono">${c.own_spent_usd.toFixed(4)}</span>
                    {c.plan && <> (planned worst case ${c.plan.estimate_usd.toFixed(4)}, {c.plan.calls} calls)</>}. <Term k="approval">Owner approval</Term>{' '}
                    <span className="font-mono">{c.approval_question}</span>, answer <span className="font-mono">{c.approval_answer}</span>.
                </div>
            )}
            {c.error && (
                <Callout color="zinc" data-testid={`calibration-${c.id}-error`}>
                    <span className="font-medium">What the agent recorded when it stopped: </span>
                    {c.error}
                </Callout>
            )}
            {c.family_rule && (
                <div className="text-xs text-zinc-500">
                    <Term k="familyRule">Independence rule</Term>: {c.family_rule.granularity}
                    {c.family_rule.decided ? ` (${c.family_rule.decided})` : ''}
                </div>
            )}

            <Table className="overflow-x-auto text-xs">
                <Table.Head>
                    <Table.Row>
                        <Table.Cell header>Judge</Table.Cell>
                        <Table.Cell header>Quality</Table.Cell>
                        <Table.Cell header>
                            <Term k="agreement">Agreement</Term> (pass &ge; {c.thresholds.agreement})
                        </Table.Cell>
                        <Table.Cell header>
                            <Term k="exactMatch">Exact / within a step</Term>
                        </Table.Cell>
                        <Table.Cell header>
                            <Term k="repeatSd">Steadiness</Term> (pass &le; {c.thresholds.repeat_sd})
                        </Table.Cell>
                        <Table.Cell header>
                            <Term k="detection">Flaws noticed</Term> (pass &ge; {c.thresholds.detection})
                        </Table.Cell>
                        <Table.Cell header>
                            <Term k="falseDrops">False alarms</Term> (pass &le; {c.thresholds.false_drop})
                        </Table.Cell>
                        <Table.Cell header>$ per call</Table.Cell>
                    </Table.Row>
                </Table.Head>
                <Table.Body>
                    {Object.entries(c.metrics).flatMap(([judge, byC]) =>
                        Object.entries(byC).map(([crit, m]) => (
                            <Table.Row key={`${judge}-${crit}`} data-judge={judge} data-criterion={crit}>
                                <Table.Cell>{name(judge)}</Table.Cell>
                                <Table.Cell>
                                    <CodeName code={crit} names={labels.criteria} />
                                </Table.Cell>
                                <Table.Cell className="font-mono">{f(m.agreement)}</Table.Cell>
                                <Table.Cell className="font-mono">
                                    {f(m.raw_exact)} / {f(m.raw_within_step)}
                                </Table.Cell>
                                <Table.Cell className="font-mono">{f(m.repeat_sd)}</Table.Cell>
                                <Table.Cell className="font-mono">
                                    {f(m.detection)} <span className="text-zinc-400">n={m.detection_n}</span>
                                </Table.Cell>
                                <Table.Cell className="font-mono">
                                    {f(m.false_drop)} <span className="text-zinc-400">n={m.false_drop_n}</span>
                                </Table.Cell>
                                <Table.Cell className="font-mono">{f(m.cost_usd_per_call, 5)}</Table.Cell>
                            </Table.Row>
                        )),
                    )}
                </Table.Body>
            </Table>

            {Object.entries(c.panel ?? {}).map(([crit, p]) => (
                <div key={crit} className="text-xs text-zinc-600 dark:text-zinc-400" data-testid={`calibration-${c.id}-panel-${crit}`}>
                    <Term k="panelAgreement">How much the reference judges agreed with each other</Term> on <CodeName code={crit} names={labels.criteria} />:{' '}
                    <span className="font-mono">{f(p.alpha)}</span>, exact matches between pairs <span className="font-mono">{f(p.raw_pairwise_exact)}</span> over{' '}
                    {p.units} scores ({p.statistic}).
                </div>
            ))}
            {c.selection && (
                <div className="space-y-1" data-testid={`calibration-${c.id}-selection`}>
                    {Object.entries(c.selection).map(([crit, s]) => (
                        <div key={crit} className="text-sm" data-criterion={crit} data-selected={s.selected ?? ''}>
                            <CodeName code={crit} names={labels.criteria} />{' '}
                            {s.selected ? (
                                <Badge color="green" variant="soft">
                                    {name(s.selected)} takes over
                                </Badge>
                            ) : (
                                <Badge color="amber" variant="soft">
                                    no judge passed
                                </Badge>
                            )}{' '}
                            <span className="text-xs text-zinc-500">
                                {s.note}
                                {Object.entries(s.failed).map(([j, why]) => ` | ${name(j)}: ${why.join('; ')}`)}
                            </span>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

export default function JudgingIndex({ calibrations, points, labels, summary }: { calibrations: Calibration[]; points: Point[]; labels: Labels; summary: Summary }) {
    const latest = calibrations[0];
    const endings = calibrations.reduce<Record<string, number>>((acc, c) => ({ ...acc, [c.outcome.ended_label]: (acc[c.outcome.ended_label] ?? 0) + 1 }), {});
    const waiting = calibrations.filter((c) => c.outcome.needs_owner !== null);

    return (
        <LabChrome
            stats={
                <>
                    <StickyStat label="Calibrations" value={String(calibrations.length)} />
                    <StickyStat label="Running now" value={String(summary.running.length)} tone={summary.running.length > 0 ? 'amber' : 'zinc'} />
                    <StickyStat label="Latest points" value={String(points.length)} title="The newest 40 at most; every point is on /judging/points" />
                    {latest?.cap_usd != null && <StickyStat label="Latest spend" value={`$${latest.spent_usd.toFixed(2)} of $${latest.cap_usd.toFixed(2)}`} tone="amber" />}
                </>
            }
        >
            <Head title="Website-quality judging" />
            <h1 className="mb-1 text-xl font-semibold text-zinc-900 dark:text-zinc-100">Website-quality judging</h1>
            <PageIntro className="mb-2" />
            <p className="mb-4 text-sm">
                <Link href="/judging/catalog" className="text-violet-600 hover:underline" id="judging-catalog-link">
                    What the judges score against: qualities, checklists and planted flaws
                </Link>
            </p>

            <Card className="mb-4" data-testid="judging-summary">
                <div className="space-y-2 p-4">
                    <div className="text-base font-semibold text-zinc-900 dark:text-zinc-100" data-testid="judging-answer">
                        {summary.answer}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-sm text-zinc-600 dark:text-zinc-300" data-testid="judging-activity">
                        <Badge color={summary.running.length > 0 ? 'blue' : 'zinc'} variant="soft">
                            {summary.running.length > 0 ? 'in progress' : 'nothing running'}
                        </Badge>
                        {summary.activity}
                    </div>
                    {calibrations.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 text-xs text-zinc-500" data-testid="judging-endings">
                            How they ended:
                            {Object.entries(endings).map(([label, n]) => (
                                <Badge key={label} color="zinc" variant="outline" size="sm">
                                    {label}: {n}
                                </Badge>
                            ))}
                        </div>
                    )}
                    {waiting.length > 0 && (
                        <Callout color="amber" data-testid="judging-waiting">
                            Waiting for you: {waiting.map((c) => c.outcome.needs_owner?.action).join('; ')}.
                        </Callout>
                    )}
                    <p className="text-xs text-zinc-500">
                        A <Term k="calibration">calibration</Term> tests whether one cheaper AI judge scores a quality as reliably as the full{' '}
                        <Term k="referencePanel">reference panel</Term>. Until one passes, the panel does all the scoring.
                    </p>
                </div>
            </Card>

            <CalibrationHistoryChart calibrations={calibrations} criteria={labels.criteria} />

            {calibrations.length === 0 && <Callout color="zinc">No calibration yet: <code>judging:matrix</code>.</Callout>}

            <div className="space-y-4">
                {calibrations.map((c) => (
                    <Card key={c.id} data-testid={`calibration-${c.id}`} data-state={c.state} data-ended={c.outcome.ended} id={`calibration-${c.id}`}>
                        <div className="space-y-2 p-4">
                            <div className="flex flex-wrap items-center gap-2">
                                <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">Calibration {c.id}</h2>
                                <Badge color={tone(c.outcome.tone)} variant="soft" data-testid={`calibration-${c.id}-ended`}>
                                    {c.outcome.ended_label}
                                </Badge>
                                {c.gateway === 'harness' && (
                                    <Badge color="violet" variant="soft">
                                        paid
                                    </Badge>
                                )}
                                {c.arm && (
                                    <span data-testid={`calibration-${c.id}-arm`}>
                                        <Badge color="blue" variant="soft">
                                            <Term k="instructions">Scoring instructions {c.arm}</Term>
                                        </Badge>
                                    </span>
                                )}
                                <span className="text-xs text-zinc-500">
                                    {c.created_at}
                                    {c.criteria && (
                                        <>
                                            {' '}· tested <CodeNames codes={c.criteria} names={labels.criteria} />
                                        </>
                                    )}
                                </span>
                            </div>
                            <p className="text-sm font-medium text-zinc-800 dark:text-zinc-100" data-testid={`calibration-${c.id}-verdict`}>
                                {c.outcome.verdict}
                            </p>
                            <Accordion type="multiple">
                                <Accordion.Item value={`details-${c.id}`}>
                                    <Accordion.Trigger className="py-1 text-xs uppercase tracking-wide text-zinc-500">
                                        Details
                                    </Accordion.Trigger>
                                    <Accordion.Content>
                                        <CalibrationDetails c={c} labels={labels} />
                                    </Accordion.Content>
                                </Accordion.Item>
                            </Accordion>
                        </div>
                    </Card>
                ))}
            </div>

            <Card className="mt-6" data-testid="judging-points">
                <div className="p-4">
                    <div className="mb-1 flex flex-wrap items-baseline gap-3">
                        <h2 className="font-semibold text-zinc-900 dark:text-zinc-100">
                            <Term k="scoringPoint">Sites the judges scored</Term>
                        </h2>
                        <span className="text-xs text-zinc-500">the latest {points.length}</span>
                        <Link href="/judging/points" className="text-sm text-violet-600 hover:underline" id="judging-all-points">
                            Every point
                        </Link>
                    </div>
                    <p className="mb-2 text-xs text-zinc-500" data-testid="judging-points-note">
                        Most of these sites have a <Term k="plantedFlaw">flaw planted on purpose</Term>, so a failed <Term k="gate">automatic check</Term> can be
                        exactly the expected result: green means the checks behaved as expected, and only a surprise is flagged.
                    </p>
                    <Table className="overflow-x-auto text-xs">
                        <Table.Head>
                            <Table.Row>
                                <Table.Cell header>#</Table.Cell>
                                <Table.Cell header>Site</Table.Cell>
                                <Table.Cell header>Brief</Table.Cell>
                                <Table.Cell header>Automatic checks</Table.Cell>
                            </Table.Row>
                        </Table.Head>
                        <Table.Body>
                            {points.map((p) => (
                                <Table.Row key={p.id} data-point={p.id}>
                                    <Table.Cell>
                                        <Link href={`/judging/points/${p.id}`} className="font-mono text-violet-600 hover:underline" id={`judging-point-${p.id}`}>
                                            {p.id}
                                        </Link>
                                    </Table.Cell>
                                    <Table.Cell>
                                        {p.kind === 'lane' && p.lane_id !== null ? (
                                            <Link href={`/judging/lanes/${p.lane_id}`} className="text-violet-600">
                                                built site (lane {p.lane_id}, round {p.round})
                                            </Link>
                                        ) : p.kind === 'defect' ? (
                                            <span title={p.defect ?? ''}>planted flaw: {p.defect_label}</span>
                                        ) : (
                                            'clean site, no flaw'
                                        )}
                                    </Table.Cell>
                                    <Table.Cell className="font-mono">{p.brief}</Table.Cell>
                                    <Table.Cell>
                                        <GateReading reading={p.reading} gateNames={labels.gates} />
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
