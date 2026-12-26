import assert from 'node:assert/strict';
import test from 'node:test';
import {
    canCancel,
    canCancelLane,
    critiqueAbHeadline,
    critiqueAbLabel,
    critiqueAbRows,
    critiqueLabel,
    motifReuseCounts,
    motifReuseLabel,
    pageLimitLabel,
    findingUrl,
    isSettled,
    laneFromUrl,
    mergeLanes,
    outcomeLabel,
    outcomeTone,
    pickLane,
    queryParam,
    semanticApplies,
    tally,
    withLane,
    zeroLearningOutcome,
} from '../../resources/js/lab/status.ts';

test('an unreachable verdict is amber and says unjudged, never red', () => {
    assert.equal(outcomeTone('pass'), 'green');
    assert.equal(outcomeTone('fail'), 'red');
    assert.equal(outcomeTone('unknown'), 'amber');
    assert.equal(outcomeLabel('unknown'), 'unjudged');
    // Not judged yet is neither good nor bad.
    assert.equal(outcomeTone(null), 'zinc');
    assert.equal(outcomeLabel(null), 'pending');
});

test('a verdict a settled lane never got is "not run", not "pending"', () => {
    assert.equal(outcomeLabel(null, 'cancelled'), 'not run');
    assert.equal(outcomeLabel(null, 'failed'), 'not run');
    // Still coming.
    assert.equal(outcomeLabel(null, 'queued'), 'pending');
    assert.equal(outcomeLabel(null, 'running'), 'pending');
    // A verdict that exists is said as itself whatever the status.
    assert.equal(outcomeLabel('pass', 'cancelled'), 'pass');
});

test('a cancelled lane is settled, so nothing keeps polling it', () => {
    for (const status of ['clean', 'failed', 'unjudged', 'cancelled']) assert.equal(isSettled(status), true, status);
    for (const status of ['queued', 'running']) assert.equal(isSettled(status), false, status);
});

test('a late answer never moves a lane backwards', () => {
    const lanes = [
        { id: 1, status: 'clean' },
        { id: 2, status: 'running' },
    ];

    // The activity poll saw lane 2 finish; the run poll's older answer still says running.
    const afterActivity = withLane(lanes, { id: 2, status: 'failed' });
    assert.deepEqual(afterActivity, [
        { id: 1, status: 'clean' },
        { id: 2, status: 'failed' },
    ]);

    const afterStaleRunPoll = mergeLanes(afterActivity, [
        { id: 1, status: 'clean' },
        { id: 2, status: 'running' },
    ]);
    assert.deepEqual(afterStaleRunPoll, afterActivity);

    assert.deepEqual(withLane(afterActivity, { id: 2, status: 'running' }), afterActivity);
});

test('a newer answer at the same stage still replaces the lane, so its verdicts arrive', () => {
    const lanes = [{ id: 1, status: 'running', semantic: null as string | null }];

    assert.deepEqual(withLane(lanes, { id: 1, status: 'running', semantic: 'pass' }), [{ id: 1, status: 'running', semantic: 'pass' }]);
});

test('a run can be cancelled only while a lane has not started', () => {
    assert.equal(canCancel([{ status: 'running' }, { status: 'queued' }]), true);
    assert.equal(canCancel([{ status: 'running' }, { status: 'clean' }]), false);
});

test('the tally counts every status and what has settled', () => {
    assert.deepEqual(tally([{ status: 'clean' }, { status: 'failed' }, { status: 'cancelled' }, { status: 'running' }, { status: 'queued' }]), {
        total: 5,
        queued: 1,
        running: 1,
        clean: 1,
        failed: 1,
        unjudged: 0,
        cancelled: 1,
        settled: 3,
    });
});

test('a ?lane= link opens that lane, and only a lane of this run', () => {
    const lanes = [
        { id: 7, status: 'clean' },
        { id: 8, status: 'running' },
        { id: 9, status: 'queued' },
    ];

    assert.equal(laneFromUrl('/runs/3?lane=9'), 9);
    assert.equal(laneFromUrl('/runs/3?mode=x&lane=7#top'), 7);
    assert.equal(laneFromUrl('/runs/3'), null);
    assert.equal(laneFromUrl('/runs/3?lane=abc'), null);

    assert.equal(pickLane(lanes, 9), 9);
    // A lane from another run falls back to the one running now, then the first.
    assert.equal(pickLane(lanes, 42), 8);
    assert.equal(pickLane([{ id: 7, status: 'clean' }], null), 7);
    assert.equal(pickLane([], null), null);
});

test('a filed finding links to the Findings tab by the id the store finds it by', () => {
    // LearningStore matches the frontmatter id (0L-0001), never the file's basename.
    assert.equal(findingUrl('0L-0001'), '/?tab=findings&finding=0L-0001');
    assert.equal(queryParam(findingUrl('0L-0001'), 'finding'), '0L-0001');
    assert.equal(queryParam(findingUrl('0L-0001'), 'tab'), 'findings');
    assert.equal(queryParam('/', 'finding'), null);
});

test('a flow control carries no semantic verdict; a documents control does', () => {
    // Authored to the expectation, so "unjudged" beside a clean status read as
    // a contradiction.
    assert.equal(semanticApplies('flow', 'reference'), false);
    // "The premium reference reads as premium" is what a documents control is FOR.
    assert.equal(semanticApplies('documents', 'reference'), true);
    assert.equal(semanticApplies('flow', 'model'), true);
    assert.equal(semanticApplies('flow', undefined), true);
});

test('a [0L] report says filing and telling the agent as two facts', () => {
    const filed = zeroLearningOutcome(200, { outcome: 'filed', issue_number: 7, issue_url: 'https://github.com/x/y/issues/7', notified: { ok: true, message: 'Delivered' } });
    assert.equal(filed.ok, true);
    assert.equal(filed.url, 'https://github.com/x/y/issues/7');
    assert.match(filed.message, /#7/);
    assert.match(filed.message, /was told/);
    assert.match(filed.message, /\/process-0l 7/, 'it says how to have the report worked');

    // Filed, but the DM did not land: still ok, and it SAYS the agent was not told.
    const untold = zeroLearningOutcome(200, { outcome: 'filed', issue_number: 8, issue_url: 'u', notified: { ok: false, message: 'stale terminal' } });
    assert.equal(untold.ok, true);
    assert.match(untold.message, /NOT told: stale terminal/);

    // GitHub refused: not ok, no link, and the reason.
    const unfiled = zeroLearningOutcome(502, { outcome: 'unfiled', error: 'gh: not authenticated', notified: { ok: true, message: 'Delivered' } });
    assert.equal(unfiled.ok, false);
    assert.equal(unfiled.url, null);
    assert.match(unfiled.message, /gh: not authenticated/);

    // A second press on a lane already filed: ok, links the issue, and says it filed nothing new.
    const already = zeroLearningOutcome(200, { outcome: 'already', issue_number: 7, issue_url: 'https://github.com/x/y/issues/7' });
    assert.equal(already.ok, true);
    assert.equal(already.url, 'https://github.com/x/y/issues/7');
    assert.match(already.message, /already filed as \[0L\] #7/);

    assert.equal(zeroLearningOutcome(404, { error: 'No such lane.' }).message, 'No such lane.');
});

test('an unconfigured issue repository is a local record, never a filing claim', () => {
    const result = zeroLearningOutcome(200, { outcome: 'unconfigured', error: 'No issue repository is configured.' });
    assert.equal(result.ok, false);
    assert.equal(result.url, null);
    assert.match(result.message, /recorded locally/i);
    assert.match(result.message, /No issue repository is configured/);
    assert.doesNotMatch(result.message, /was told|Filed as/);
});

test('one lane can be cancelled by hand only while it is queued or running', () => {
    assert.equal(canCancelLane({ status: 'running' }), true);
    assert.equal(canCancelLane({ status: 'queued' }), true);
    for (const status of ['clean', 'failed', 'unjudged', 'cancelled']) {
        assert.equal(canCancelLane({ status }), false, status);
    }
});

test('a lane page-limit override reads as dollars per page, and nothing without one', () => {
    assert.equal(pageLimitLabel(2.5), '$2.50 / page');
    assert.equal(pageLimitLabel(0.4), '$0.40 / page');
    assert.equal(pageLimitLabel(null), null);
    assert.equal(pageLimitLabel(undefined), null);
});

test('motif reuse reads as a count with its corpus, and nothing when it was not measured', () => {
    const hit = { example: 'warm-local-shop', motif: 'hero-stamp', node: 'cta-stamp', by: 'shape' };
    assert.equal(motifReuseLabel({ source: 'charlotte', motifs: 6, examples: null, count: 1, hits: [hit] }), 'motif reuse 1 (of 6 motifs)');
    assert.equal(motifReuseLabel({ source: 'legacy-guide', motifs: 2, examples: null, count: 0, hits: [] }), 'motif reuse 0 (of 2 motifs)');
    assert.equal(motifReuseLabel(null), null);
    assert.equal(motifReuseLabel(undefined), null);
});

test('a critique A/B pair reads as the page before, after, and what the revision did', () => {
    const pair = { reason: null, before_revision: 'r1', after_revision: 'r2', before_review_cost: 0.01 };
    assert.equal(critiqueAbLabel({ ...pair, judged: true, before_score: 90, after_score: 80, delta: -10, worse: true }), 'before 90.0, after 80.0: -10.0, made worse');
    assert.equal(critiqueAbLabel({ ...pair, judged: true, before_score: 80, after_score: 90, delta: 10, worse: false }), 'before 80.0, after 90.0: +10.0, improved');
    assert.equal(critiqueAbLabel({ ...pair, judged: true, before_score: 85, after_score: 85, delta: 0, worse: false }), 'before 85.0, after 85.0: 0.0, unchanged');
    assert.equal(
        critiqueAbLabel({ ...pair, judged: false, reason: 'before_capture_missing', before_score: null, after_score: null, delta: null, worse: null }),
        'before/after not judged: before_capture_missing',
    );
    assert.equal(critiqueAbLabel(null), null);
    assert.equal(critiqueAbLabel(undefined), null);
});

test('the run A/B summary reads as the CLI prints it, one row per arm', () => {
    const arm = { lanes: 0, revised: 0, judged_pairs: 0, made_worse: 0, improved: 0, unchanged: 0, unjudged: 0, mean_delta: null };
    const summary = {
        lanes: 5, revised: 4, judged_pairs: 3, made_worse: 1, improved: 1, unchanged: 1, unjudged: 1,
        arms: {
            screenshot: { ...arm, lanes: 2, revised: 2, judged_pairs: 2, made_worse: 1, improved: 1, mean_delta: 1 },
            text_only: { ...arm, lanes: 3, revised: 2, judged_pairs: 1, unchanged: 1, unjudged: 1, mean_delta: null },
        },
    };
    assert.equal(critiqueAbHeadline(summary), 'made worse: 1 of 3 judged');
    assert.deepEqual(critiqueAbRows(summary), [
        { arm: 'screenshot', label: 'with screenshot', lanes: 2, revised: 2, judged: 2, worse: 1, improved: 1, meanDelta: '+1.0' },
        { arm: 'text_only', label: 'text only', lanes: 3, revised: 2, judged: 1, worse: 0, improved: 0, meanDelta: 'n/a' },
    ]);
    assert.equal(critiqueAbHeadline(null), null);
    assert.deepEqual(critiqueAbRows(undefined), []);
});

test('a critique reads as its verdict and what the one revision did', () => {
    const base = { dropped: 0, model: 'claude-haiku-5-5', cost_usd: 0.002, critiques: 1 };
    assert.equal(
        critiqueLabel({ ...base, outcome: 'completed', verdict: 'revise', items: 3, revision: 'running', revision_ran: true, revised_ready: true }),
        'critique revise: 3 items, revised, finished again',
    );
    assert.equal(
        critiqueLabel({ ...base, outcome: 'completed', verdict: 'revise', items: 1, revision: 'running', revision_ran: true, revised_ready: false }),
        'critique revise: 1 item, revised, NOT finished again',
    );
    assert.equal(
        critiqueLabel({ ...base, outcome: 'completed', verdict: 'pass', items: 0, revision: 'not_needed', revision_ran: false, revised_ready: null }),
        'critique pass: 0 items, no revision needed',
    );
    assert.equal(
        critiqueLabel({ ...base, outcome: 'render_failed', verdict: null, items: 0, revision: 'skipped', revision_ran: false, revised_ready: null }),
        'critique render_failed, no revision',
    );
    assert.equal(critiqueLabel(null), null);
});

test('motif reuse leads with the shown examples, the raw count secondary', () => {
    const shown = { example: 'clean-b2b-product', motif: 'hero-panel', node: 'hero-panel', by: 'id', shown: true };
    const unshown = { example: 'editorial-practice', motif: 'hero-rule', node: 'hero-rule', by: 'id', shown: false };
    const base = { source: 'charlotte', motifs: 6, examples: ['photo-led-studio', 'clean-b2b-product'], examples_from: 'run.started', shown_motifs: 2 };
    assert.equal(
        motifReuseLabel({ ...base, count: 1, hits: [shown], raw_count: 2, raw_hits: [shown, unshown] }),
        'motif reuse 1 (of 2 shown motifs) · raw 2 of 6',
    );
    assert.equal(
        motifReuseLabel({ ...base, examples: null, examples_from: null, shown_motifs: null, count: null, hits: [], raw_count: 2, raw_hits: [] }),
        'motif reuse unmeasured (shown examples unknown) · raw 2 of 6',
    );
    assert.equal(motifReuseCounts({ ...base, count: 0, hits: [], raw_count: 2, raw_hits: [unshown] }), false);
    assert.equal(motifReuseCounts({ ...base, count: 1, hits: [shown], raw_count: 2, raw_hits: [shown, unshown] }), true);
    assert.equal(motifReuseCounts(null), false);
});
