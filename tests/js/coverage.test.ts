import assert from 'node:assert/strict';
import test from 'node:test';
import { coverageFrom } from '../../resources/js/lab/coverage.ts';

const result = (status: string, structural: string | null, kindsUsed: string[], builder = 'model') => ({ status, structural, builder, kindsUsed });

test('built and covered stay apart: a structural pass builds, only a clean lane covers', () => {
    const coverage = coverageFrom([
        { lanes: [{ latest: result('failed', 'pass', ['branch']) }] },
        { lanes: [{ latest: result('clean', 'pass', ['llm_call']) }] },
    ]);

    assert.deepEqual(coverage.built, new Set(['branch', 'llm_call']));
    assert.deepEqual(coverage.covered, new Set(['llm_call']));
});

test('it credits the kinds the graph used, not the kinds the test required', () => {
    // The test required manual_trigger and for_each; the graph also used lab_score.
    const coverage = coverageFrom([{ lanes: [{ latest: result('clean', 'pass', ['manual_trigger', 'for_each', 'lab_score']) }] }]);

    assert.deepEqual(coverage.covered, new Set(['manual_trigger', 'for_each', 'lab_score']));
});

test('a control proves the reference graph runs, not that an agent can build with its kinds', () => {
    const coverage = coverageFrom([{ lanes: [{ latest: result('clean', 'pass', ['switch_case'], 'reference') }] }]);

    assert.equal(coverage.built.size, 0);
    assert.equal(coverage.covered.size, 0);
    // It still ran, and is still counted as a lane result.
    assert.equal(coverage.lanesRan, 1);
    assert.equal(coverage.lanesClean, 1);
});

test('a result is attributed to the builder that produced it, not the lane’s current builder', () => {
    // The lane was a model lane when it ran; whatever it is now, that run was a model's.
    const coverage = coverageFrom([{ lanes: [{ builder: 'reference', latest: result('clean', 'pass', ['delay']) }] }]);

    assert.deepEqual(coverage.covered, new Set(['delay']));
});

test('a lane that never ran contributes nothing, and a structural failure builds nothing', () => {
    const coverage = coverageFrom([
        {
            lanes: [
                { latest: null },
                { latest: result('failed', 'fail', ['delay']) },
                { latest: result('unjudged', 'unknown', ['delay']) },
            ],
        },
    ]);

    assert.equal(coverage.built.size, 0);
    assert.equal(coverage.lanesRan, 2);
    assert.equal(coverage.lanesFailed, 1);
    assert.equal(coverage.lanesUnjudged, 1);
});

test('coverage survives a reload: it is read from stored results, not from this tab', () => {
    const tests = [{ lanes: [{ latest: result('clean', 'pass', ['http_request']) }] }];

    assert.deepEqual(coverageFrom(tests).covered, coverageFrom(structuredClone(tests)).covered);
});
