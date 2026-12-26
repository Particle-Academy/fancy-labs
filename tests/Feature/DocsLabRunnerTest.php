<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Outcome;
use App\Lab\Tests\LabTest;
use Tests\TestCase;

/**
 * A run that could not happen is not a run that failed.
 *
 * The distinction `Outcome::Unknown` exists for, tested where it actually
 * matters. When a build never completes there is no document, so there is no
 * behaviour to judge — and recording "semantics wrong" for a document that was
 * never written sends a reader to debug the agent's taste when the problem was
 * that it never got to finish.
 *
 * This is not hypothetical for this lab. Its first live run reported a
 * board-memo scenario as a hard structural failure — "the build did not
 * complete" — when the real cause was the harness's own 30-second HTTP timeout
 * against a request carrying a large published schema. The verdict named
 * `last-word`; the defect was in the lab's configuration. Raising the timeout
 * turned the same scenario green on the next run, with no change to the package
 * it had just accused.
 *
 * A lab that reports its own limits as findings about the thing it measures is
 * worse than no lab, so the shape of that report is pinned here.
 *
 * These run offline: an unknown mode is refused by the harness before any HTTP
 * call is made, so nothing here needs a key or costs anything.
 */
final class DocsLabRunnerTest extends TestCase
{
    private function unrunnableTest(): LabTest
    {
        // `mode()` is derived from the kind, so an unknown kind names an
        // undeclared mode -- which the harness refuses while resolving,
        // before it builds a request.
        return new LabTest(
            testId: 0,
            id: 'unrunnable',
            slug: null,
            lab: 'documents',
            title: 'A test whose mode does not exist',
            brief: 'Produce something.',
            structural: 'Irrelevant: this can never reach a checker.',
            semantic: 'Irrelevant: this can never reach a reviewer.',
            kind: 'nonexistent',
            mustUseKinds: [],
            expectsPause: false,
            input: [],
            referenceGraph: null,
            referenceIds: [],
            digest: '',
            status: 'approved',
        );
    }

    public function test_a_build_that_never_completes_is_not_a_semantic_failure(): void
    {
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));

        $report = (new DocLabRunner($artifacts))->run($this->unrunnableTest(), now());

        $this->assertSame(Outcome::Fail, $report->structural->outcome, 'the build failing is a structural fact');
        $this->assertSame(
            Outcome::Unknown,
            $report->semantic->outcome,
            'a document that was never written must not be reported as a document that was bad',
        );

        @rmdir($artifacts->directory());
    }

    public function test_an_unjudged_run_is_not_clean(): void
    {
        // `unknown` is not a pass. Counting open questions as successes is how a
        // harness starts reporting green for runs nobody graded, and the exit
        // code of `lab:docs` is derived from exactly this.
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));

        $report = (new DocLabRunner($artifacts))->run($this->unrunnableTest(), now());

        $this->assertFalse($report->isClean());

        @rmdir($artifacts->directory());
    }

    public function test_the_report_says_what_went_wrong_rather_than_just_failing(): void
    {
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));

        $report = (new DocLabRunner($artifacts))->run($this->unrunnableTest(), now());

        $this->assertStringContainsString('did not complete', $report->structural->reasoning);
        $this->assertNull($report->artifactPath, 'no document was written, so there is no file to offer');
        $this->assertSame([], $report->observations, 'there was nothing to observe');

        @rmdir($artifacts->directory());
    }
}
