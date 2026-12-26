/**
 * The flow lab's coverage, read from what each test's lanes last produced.
 *
 * ## It used to vanish on reload
 *
 * Coverage was tallied from the runs started in the open tab, so a page load
 * always read 0/N — a lab that had covered every kind yesterday looked like one
 * that had covered nothing. It is read from each lane's latest stored result,
 * which is what "covered" was always meant to say.
 *
 * ## BUILT and COVERED stay apart
 *
 * For the same reason the two verdicts do. A kind is BUILT when a model lane's
 * graph used it and passed the structural check, and COVERED when that lane was
 * clean.
 *
 * ## It credits what was built, not what was required
 *
 * Each result carries the kinds its graph actually used (`kindsUsed`), and
 * those are what count — a graph that used a kind the test did not require has
 * still demonstrated it, and a kind the test required but the graph never used
 * has not been.
 *
 * ## Only a model's result counts
 *
 * By the builder that PRODUCED the result, not the lane's current builder: a
 * lane edited since its last run must not re-attribute that run. A control
 * proves the reference graph runs, not that an agent can build with its kinds.
 */

export type CoverageResult = {
    status: string;
    structural: string | null;
    builder: string;
    kindsUsed: string[];
};

export type CoverageTest = { lanes: { latest: CoverageResult | null }[] };

export type Coverage = {
    built: Set<string>;
    covered: Set<string>;
    /** Lanes (controls included) that have a settled result. */
    lanesRan: number;
    lanesClean: number;
    lanesFailed: number;
    lanesUnjudged: number;
};

export function coverageFrom(tests: CoverageTest[]): Coverage {
    const coverage: Coverage = { built: new Set(), covered: new Set(), lanesRan: 0, lanesClean: 0, lanesFailed: 0, lanesUnjudged: 0 };

    for (const test of tests) {
        for (const lane of test.lanes) {
            const latest = lane.latest;
            if (latest === null) continue;

            coverage.lanesRan++;
            if (latest.status === 'clean') coverage.lanesClean++;
            if (latest.status === 'failed') coverage.lanesFailed++;
            if (latest.status === 'unjudged') coverage.lanesUnjudged++;

            if (latest.builder !== 'model') continue;

            if (latest.structural === 'pass') {
                latest.kindsUsed.forEach((kind) => coverage.built.add(kind));
            }

            if (latest.status === 'clean') {
                latest.kindsUsed.forEach((kind) => coverage.covered.add(kind));
            }
        }
    }

    return coverage;
}
