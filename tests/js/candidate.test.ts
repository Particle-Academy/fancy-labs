import assert from 'node:assert/strict';
import test from 'node:test';
import { candidateOf } from '../../resources/js/lab/candidate.ts';

const sha = '9af5928aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

test('a lane whose writer is a lab-installed candidate is labelled as one', () => {
    const stack = { writer: { name: 'particle-academy/fancy-cms', version: 'dev-main', reference: sha, candidate: { repo: 'fancy-cms', commit: sha, source: 'github', branch: 'main', stands_in_for: '0.9.0' } } };

    assert.deepEqual(candidateOf(stack), {
        commit: sha,
        short: '9af5928',
        source: 'github',
        branch: 'main',
        standsInFor: '0.9.0',
        label: 'candidate 9af5928 from github (main), standing in for 0.9.0; not a release',
    });
});

test('a release, a missing stack and a malformed candidate are not candidates', () => {
    assert.equal(candidateOf({ writer: { name: 'particle-academy/fancy-cms', version: '0.9.0', reference: sha } }), null);
    assert.equal(candidateOf(null), null);
    assert.equal(candidateOf({ writer: { candidate: { commit: 7 } } }), null);
});
