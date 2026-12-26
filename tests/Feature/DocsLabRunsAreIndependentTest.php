<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Tests\LabTest;
use ReflectionProperty;
use Tests\TestCase;

/**
 * Every run is its own trial.
 *
 * ## The defect this pins, which invalidated a published finding
 *
 * A harness session is addressed by participant AND scope, and the same address
 * resolves the same DURABLE thread — correct for an assistant, wrong for a lab.
 * The runner scoped by scenario id, so every run continued the previous one's
 * conversation. The workbook thread reached **3,580 messages**: the agent was
 * handed thousands of turns of its own earlier attempts, and the reviewer's
 * criticism of them, before it ever saw the brief.
 *
 * The verdicts drifted, and the drift was reported as a finding about
 * `holy-sheet` — that an agent would not reach for its formatting. It was not
 * true. Four runs on fresh scopes used typed columns and frozen panes **4/4**
 * against the UNMODIFIED schema; the contaminated runs used neither. On a clean
 * thread the scenario passes with `"$"#,##0.00`, `0.0%` and frozen panes.
 *
 * A lab that lets trials contaminate each other does not report the model's
 * behaviour, it reports its own history. That is the same class as a harness
 * quietly taking the best of three runs, which this lab's own docblock already
 * refuses — this was the same failure in the other direction, accumulating the
 * WORST of every run.
 *
 * These assertions need no model and no key: the scope is assigned before the
 * build is attempted, and the build here cannot start.
 */
final class DocsLabRunsAreIndependentTest extends TestCase
{
    private function test(): LabTest
    {
        // An unrunnable kind, so mode resolution fails immediately and nothing
        // is sent anywhere. The run id is assigned before that.
        return new LabTest(
            testId: 0,
            id: 'isolation',
            slug: null,
            lab: 'documents',
            title: 'Isolation',
            brief: 'Produce something.',
            structural: 'n/a',
            semantic: 'n/a',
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

    private function runIdAfterARun(DocLabRunner $runner): string
    {
        $runner->run($this->test(), now());

        return (string) (new ReflectionProperty(DocLabRunner::class, 'runId'))->getValue($runner);
    }

    public function test_two_runs_of_one_scenario_do_not_share_a_conversation(): void
    {
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));

        $first = $this->runIdAfterARun(new DocLabRunner($artifacts));
        $second = $this->runIdAfterARun(new DocLabRunner($artifacts));

        $this->assertNotSame(
            $first,
            $second,
            'two runs of the same scenario produced the same session scope, so the second inherited the first',
        );

        @rmdir($artifacts->directory());
    }

    public function test_even_the_same_runner_reused_starts_a_fresh_trial(): void
    {
        // The likelier shape in practice: `lab:docs` holds one runner and calls
        // it per scenario, and a caller could reasonably loop it over the same
        // brief. Isolation cannot depend on getting a new object.
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));
        $runner = new DocLabRunner($artifacts);

        $this->assertNotSame($this->runIdAfterARun($runner), $this->runIdAfterARun($runner));

        @rmdir($artifacts->directory());
    }

    public function test_a_run_id_is_actually_assigned(): void
    {
        // Guards the guard. If `runId` were never set, both assertions above
        // would compare '' with '' — and quietly pass while every run shared a
        // scope, which is precisely the bug they exist to catch.
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));

        $this->assertNotSame('', $this->runIdAfterARun(new DocLabRunner($artifacts)));

        @rmdir($artifacts->directory());
    }
}
