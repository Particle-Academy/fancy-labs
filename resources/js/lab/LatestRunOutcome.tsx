import { Badge } from '@particle-academy/react-fancy';
import { RunHistory } from './RunHistory';
import type { RunHistory as History, RunOutcomeStatus } from './types';

const labels: Record<RunOutcomeStatus, string> = {
    passed: 'Passed', failed: 'Failed', builder_failed: 'Builder failure', unjudged: 'Unjudged', cancelled: 'Cancelled', running: 'Running', queued: 'Queued',
};

/** The most recent execution, regardless of approval or older configured-lane results. */
export function LatestRunOutcome({ history }: { history: History }) {
    if (!history || history.latest === null) {
        return <span className="text-xs text-zinc-500" data-testid="latest-run-outcome" data-outcome="never_run">Never run</span>;
    }
    const latest = history.latest;
    const status = latest.outcome.status;
    const color = status === 'passed' ? 'green' : status === 'failed' || status === 'builder_failed' ? 'red' : status === 'running' || status === 'queued' ? 'blue' : 'amber';
    const counts = Object.entries(latest.outcome.counts).filter(([, count]) => count > 0) as [RunOutcomeStatus, number][];
    const stamp = latest.finishedAt ?? latest.startedAt;
    // Query-builder timestamps are UTC without an offset. Normalize explicitly
    // so SSR and a browser in another time zone show the same recorded time.
    const iso = stamp ? new Date(stamp.includes('T') ? stamp : stamp.replace(' ', 'T') + 'Z').toISOString() : null;

    return (
        <div className="min-w-40 space-y-1" data-testid="latest-run-outcome" data-outcome={status}>
            <Badge color={color} variant="soft">{labels[status]}</Badge>
            {counts.length > 1 && <div className="text-xs text-zinc-500">{counts.map(([kind, count]) => `${count} ${labels[kind].toLowerCase()}`).join(' · ')}</div>}
            <div className="text-xs text-zinc-500">
                {iso ? <>{latest.finishedAt ? 'Finished' : 'Started'} <time dateTime={iso}>{iso.slice(0, 16).replace('T', ' ')} UTC</time></> : 'Time not recorded'}
            </div>
            <RunHistory history={history} compact />
        </div>
    );
}
