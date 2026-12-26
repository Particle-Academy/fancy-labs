import assert from 'node:assert/strict';
import test from 'node:test';
import {
    applyChange,
    builderChoices,
    editBlock,
    gateBlock,
    laneRunBlock,
    moveTarget,
    queueBlock,
    queueIds,
    reconcileSelection,
    sameConfig,
} from '../../resources/js/lab/lanes.ts';

const catalog = {
    runtimes: ['php', 'node', 'python', 'rust'],
    models: [
        { id: 'claude-opus-5', label: 'Opus 5' },
        { id: 'claude-sonnet-5', label: 'Sonnet 5' },
    ],
    references: [
        { id: 'premium', label: 'Premium reference (must pass)' },
        { id: 'plain', label: 'Plain reference (must read as plain)' },
    ],
    canReference: true,
    starter: { runtime: 'php', builder: 'model', model: 'claude-sonnet-5', reference: null },
};

const approved = { canRun: true, digestIntact: true, status: 'approved' };

test('switching a model lane to a control drops the model and picks the first control', () => {
    const lane = { runtime: 'node', builder: 'model', model: 'claude-opus-5', reference: null };

    // A stale model left on a control would label the row with a builder that is not running.
    assert.deepEqual(applyChange(lane, { builder: 'reference' }, catalog), {
        runtime: 'node',
        builder: 'reference',
        model: null,
        reference: 'premium',
    });
});

test('switching a control back to a model fills the starter model, not whatever was first', () => {
    const lane = { runtime: 'php', builder: 'reference', model: null, reference: 'plain' };

    assert.deepEqual(applyChange(lane, { builder: 'model' }, catalog), {
        runtime: 'php',
        builder: 'model',
        model: 'claude-sonnet-5',
        reference: null,
    });
});

test('a model the catalog no longer lists is left for the server to refuse, not silently swapped', () => {
    const lane = { runtime: 'php', builder: 'model', model: 'claude-retired-1', reference: null };

    assert.equal(applyChange(lane, { runtime: 'node' }, catalog).model, 'claude-retired-1');
});

test('a change that changes nothing is recognised, so no request is sent for it', () => {
    const lane = { runtime: 'php', builder: 'model', model: 'claude-opus-5', reference: null };

    assert.equal(sameConfig(lane, applyChange(lane, { runtime: 'php' }, catalog)), true);
    assert.equal(sameConfig(lane, applyChange(lane, { runtime: 'node' }, catalog)), false);
});

test('a control is offered only when the test has one, but a lane that is already a control keeps the option', () => {
    assert.deepEqual(
        builderChoices({ canReference: false }).map((c) => c.id),
        ['model'],
    );
    assert.deepEqual(
        builderChoices({ canReference: false }, 'reference').map((c) => c.id),
        ['model', 'reference'],
    );
    assert.deepEqual(
        builderChoices({ canReference: true }).map((c) => c.id),
        ['model', 'reference'],
    );
});

test('a lane cannot move past either end', () => {
    assert.equal(moveTarget(1, 'up', 3), null);
    assert.equal(moveTarget(3, 'down', 3), null);
    assert.equal(moveTarget(2, 'up', 3), 1);
    assert.equal(moveTarget(2, 'down', 3), 3);
});

test('a lane added after the page loaded joins the queue; one the person unticked stays unticked', () => {
    // Loaded with lanes 1, 2, 3; the person unticked 2; then lane 4 was added and lane 3 removed.
    const selected = reconcileSelection([1, 3], [1, 2, 3], [1, 2, 4]);

    assert.deepEqual(selected, [1, 4]);
});

test('a queue runs its lanes in their configured position, whatever order they were ticked in', () => {
    const lanes = [
        { id: 10, position: 3 },
        { id: 11, position: 1 },
        { id: 12, position: 2 },
    ];

    assert.deepEqual(queueIds(lanes, [10, 11, 12]), [11, 12, 10]);
    assert.deepEqual(queueIds(lanes, [10, 11]), [11, 10]);
});

test('running is locked, in words, until the server says the test can run', () => {
    assert.equal(gateBlock(approved), null);
    assert.match(gateBlock({ canRun: false, digestIntact: true, status: 'draft' }) ?? '', /draft/);
    assert.match(gateBlock({ canRun: false, digestIntact: true, status: 'awaiting_approval' }) ?? '', /awaiting approval/);
    // The digest outranks the status: an approved test whose words changed must not read as runnable-soon.
    assert.match(gateBlock({ canRun: false, digestIntact: false, status: 'approved' }) ?? '', /digest/);
});

test('the server’s canRun is trusted over the status, in both directions', () => {
    // A status that looks runnable is not enough on its own...
    assert.notEqual(gateBlock({ canRun: false, digestIntact: true, status: 'approved' }), null);
    // ...and the page never second-guesses a server that said yes.
    assert.equal(gateBlock({ canRun: true, digestIntact: true, status: 'draft' }), null);
});

test('a refused lane cannot run, and says what this machine lacks', () => {
    assert.equal(laneRunBlock(approved, { refusal: null }), null);
    assert.match(laneRunBlock(approved, { refusal: 'rust cannot run llm_call' }) ?? '', /rust cannot run llm_call/);
});

test('a queue names the selected lanes that would get the whole queue refused', () => {
    const lanes = [
        { id: 1, label: 'php · Opus 5', refusal: null },
        { id: 2, label: 'rust · Opus 5', refusal: 'rust cannot run llm_call' },
    ];

    assert.match(queueBlock(approved, lanes, [1, 2]) ?? '', /rust · Opus 5 \(rust cannot run llm_call\)/);
    assert.equal(queueBlock(approved, lanes, [1]), null);
    assert.match(queueBlock(approved, lanes, []) ?? '', /at least one lane/);
    // The gate comes first: there is no point telling someone to untick a lane on a draft.
    assert.match(queueBlock({ canRun: false, digestIntact: true, status: 'draft' }, lanes, [1, 2]) ?? '', /draft/);
});

test('only a superseded revision locks its lanes; editing never waits for approval', () => {
    assert.equal(editBlock('draft'), null);
    assert.equal(editBlock('awaiting_approval'), null);
    assert.equal(editBlock('approved'), null);
    assert.notEqual(editBlock('superseded'), null);
});
