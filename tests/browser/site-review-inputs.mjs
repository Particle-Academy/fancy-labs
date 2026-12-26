import assert from 'node:assert/strict';
import { isDeepStrictEqual } from 'node:util';

/** Gate only the pixels and code-derived facts actually supplied to SiteReview. */
export function assertDistinctReviewerInputs(cases) {
    const premium = cases.premium;
    assert.ok(premium && premium.imageSha256.length === 3 && premium.facts);
    const report = {};
    for (const name of ['mobile-overflow', 'low-contrast', 'invented-fact', 'missing-fact', 'broken-hierarchy', 'missing-alt']) {
        const specimen = cases[name];
        assert.ok(specimen && specimen.imageSha256.length === 3 && specimen.facts);
        const pixelsDiffer = !isDeepStrictEqual(premium.imageSha256, specimen.imageSha256);
        const factsDiffer = !isDeepStrictEqual(premium.facts, specimen.facts);
        assert.ok(pixelsDiffer || factsDiffer, `${name} has no reviewer-visible difference from premium`);
        report[name] = { pixelsDiffer, factsDiffer };
    }
    return report;
}
