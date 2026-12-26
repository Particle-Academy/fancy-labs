import assert from 'node:assert/strict';
import { test } from 'node:test';
import { assertDistinctReviewerInputs } from '../browser/site-review-inputs.mjs';

const baseline = () => ({ imageSha256: ['a', 'b', 'c'], facts: { page_checks: [], measured: { width: 375 }, document_structure: {} } });
const cases = () => Object.fromEntries(['premium', 'mobile-overflow', 'low-contrast', 'invented-fact', 'missing-fact', 'broken-hierarchy', 'missing-alt'].map(name => [name, baseline()]));

test('a specimen label alone cannot distinguish identical reviewer inputs', () => {
    assert.throws(() => assertDistinctReviewerInputs(cases()), /reviewer-visible/);
});

test('actual image changes or actual prompt facts distinguish every specimen', () => {
    const input = cases();
    for (const name of ['mobile-overflow', 'low-contrast', 'invented-fact', 'missing-fact']) input[name].imageSha256[0] = name;
    input['broken-hierarchy'].facts.page_checks = [{ code: 'h1_count', severity: 'error', message: 'The page has 2 h1 headings; it needs exactly one.' }];
    input['missing-alt'].facts.page_checks = [{ code: 'image_alt', severity: 'error', node: 'hero-visual' }];
    const report = assertDistinctReviewerInputs(input);
    assert.deepEqual(report['broken-hierarchy'], { pixelsDiffer: false, factsDiffer: true });
    assert.deepEqual(report['missing-alt'], { pixelsDiffer: false, factsDiffer: true });
    const lost = structuredClone(input);
    lost['broken-hierarchy'] = baseline();
    assert.throws(() => assertDistinctReviewerInputs(lost), /broken-hierarchy.*reviewer-visible/);
});
