import { Badge } from '@particle-academy/react-fancy';
import { laneStatusTone, outcomeLabel, outcomeTone } from './status';

/**
 * The verdict widgets, once.
 *
 * Three pages each drew verdicts their own way — the flow lab's `S · pass`
 * chips, the document lab's `Verdict` row, the run theatre's `VerdictCard` —
 * and they disagreed about `unknown`. Every lab surface now draws them from
 * here, with the colours and words from `status.ts`.
 *
 * ## THE TWO VERDICTS ARE NEVER MERGED
 *
 * "It built something valid" and "it does what was asked" fail independently
 * and point at different places — a structural failure at the authoring API or
 * the writer, a semantic one at the model's reading of the brief. A single
 * badge would lose the only part a reader can act on, so there is no combined
 * widget here to reach for.
 */

type Which = 'structural' | 'semantic';

const SHORT: Record<Which, string> = { structural: 'S', semantic: 'M' };

const NOT_APPLICABLE = 'Does not apply to a flow control: the reference graph was authored to the expectation, so a semantic verdict on it measures nothing.';

/** A compact `S · pass` chip. `applies={false}` draws a verdict that does not apply, as `n/a`. */
export function VerdictChip({
    which,
    outcome,
    applies = true,
    laneStatus,
}: {
    which: Which;
    outcome: string | null | undefined;
    applies?: boolean;
    /** The lane's status, so a verdict a settled lane never got reads "not run" rather than "pending". */
    laneStatus?: string;
}) {
    return (
        <Badge
            color={applies ? outcomeTone(outcome) : 'zinc'}
            variant={applies ? 'soft' : 'outline'}
            className="text-[10px] uppercase"
            title={applies ? `${which}: ${outcomeLabel(outcome, laneStatus)}` : `${which}: ${NOT_APPLICABLE}`}
            data-verdict={which}
            data-outcome={applies ? (outcome ?? 'pending') : 'not-applicable'}
        >
            {SHORT[which]} · {applies ? outcomeLabel(outcome, laneStatus) : 'n/a'}
        </Badge>
    );
}

/** Both verdicts as chips, side by side and always apart. */
export function VerdictChips({
    structural,
    semantic,
    semanticApplies = true,
    laneStatus,
}: {
    structural: string | null | undefined;
    semantic: string | null | undefined;
    semanticApplies?: boolean;
    laneStatus?: string;
}) {
    return (
        <span className="inline-flex gap-1">
            <VerdictChip which="structural" outcome={structural} laneStatus={laneStatus} />
            <VerdictChip which="semantic" outcome={semantic} applies={semanticApplies} laneStatus={laneStatus} />
        </span>
    );
}

/**
 * One verdict in full: its outcome, the reviewer's reasoning, and — when given —
 * what was expected BEFORE the run. A reader checking a red verdict is asking
 * "would I have judged it the same way", and needs the expectation beside it.
 */
export function Verdict({
    which,
    outcome,
    reasoning,
    expected,
    applies = true,
}: {
    which: Which;
    outcome: string | null | undefined;
    reasoning: string | null | undefined;
    expected?: string;
    applies?: boolean;
}) {
    return (
        <div className="flex gap-3 py-1" data-testid={`verdict-${which}`} data-outcome={applies ? (outcome ?? 'pending') : 'not-applicable'}>
            <span className="w-24 shrink-0 pt-0.5 text-xs uppercase tracking-wide text-zinc-500">{which}</span>
            <span className="shrink-0 self-start">
                {applies ? (
                    <Badge color={outcomeTone(outcome)}>{outcomeLabel(outcome)}</Badge>
                ) : (
                    <Badge color="zinc" variant="outline" title={NOT_APPLICABLE}>
                        n/a
                    </Badge>
                )}
            </span>
            <div className="min-w-0 space-y-1">
                {reasoning ? (
                    <p className="text-sm text-zinc-700 dark:text-zinc-300">{reasoning}</p>
                ) : (
                    <p className="text-sm text-zinc-500">{!applies ? NOT_APPLICABLE : outcome ? 'No reasoning was recorded.' : 'Not judged yet.'}</p>
                )}
                {expected && <p className="text-xs text-zinc-500">Expected: {expected}</p>}
            </div>
        </div>
    );
}

/** A lane's status. */
export function LaneStatusBadge({ status }: { status: string }) {
    return (
        <Badge color={laneStatusTone(status)} variant="soft" className="text-[10px] uppercase" data-lane-status={status}>
            {status}
        </Badge>
    );
}

/** Marks a lane whose builder is the reference rather than a model. */
export function ControlBadge() {
    return (
        <Badge color="violet" variant="outline" className="text-[10px] uppercase" title="A control: the reference, not a model. It shows whether a red lane is the builder or the lab.">
            control
        </Badge>
    );
}
