import { Link } from '@inertiajs/react';
import { Badge, Callout } from '@particle-academy/react-fancy';
import type { RunHistory as History } from './types';

/** Relationship gaps do not erase evidence: always link the actual latest run. */
export function RunHistory({ history, compact = false }: { history: History; compact?: boolean }) {
    if (!history || history.totalRuns === 0 || history.latest === null) return null;
    const latest = history.latest;
    const summary = (
        <span className="flex flex-wrap items-center gap-1.5 text-xs" data-testid="run-history" data-unlinked-runs={history.unlinkedRuns}>
            <span>{history.unlinkedRuns > 0 ? `${history.unlinkedRuns} unlinked ${history.unlinkedRuns === 1 ? 'run' : 'runs'}` : `${history.totalRuns} ${history.totalRuns === 1 ? 'run' : 'runs'}`}</span>
            <span aria-hidden="true">·</span>
            <Link href={latest.url} className="font-medium underline" onClick={(event) => event.stopPropagation()} data-action="open-latest-run">
                Latest #{latest.id}
            </Link>
            {!compact && <span>{latest.state}</span>}
        </span>
    );
    if (compact) return <div className="mb-2">{summary}</div>;
    return (
        <Callout color={history.unlinkedRuns > 0 ? 'amber' : 'zinc'}>
            {summary}
            {history.unlinkedRuns > 0 && <p className="mt-1 text-xs">These results exist; some lanes have no matching configured lane. Open the run to see their evidence.</p>}
            <div className="mt-2 flex flex-wrap gap-2" data-testid="latest-run-lanes">
                {latest.lanes.map((lane) => (
                    <Link key={lane.id} href={lane.url} className="inline-flex items-center gap-1 text-xs underline" data-history-lane={lane.id} data-score={lane.score ?? undefined}>
                        {lane.label}
                        <Badge color="zinc" variant="outline">{lane.score === null ? lane.status : lane.score}</Badge>
                    </Link>
                ))}
            </div>
        </Callout>
    );
}
