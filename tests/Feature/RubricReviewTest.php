<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Rendering;
use App\Lab\Docs\RubricReview;
use App\Lab\Docs\RubricVerdict;
use App\Lab\Tests\LabTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Usage;
use Tests\TestCase;
use ZipArchive;

/**
 * The rubric review (document-builder plan 1.4), offline: the arithmetic is code,
 * code-establishable gates never reach a model, an unrenderable document is
 * UNJUDGED rather than zero, and a real review sends the rendered PDF to the
 * configured reviewer model.
 */
final class RubricReviewTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = storage_path('framework/testing/rubric-'.bin2hex(random_bytes(4)));
        File::ensureDirectoryExists($this->dir);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    private function test(): LabTest
    {
        return new LabTest(
            testId: 0, id: 'rubric', slug: null, lab: 'documents', title: 'Rubric check',
            brief: 'A one-page memo.', structural: 'A valid document.', semantic: 'Reads as a memo.',
            kind: 'document', mustUseKinds: [], expectsPause: false, input: [], referenceGraph: null,
            referenceIds: [], digest: '', status: 'approved',
        );
    }

    /** A minimal valid OOXML package -- enough to pass the corrupt check. */
    private function package(): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'doc.docx';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<Types/>');
        $zip->close();

        return $path;
    }

    private function pdf(): string
    {
        $path = $this->dir.DIRECTORY_SEPARATOR.'doc.pdf';
        file_put_contents($path, "%PDF-1.7\n<< /Type /Page >>\n%%EOF");

        return $path;
    }

    public function test_the_weights_are_the_published_starting_point_and_sum_to_one(): void
    {
        $this->assertSame(1.0, round(array_sum(RubricVerdict::WEIGHTS), 10));
        $this->assertSame(0.30, RubricVerdict::WEIGHTS['correctness']);
        $this->assertSame(0.25, RubricVerdict::WEIGHTS['visual_design']);
    }

    public function test_the_score_is_the_weighted_sum_and_any_gate_zeroes_it(): void
    {
        $dims = ['correctness' => 90, 'visual_design' => 80, 'editability' => 70, 'audience_fit' => 60, 'accessibility' => 50];

        $this->assertSame(75.0, RubricVerdict::judged($dims, [], [], '')->score());
        $this->assertSame(0.0, RubricVerdict::judged($dims, ['wrong_calculation'], [], '')->score());
    }

    public function test_scores_are_clamped_and_unknown_gates_ignored(): void
    {
        $verdict = RubricVerdict::judged(['correctness' => 140, 'visual_design' => -5], ['not_a_gate'], [], '');

        $this->assertSame(100, $verdict->dimensions['correctness']);
        $this->assertSame(0, $verdict->dimensions['visual_design']);
        $this->assertSame([], $verdict->gatesHit);
    }

    /**
     * Anthropic's structured outputs refuse `minimum` / `maximum` on a number
     * with a 400, so every review came back not-judged. Prism's fake accepts
     * any schema, which is why no other test here saw it; the bounds live in
     * RubricVerdict's clamp instead.
     */
    public function test_the_schema_carries_no_keyword_the_api_refuses(): void
    {
        $json = json_encode(RubricReview::schema()->toArray(), JSON_THROW_ON_ERROR);

        foreach (['"minimum"', '"maximum"', '"maxItems"', '"minItems"', '"exclusiveMinimum"', '"exclusiveMaximum"', '"multipleOf"'] as $refused) {
            $this->assertStringNotContainsString($refused, $json);
        }
    }

    public function test_not_judged_is_not_zero(): void
    {
        $this->assertNull(RubricVerdict::notJudged('no renderer')->score());
    }

    public function test_a_corrupt_file_trips_the_gate_without_asking_a_model(): void
    {
        $fake = Prism::fake([]);
        $path = $this->dir.DIRECTORY_SEPARATOR.'garbage.docx';
        file_put_contents($path, 'not a zip');

        $verdict = (new RubricReview)->review($this->test(), ArtifactEvidence::from('document', []), Rendering::failed('irrelevant'), $path, 'scope-1');

        $this->assertSame(['corrupt'], $verdict->gatesHit);
        $this->assertSame(0.0, $verdict->score());
        $fake->assertCallCount(0);
    }

    public function test_an_unrenderable_document_is_unjudged_not_zero(): void
    {
        $fake = Prism::fake([]);

        $verdict = (new RubricReview)->review($this->test(), ArtifactEvidence::from('document', []), Rendering::failed('LibreOffice is not available here'), $this->package(), 'scope-2');

        $this->assertFalse($verdict->judged);
        $this->assertNull($verdict->score());
        $this->assertStringContainsString('could not be rendered', (string) $verdict->notJudgedBecause);
        $fake->assertCallCount(0);
    }

    public function test_a_review_sends_the_pdf_to_the_reviewer_model_and_reads_the_rubric_back(): void
    {
        $fake = Prism::fake([
            StructuredResponseFake::make()
                ->withStructured([
                    'scores' => ['correctness' => 92, 'visual_design' => 81, 'editability' => 88, 'audience_fit' => 85, 'accessibility' => 79],
                    'gates' => ['missing_required_content' => false, 'wrong_calculation' => false, 'broken_required_feature' => false, 'clipped_or_unreadable' => false],
                    'defects' => [['location' => 'page 1, heading', 'dimension' => 'visual_design', 'severity' => 'minor', 'description' => 'Heading spacing is tight.']],
                    'summary' => 'Professional, minor polish.',
                ])
                ->withUsage(new Usage(1800, 220)),
        ]);

        $verdict = (new RubricReview('claude-reviewer-under-test'))->review(
            $this->test(),
            ArtifactEvidence::from('document', []),
            Rendering::rendered($this->pdf(), 1),
            $this->package(),
            'scope-3',
        );

        $this->assertTrue($verdict->judged);
        // 0.3*92 + 0.25*81 + 0.2*88 + 0.15*85 + 0.1*79 = 27.6 + 20.25 + 17.6 + 12.75 + 7.9
        $this->assertSame(86.1, $verdict->score());
        $this->assertCount(1, $verdict->defects);
        $this->assertSame(1800, $verdict->usage['prompt_tokens']);

        $fake->assertRequest(function (array $requests): void {
            $this->assertSame('claude-reviewer-under-test', $requests[0]->model());
            $user = collect($requests[0]->messages())->first(fn ($m) => $m instanceof UserMessage);
            $this->assertNotNull($user, 'No user message was sent.');
            $this->assertCount(1, $user->documents(), 'The rendered PDF was not attached to the review.');
        });
    }
}
