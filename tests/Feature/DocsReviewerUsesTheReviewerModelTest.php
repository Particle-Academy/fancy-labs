<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Tests\LabTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use ReflectionMethod;
use Tests\TestCase;

/**
 * `FLABS_REVIEWER_MODEL` reaches the documents reviewer.
 *
 * The flow path pinned it (RunLaneJob) but the documents reviewer session never
 * called `usingModel`, so it ran on whatever the harness defaulted to: setting the
 * reviewer model changed nothing for documents, silently. The document-builder
 * plan (item 1.2) depends on choosing the judge deliberately — a vision-capable
 * reviewer, held fixed across passes — so the setting has to be real.
 *
 * Asserted on the request that actually went out (Prism's fake records it), not
 * on the config value, which would pass whether or not anything read it.
 */
final class DocsReviewerUsesTheReviewerModelTest extends TestCase
{
    use RefreshDatabase;

    private function review(): void
    {
        $test = new LabTest(
            testId: 0,
            id: 'reviewer-model',
            slug: null,
            lab: 'documents',
            title: 'Reviewer model check',
            brief: 'A memo.',
            structural: 'Any valid document.',
            semantic: 'Reads as a memo.',
            kind: 'document',
            mustUseKinds: [],
            expectsPause: false,
            input: [],
            referenceGraph: null,
            referenceIds: [],
            digest: '',
            status: 'approved',
        );
        $runner = new DocLabRunner(new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4)))));
        $evidence = ArtifactEvidence::from('document', []);

        (new ReflectionMethod($runner, 'review'))->invoke($runner, $test, $evidence);
    }

    public function test_the_documents_reviewer_runs_on_the_configured_reviewer_model(): void
    {
        config(['lab.reviewer_model' => 'claude-reviewer-under-test']);
        $fake = Prism::fake([TextResponseFake::make()->withText('PASS it reads as a memo.')]);

        $this->review();

        $fake->assertRequest(function (array $requests): void {
            $this->assertNotEmpty($requests, 'The reviewer made no request at all.');
            $this->assertSame('claude-reviewer-under-test', $requests[0]->model());
        });
    }

    public function test_without_a_reviewer_model_the_harness_default_is_used(): void
    {
        config(['lab.reviewer_model' => null]);
        $fake = Prism::fake([TextResponseFake::make()->withText('PASS it reads as a memo.')]);

        $this->review();

        $default = config('prism-harness.agent.model');
        $this->assertIsString($default, 'The harness default-model key moved; this test would otherwise compare nothing.');
        $this->assertNotSame('', $default);

        $fake->assertRequest(function (array $requests) use ($default): void {
            $this->assertSame($default, $requests[0]->model());
        });
    }
}
