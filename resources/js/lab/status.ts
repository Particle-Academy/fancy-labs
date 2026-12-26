import type { LaneStatus } from './types';

/**
 * How a verdict, a lane and a run read — the colours, the words, and which
 * states are over. Pure, so it is tested without rendering.
 *
 * Three copies of "pass is green, fail is red" existed (the flow lab, the
 * document lab and the run room) and they disagreed on the one case that
 * matters: `unknown`. It is AMBER everywhere now, never red. A verdict the
 * reviewer could not reach is an open question, and colouring it as a failure
 * sends a reader to debug a document or a graph that may be fine.
 */

export type Tone = 'green' | 'red' | 'amber' | 'blue' | 'zinc';

/** A verdict's colour. Null is "not judged yet", which is neither good nor bad. */
export function outcomeTone(outcome: string | null | undefined): Tone {
    if (outcome === 'pass') return 'green';
    if (outcome === 'fail') return 'red';
    if (outcome === null || outcome === undefined || outcome === '') return 'zinc';

    return 'amber';
}

/**
 * Whether a lane's SEMANTIC verdict means anything.
 *
 * Not on a flow control: the reference graph was authored to the expectation,
 * so the verdict is `unknown` by construction and the lane settles on its
 * structural verdict alone. Drawn as amber "unjudged" beside a clean status, it
 * read as a contradiction. A documents control is different -- "the premium
 * reference reads as premium" IS what it controls for -- so its semantic
 * verdict stands.
 */
export function semanticApplies(lab: string, builder: string | null | undefined): boolean {
    return !(lab === 'flow' && builder === 'reference');
}

/**
 * A verdict's word. `unknown` is said as what it means.
 *
 * An absent verdict is "pending" only while the lane can still produce one. A
 * lane that settled without a verdict -- cancelled before it started, or crashed
 * before it was judged -- is "not run": "pending" on it promised a result that
 * was never coming.
 */
export function outcomeLabel(outcome: string | null | undefined, laneStatus?: string): string {
    if (outcome === null || outcome === undefined || outcome === '') {
        return laneStatus !== undefined && isSettled(laneStatus) ? 'not run' : 'pending';
    }

    return outcome === 'unknown' ? 'unjudged' : outcome;
}

/**
 * The statuses a lane does not leave.
 *
 * `cancelled` is one of them. The run room's inspector used to stop polling on
 * clean, failed or unjudged only, so a cancelled lane would have been asked for
 * news every five seconds for as long as the tab stayed open.
 */
export const SETTLED_STATUSES: readonly LaneStatus[] = ['clean', 'failed', 'unjudged', 'cancelled'];

export function isSettled(status: string): boolean {
    return (SETTLED_STATUSES as readonly string[]).includes(status);
}

export function laneStatusTone(status: string): Tone {
    switch (status) {
        case 'clean':
            return 'green';
        case 'failed':
            return 'red';
        case 'unjudged':
            return 'amber';
        case 'running':
            return 'blue';
        default:
            return 'zinc';
    }
}

export function runStateTone(state: string): Tone {
    return state === 'running' ? 'blue' : state === 'cancelled' ? 'amber' : 'zinc';
}

/**
 * How far along a lane is: queued, then running, then settled.
 *
 * Two polls watch the same lane in the run room — the run's lanes and the
 * selected lane's activity — and their answers can land out of order. Ranking
 * lets the page keep whichever answer is further along instead of whichever
 * arrived last, so a lane never flickers from "clean" back to "running".
 */
export function statusRank(status: string): number {
    if (isSettled(status)) return 2;

    return status === 'running' ? 1 : 0;
}

type Identified = { id: number; status: string };

/** Put one lane into a list, unless the list already holds a later state of it. */
export function withLane<L extends Identified>(lanes: L[], lane: L): L[] {
    return lanes.map((existing) => (existing.id === lane.id && statusRank(lane.status) >= statusRank(existing.status) ? lane : existing));
}

/** Take a newer list of lanes, keeping any lane the current list already knows to be further along. */
export function mergeLanes<L extends Identified>(current: L[], incoming: L[]): L[] {
    const known = new Map(current.map((lane) => [lane.id, lane]));

    return incoming.map((lane) => {
        const had = known.get(lane.id);

        return had !== undefined && statusRank(had.status) > statusRank(lane.status) ? had : lane;
    });
}

export type Tally = {
    total: number;
    queued: number;
    running: number;
    clean: number;
    failed: number;
    unjudged: number;
    cancelled: number;
    /** Lanes that will not change again. */
    settled: number;
};

export function tally(lanes: { status: string }[]): Tally {
    const count = (status: string) => lanes.filter((lane) => lane.status === status).length;

    return {
        total: lanes.length,
        queued: count('queued'),
        running: count('running'),
        clean: count('clean'),
        failed: count('failed'),
        unjudged: count('unjudged'),
        cancelled: count('cancelled'),
        settled: lanes.filter((lane) => isSettled(lane.status)).length,
    };
}

/** A run can be cancelled while anything in it has not started. A running lane always finishes. */
export function canCancel(lanes: { status: string }[]): boolean {
    return lanes.some((lane) => lane.status === 'queued');
}

/**
 * One lane, by hand (`POST /lab/lanes/{id}/cancel`, twin of `lab:lane-cancel`):
 * queued, or running with a worker that may have died. Audited with a reason.
 */
export function canCancelLane(lane: { status: string }): boolean {
    return lane.status === 'queued' || lane.status === 'running';
}

/** `report.site.motif_reuse`: built nodes carrying a worked-example motif (App\Lab\Sites\MotifReuse). */
export type MotifReuseHit = { example: string; motif: string; node: string; by: string; shown?: boolean | null };

export type MotifReuse = {
    source: string;
    /** The whole pool. */
    motifs: number;
    /** The examples the session was shown, or null when nothing recorded them. */
    examples: string[] | null;
    examples_from?: string | null;
    shown_motifs?: number | null;
    /** Reuse of SHOWN examples' motifs: the headline. Null when unmeasured. Reports before the fix counted the whole pool here. */
    count: number | null;
    hits: MotifReuseHit[];
    /** Pool-wide reuse, secondary (absent on reports before the fix). */
    raw_count?: number;
    raw_hits?: MotifReuseHit[];
};

/** Motif reuse as a count with the corpus it was measured against; null when it was not measured. */
export function motifReuseLabel(reuse: MotifReuse | null | undefined): string | null {
    if (!reuse) {
        return null;
    }
    if (reuse.raw_count === undefined) {
        return `motif reuse ${reuse.count} (of ${reuse.motifs} motifs)`;
    }
    const raw = `raw ${reuse.raw_count} of ${reuse.motifs}`;

    return reuse.count === null
        ? `motif reuse unmeasured (shown examples unknown) · ${raw}`
        : `motif reuse ${reuse.count} (of ${reuse.shown_motifs} shown motifs) · ${raw}`;
}

/** Whether the headline (shown-example) count is above zero: what the badge warns on. */
export function motifReuseCounts(reuse: MotifReuse | null | undefined): boolean {
    return (reuse?.count ?? 0) > 0;
}

/**
 * `report.site.critique.ab`: the page the critic saw against the revised page, both judged by the
 * lab's reviewer (App\Lab\Sites\SiteLabRunner::judgeBefore). `judged: false` carries a `reason`.
 */
export type CritiqueAbPair = {
    judged: boolean;
    reason: string | null;
    before_revision: string | null;
    after_revision: string | null;
    before_score: number | null;
    after_score: number | null;
    delta: number | null;
    worse: boolean | null;
    before_review_cost: number;
};

/** `report.site.critique`: Charlotte's design critique on the lane (App\Lab\Sites\SiteLabRunner::critique). The critic gives no scores. */
export type SiteCritique = {
    outcome: string | null;
    verdict: string | null;
    items: number;
    dropped: number;
    dropped_reasons?: Record<string, number> | null;
    model: string | null;
    cost_usd: number | null;
    cost_cap?: string | null;
    captures?: number;
    captures_omitted?: number;
    render_problem?: string | null;
    revision: string | null;
    revision_ran: boolean;
    revised_ready: boolean | null;
    /** The A/B arm the revision ran in: items with the captures they concern, or text only. */
    revision_includes_screenshot?: boolean | null;
    arm?: 'screenshot' | 'text_only' | null;
    revision_images?: string[];
    before?: string | null;
    after?: string | null;
    changed?: boolean | null;
    ab?: CritiqueAbPair | null;
    critiques: number;
};

export type CritiqueAbArm = {
    lanes: number;
    revised: number;
    judged_pairs: number;
    made_worse: number;
    improved: number;
    unchanged: number;
    unjudged: number;
    /** Of the unjudged: the revision's turn failed, so the page judged is the one the critic saw. */
    revision_failed: number;
    mean_delta: number | null;
};

/** `run.critique_ab` (App\Lab\Sites\CritiqueAb): the ONE summary, also printed by `lab:critique-ab`. */
export type CritiqueAbSummary = Omit<CritiqueAbArm, 'mean_delta'> & {
    arms: { screenshot: CritiqueAbArm; text_only: CritiqueAbArm };
};

const AB_ARM_LABELS = { screenshot: 'with screenshot', text_only: 'text only' } as const;

/** One lane's before/after pair as a line. Null when no revision ran. */
export function critiqueAbLabel(ab: CritiqueAbPair | null | undefined): string | null {
    if (!ab) {
        return null;
    }
    if (!ab.judged || ab.before_score === null || ab.after_score === null || ab.delta === null) {
        return `before/after not judged: ${ab.reason ?? 'unknown'}`;
    }
    const verdict = ab.delta < 0 ? 'made worse' : ab.delta > 0 ? 'improved' : 'unchanged';

    return `before ${ab.before_score.toFixed(1)}, after ${ab.after_score.toFixed(1)}: ${signed(ab.delta)}, ${verdict}`;
}

/** The run's headline, worded as `lab:critique-ab` prints it. Null when no lane ran a critique. */
export function critiqueAbHeadline(summary: CritiqueAbSummary | null | undefined): string | null {
    return summary ? `made worse: ${summary.made_worse} of ${summary.judged_pairs} judged` : null;
}

/** One row per arm, in the CLI's order. */
export function critiqueAbRows(summary: CritiqueAbSummary | null | undefined) {
    if (!summary) {
        return [];
    }

    return (['screenshot', 'text_only'] as const).map((arm) => {
        const row = summary.arms[arm];

        return {
            arm,
            label: AB_ARM_LABELS[arm],
            lanes: row.lanes,
            revised: row.revised,
            judged: row.judged_pairs,
            worse: row.made_worse,
            improved: row.improved,
            meanDelta: row.mean_delta === null ? 'n/a' : signed(row.mean_delta),
        };
    });
}

function signed(value: number): string {
    return value === 0 ? '0.0' : `${value > 0 ? '+' : ''}${value.toFixed(1)}`;
}

/** The critique as one line: what the critic said, and what the one revision did. Null when the loop did not run. */
export function critiqueLabel(critique: SiteCritique | null | undefined): string | null {
    if (!critique) {
        return null;
    }
    if (critique.outcome !== 'completed') {
        return `critique ${critique.outcome ?? 'unknown'}, no revision`;
    }
    const revision = critique.revision_ran ? (critique.revised_ready ? 'revised, finished again' : 'revised, NOT finished again') : 'no revision needed';

    return `critique ${critique.verdict}: ${critique.items} item${critique.items === 1 ? '' : 's'}, ${revision}`;
}

/** A lane's per-page build limit override (`page_limit_usd`), as the server labels it; null when the config default applies. */
export function pageLimitLabel(limit: number | null | undefined): string | null {
    return typeof limit === 'number' && Number.isFinite(limit) ? `$${limit.toFixed(2)} / page` : null;
}

/** One query parameter of a page address (Inertia's `page.url`), or null. */
export function queryParam(url: string, name: string): string | null {
    const query = url.includes('?') ? url.slice(url.indexOf('?') + 1) : '';

    return new URLSearchParams(query.split('#')[0]).get(name);
}

/** The `?lane=` a run room link carries, or null. */
export function laneFromUrl(url: string): number | null {
    const raw = queryParam(url, 'lane');

    if (raw === null || !/^\d+$/.test(raw)) return null;

    return Number(raw);
}

/**
 * Where a filed finding is read: the flow lab's Findings tab, opened on it.
 *
 * Addressed by the id `LearningStore` finds a learning by — its frontmatter
 * `0L-0001`, never the file's basename. The filer returned the basename once,
 * and every annotate, dismiss and review for a filed finding missed.
 */
export function findingUrl(learningId: string): string {
    return `/?tab=findings&finding=${encodeURIComponent(learningId)}`;
}

/**
 * Which lane the inspector opens on: the one the link asked for, if it is in
 * this run; else the one running now; else the first.
 */
export function pickLane(lanes: Identified[], requested: number | null): number | null {
    if (requested !== null && lanes.some((lane) => lane.id === requested)) return requested;

    return lanes.find((lane) => lane.status === 'running')?.id ?? lanes[0]?.id ?? null;
}

/** What a [0L] report came back as, from `POST /lab/lanes/{id}/report`. */
export type ZeroLearningResult = {
    outcome?: string;
    issue_number?: number | null;
    issue_url?: string | null;
    notified?: { ok: boolean; message: string } | null;
    error?: string | null;
};

/**
 * A [0L] report's outcome, said as what happened.
 *
 * Filing and telling the agent are separate facts: an issue can be filed while
 * the DM did not land, and the DM can carry the error while GitHub refused the
 * issue. A single "Reported" would hide whichever half failed.
 */
export function zeroLearningOutcome(status: number, json: ZeroLearningResult): { ok: boolean; message: string; url: string | null } {
    const url = typeof json.issue_url === 'string' && json.issue_url !== '' ? json.issue_url : null;
    const told = json.notified ? (json.notified.ok ? ' The configured reviewer was told.' : ` The configured reviewer was NOT told: ${json.notified.message}`) : '';

    switch (json.outcome) {
        case 'unconfigured':
            return { ok: false, message: 'Recorded locally. No issue repository is configured.', url: null };
        case 'filed':
            return { ok: true, message: `Filed as [0L] #${json.issue_number}.${told} Run /process-0l ${json.issue_number} in the reviewer's terminal to have it worked.`, url };
        case 'regressed':
            return { ok: true, message: `Filed as a regression, [0L] #${json.issue_number}.${told} Run /process-0l ${json.issue_number} to have it worked.`, url };
        case 'commented':
        case 'counted':
            return { ok: true, message: `Added to [0L] #${json.issue_number}, already filed.`, url };
        case 'already':
            return { ok: true, message: `This lane is already filed as [0L] #${json.issue_number}. Run /process-0l ${json.issue_number} to have it worked.`, url };
        case 'unfiled':
            return { ok: false, message: `GitHub did not take the issue (${json.error ?? 'unknown'}).${told}`, url: null };
        default:
            return { ok: false, message: typeof json.error === 'string' && json.error !== '' ? json.error : `The report failed (HTTP ${status}).`, url: null };
    }
}
