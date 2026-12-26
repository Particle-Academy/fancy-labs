<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocLabRunner;
use App\Lab\Docs\DocTools;
use App\Lab\Tests\LabTest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;
use ReflectionMethod;
use Tests\TestCase;

/**
 * The semantic reviewer is shown the WHOLE text of a `.docx`.
 *
 * It was shown the first 15 `<w:t>` runs, each cut at 120 characters, and
 * nothing from headers, footers or footnotes. A writer splits a cover block into
 * one run per label and value, so 15 runs ended inside the opening paragraph.
 * Run 712 (test-25) came back UNKNOWN because "the observations do not show the
 * fee table's line items, the explicit 6%/$8,490 expense cap, phase durations,
 * or the out-of-scope list"; every one of them was in the file, on 125 runs the
 * reviewer never saw. Run 706 was worse: the same document FAILED for an expense
 * cap stated twice in it. A reader that reports "not there" when it means "I did
 * not look" makes every verdict downstream confidently wrong.
 *
 * The fixture (tests/Fixtures/docs/table-and-figure.docx, rebuilt by the script
 * beside it) puts each fact where the old reader could not reach it.
 */
final class DocumentEvidenceReadsTheWholeDocumentTest extends TestCase
{
    use RefreshDatabase;

    private const FIXTURE = __DIR__.'/../Fixtures/docs/table-and-figure.docx';

    private function evidence(): string
    {
        $parts = Artifacts::partsOf(self::FIXTURE);
        $this->assertArrayHasKey('word/document.xml', $parts, 'The fixture did not open; every assertion below would be about nothing.');

        return implode("\n", ArtifactEvidence::from(DocTools::KIND_DOCUMENT, $parts)->forReview());
    }

    public function test_text_past_the_fifteenth_run_and_past_120_characters_is_seen(): void
    {
        $evidence = $this->evidence();

        $this->assertStringContainsString('expenses capped at 6% of fees ($8,490) for a ceiling of $149,990.', $evidence);
        $this->assertStringContainsString('Data migration between systems', $evidence);
    }

    public function test_runs_are_joined_into_paragraphs_not_listed_as_fragments(): void
    {
        $this->assertStringContainsString(
            'Harbor & Pike Consulting proposes a nine-week, three-phase assessment of the supply-chain data platform.',
            $this->evidence(),
        );
    }

    public function test_a_table_is_read_row_by_row_with_its_cells(): void
    {
        $evidence = $this->evidence();

        $this->assertStringContainsString('Phase | Duration | Fee (USD)', $evidence);
        $this->assertStringContainsString('Assessment | 4 weeks | $68,500', $evidence);
        $this->assertStringContainsString('Total fees | $141,500', $evidence);
    }

    public function test_a_figure_is_reported_with_its_alt_text_and_its_caption(): void
    {
        $evidence = $this->evidence();

        $this->assertStringContainsString('[figure: Bar chart of fees by phase: Assessment is the largest]', $evidence);
        $this->assertStringContainsString('Figure 1. Fees by phase', $evidence);
    }

    public function test_headers_footers_and_footnotes_are_read(): void
    {
        $evidence = $this->evidence();

        $this->assertStringContainsString('[header] Confidential: Draft Proposal', $evidence);
        $this->assertStringContainsString('[footer] Proposal for Greystone Foods, page 1', $evidence);
        $this->assertStringContainsString('[footnote 1] Migration is priced separately once the roadmap is reviewed.', $evidence);
    }

    public function test_a_text_box_is_read_once_and_not_inside_its_anchor_paragraph(): void
    {
        $evidence = $this->evidence();

        // Word writes a text box twice: a DrawingML choice and a VML fallback.
        $this->assertSame(1, substr_count($evidence, 'Countersign by 18 November 2026'));
        $this->assertStringContainsString('Next step: see the acceptance block.', $evidence);
        $this->assertStringContainsString('[text box] Countersign by 18 November 2026', $evidence);
    }

    public function test_the_reviewer_is_told_the_text_is_complete(): void
    {
        $this->assertMatchesRegularExpression('/document text: read in full, \d+ characters/', $this->evidence());
    }

    public function test_truncation_happens_only_at_the_configured_limit_and_says_so(): void
    {
        config(['lab.evidence_text_chars' => 300]);

        $evidence = $this->evidence();

        $this->assertMatchesRegularExpression('/document text: TRUNCATED at the 300-character limit, showing \d+ of \d+ characters/', $evidence);
        $this->assertStringNotContainsString('Data migration between systems', $evidence);
        // Cut at a paragraph boundary, so no fact is shown half-stated: the
        // long expense-cap paragraph is either whole or absent.
        $this->assertStringNotContainsString('professional fees of $141,500 are', $evidence);
    }

    public function test_a_stored_docx_can_be_re_judged_without_a_build(): void
    {
        $fake = Prism::fake([TextResponseFake::make()->withText('PASS the fee table states every phase.')]);

        $this->artisan('docs:replay-review', [
            'path' => self::FIXTURE,
            '--kind' => DocTools::KIND_DOCUMENT,
            '--brief' => 'A proposal.',
            '--semantic' => 'States the fee per phase.',
        ])->expectsOutputToContain('OUTCOME: pass')->assertSuccessful();

        $fake->assertRequest(function (array $requests): void {
            $this->assertCount(1, $requests, 'A replay is ONE review call: no build, no rubric.');
            $this->assertStringContainsString('Assessment | 4 weeks | $68,500', (string) $requests[0]->prompt().json_encode(array_map(static fn ($m) => $m->content ?? null, $requests[0]->messages())));
        });
    }

    public function test_the_semantic_reviewer_prompt_carries_the_table_and_the_footer(): void
    {
        $fake = Prism::fake([TextResponseFake::make()->withText('PASS it is all there.')]);

        $test = new LabTest(
            testId: 0,
            id: 'whole-document',
            slug: null,
            lab: 'documents',
            title: 'Whole document',
            brief: 'A proposal.',
            structural: 'Any valid document.',
            semantic: 'States the fee per phase.',
            kind: DocTools::KIND_DOCUMENT,
            mustUseKinds: [],
            expectsPause: false,
            input: [],
            referenceGraph: null,
            referenceIds: [],
            digest: '',
            status: 'approved',
        );
        $runner = new DocLabRunner(new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4)))));
        $evidence = ArtifactEvidence::from(DocTools::KIND_DOCUMENT, Artifacts::partsOf(self::FIXTURE));

        (new ReflectionMethod($runner, 'review'))->invoke($runner, $test, $evidence);

        $fake->assertRequest(function (array $requests): void {
            $this->assertNotEmpty($requests, 'The reviewer made no request at all.');
            $sent = (string) $requests[0]->prompt();
            foreach ($requests[0]->messages() as $message) {
                $sent .= "\n".(is_string($message->content ?? null) ? $message->content : '');
            }
            $this->assertStringContainsString('Roadmap | 2 weeks | $31,000', $sent);
            $this->assertStringContainsString('[footer] Proposal for Greystone Foods', $sent);
        });
    }
}
