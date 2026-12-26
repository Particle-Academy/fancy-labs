import { Badge, Button, Callout, Card } from '@particle-academy/react-fancy';
import { SiteReservationCharges } from './SiteReservationCharges';
import type { SiteReservationChargeTotals } from './siteReservationChargeText';

type SplitMetrics = { mean: number; build_cost: number };
type Metrics = { dev: SplitMetrics; heldout: SplitMetrics };
type Proposal = {
    kind: 'guide_edit' | 'capability_gap'; evidence_lane_ids: number[]; rationale: string;
    source_quote: string; replacement: string; capability_gap: string;
};
type Pass = {
    id: number; number: number; kind: string; state: string; guide_hash: string;
    package_version: string; package_reference: string; stack_hash: string;
    proposal_number: number; source_proposal_number: number | null; failure_code: string | null;
    proposal: Proposal | null;
    decision: { accepted: boolean | null; reasons: string[]; statistics: Metrics | { baseline: Metrics; candidate: Metrics } | null } | null;
    runs: { id: number; state: string; test_id: number; split: string }[];
};
export type SiteRsiSession = {
    id: string; state: string; build_model: string; review_model: string; accepted_pass_id: number | null;
    spend: {
        total_usd: number; site_build_usd: number; site_review_usd: number; site_improve_usd: number;
        pending_usd: number; unpriced_calls: number; cap_usd: number | null;
        reservation_charges?: SiteReservationChargeTotals;
    };
    passes: Pass[];
};
export type SiteRsiSummary = Pick<SiteRsiSession, 'id' | 'state' | 'build_model'>;

const money = (value: number | null) => value === null ? 'unavailable' : `$${value.toFixed(4)}`;
export const rsiTerminal = (state: string) => ['complete', 'failed', 'stopped', 'capability_gap'].includes(state);
const label = (value: string) => value.replaceAll('_', ' ');

/** A controlled review surface. Proposals and model strings are always escaped text. */
export function SiteRsiLedger({ session, onRefresh, onStop, stopping = false, error = null }: {
    session: SiteRsiSession; onRefresh: () => void; onStop: () => void; stopping?: boolean; error?: string | null;
}) {
    const spend = session.spend;
    return (
        <div className="space-y-6" id="site-rsi-ledger" data-testid="site-rsi-ledger">
            <div className="flex flex-wrap items-center gap-3">
                <h1 className="text-xl font-semibold">Website improvement passes</h1>
                <Badge color={session.state === 'complete' ? 'green' : session.state === 'failed' ? 'red' : 'zinc'} variant="soft">
                    {label(session.state)}
                </Badge>
                <Button id="site-rsi-refresh" size="sm" onClick={onRefresh}>Refresh</Button>
                {!rsiTerminal(session.state) && <Button id="site-rsi-stop" size="sm" disabled={stopping} onClick={onStop}>
                    {stopping ? 'Stopping…' : 'Stop session'}
                </Button>}
            </div>
            <p className="text-sm text-zinc-500">
                Each pass uses the same nine development briefs and three held-out briefs. Acceptance requires better development results,
                or equal scores at lower build cost, with no held-out decline or new gate. Completion requires three stable passes at the bar.
            </p>
            {error && <Callout color="red">{error}</Callout>}
            {session.state === 'awaiting_candidate' && <Callout color="amber">The proposal is ready for package review. The next trial waits for the exact published candidate to be installed.</Callout>}
            {session.state === 'rollback_required' && <Callout color="red">This candidate was rejected. Restore the accepted package before continuing.</Callout>}
            {session.state === 'capability_gap' && <Callout color="amber">A package capability is needed. This session has stopped for that work.</Callout>}
            <Card><Card.Body className="space-y-2">
                <div className="flex flex-wrap gap-x-6 gap-y-2 text-sm" data-testid="site-rsi-costs">
                    <span>Total {money(spend.total_usd)} / {money(spend.cap_usd)}</span>
                    <span>Build {money(spend.site_build_usd)}</span><span>Review {money(spend.site_review_usd)}</span>
                    <span>Improve {money(spend.site_improve_usd)}</span><span>Reserved {money(spend.pending_usd)}</span>
                </div>
                <p className="text-xs text-zinc-500">Calibration, all passes and the improver share this budget. Reserved calls have not settled yet.</p>
                <SiteReservationCharges charges={spend.reservation_charges} />
                {spend.unpriced_calls > 0 && <Callout color="red">{spend.unpriced_calls} calls are unpriced. The total is incomplete.</Callout>}
                <p className="text-xs text-zinc-500">Builder: {session.build_model} · Reviewer: {session.review_model}</p>
            </Card.Body></Card>
            {session.passes.map((pass) => {
                const statistics = pass.decision?.statistics;
                const metrics = statistics && ('candidate' in statistics ? statistics.candidate : statistics);
                return <Card key={pass.id} id={`site-rsi-pass-${pass.id}`}>
                    <Card.Body className="space-y-4">
                        <div className="flex flex-wrap items-center gap-2">
                            <h2 className="font-semibold">Pass {pass.number} · {label(pass.kind)}</h2>
                            <Badge variant="soft">{label(pass.state)}</Badge>
                            {session.accepted_pass_id === pass.id && <Badge color="green" variant="outline">Retained guide</Badge>}
                        </div>
                        <p className="text-xs text-zinc-500">fancy-cms {pass.package_version} · guide {pass.guide_hash.slice(0, 12)}</p>
                        {metrics && <p className="text-sm" data-testid={`site-rsi-metrics-${pass.id}`}>
                            Development {metrics.dev.mean.toFixed(1)} · Held-out {metrics.heldout.mean.toFixed(1)} · Build {money(metrics.dev.build_cost + metrics.heldout.build_cost)}
                        </p>}
                        {pass.decision && <p className="text-sm">{pass.decision.reasons.map(label).join(' · ')}</p>}
                        {pass.failure_code && <Callout color="red">{label(pass.failure_code)}</Callout>}
                        {pass.proposal && <details>
                            <summary className="cursor-pointer text-sm font-medium">Proposal {pass.source_proposal_number ?? pass.proposal_number} · {label(pass.proposal.kind)}</summary>
                            <div className="mt-3 space-y-3 text-sm">
                                <p>{pass.proposal.rationale}</p>
                                <p className="text-xs text-zinc-500">Development lanes: {pass.proposal.evidence_lane_ids.join(', ')}</p>
                                {pass.proposal.kind === 'guide_edit' ? <>
                                    <div><strong>Original</strong><pre className="mt-1 whitespace-pre-wrap break-words rounded bg-zinc-100 p-3 dark:bg-zinc-900">{pass.proposal.source_quote}</pre></div>
                                    <div><strong>Proposed</strong><pre className="mt-1 whitespace-pre-wrap break-words rounded bg-zinc-100 p-3 dark:bg-zinc-900">{pass.proposal.replacement}</pre></div>
                                </> : <p>{pass.proposal.capability_gap}</p>}
                            </div>
                        </details>}
                        <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3" aria-label={`Pass ${pass.number} normal runs`}>
                            {pass.runs.map((run) => <a key={run.id} href={`/runs/${run.id}`} id={`site-rsi-run-${run.id}`}
                                className="rounded border border-zinc-200 p-2 text-xs hover:border-violet-500 dark:border-zinc-800">
                                {run.split === 'heldout' ? 'Held-out' : 'Development'} · brief {run.test_id} · run {run.id} · {run.state}
                            </a>)}
                        </div>
                    </Card.Body>
                </Card>;
            })}
        </div>
    );
}
