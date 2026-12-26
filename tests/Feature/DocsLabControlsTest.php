<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use App\Lab\Docs\ReferenceDocuments;
use App\Lab\Docs\StructuralCheck;
use App\Lab\Outcome;
use DarkSlide\Agent as DarkSlideAgent;
use HolySheet\Agent as HolySheetAgent;
use LastWord\Agent as LastWordAgent;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The document lab's checker, tested without a model in the loop.
 *
 * ## Why this runs offline
 *
 * The lab's verdict has two halves and only one needs an LLM. The structural
 * check is a machine reading bytes and the evidence reader is a machine counting
 * what is in them, so both are proved here on every push, with no API key and no
 * cost.
 *
 * That matters more than convenience. A lab whose own correctness can only be
 * demonstrated by running the thing it measures has no ground to stand on: when
 * a scenario goes red the first question is always "is the checker right?", and
 * a checker with no tests of its own cannot answer it.
 *
 * ## The two controls
 *
 * Both are documents nobody's agent built:
 *
 * - the **premium** reference must PASS, so a red scenario means the agent
 *   rather than a broken writer or an unsatisfiable expectation;
 * - the **plain** reference must OPEN and be reported as carrying no
 *   presentation, so "does it have flair" is demonstrably capable of a negative
 *   answer.
 *
 * Without the second, this lab could be green for exactly the failure it exists
 * to catch.
 */
final class DocsLabControlsTest extends TestCase
{
    /** @return list<array{string}> */
    public static function kinds(): array
    {
        return array_map(fn (string $kind): array => [$kind], DocTools::KINDS);
    }

    /**
     * @param  array<string,mixed>  $schema
     * @return array<string,string>
     */
    private function writeReference(string $kind, array $schema): array
    {
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));
        $path = $artifacts->pathFor($kind, DocTools::extensionFor($kind));

        match ($kind) {
            DocTools::KIND_WORKBOOK => HolySheetAgent::write($schema, $path),
            DocTools::KIND_DECK => DarkSlideAgent::write($schema, $path),
            DocTools::KIND_DOCUMENT => LastWordAgent::write($schema, $path),
        };

        $parts = Artifacts::partsOf($path);
        @unlink($path);
        @rmdir($artifacts->directory());

        return $parts;
    }

    // ─── the structural check ────────────────────────────────────────────

    /**
     * The control that disambiguates a red. If this fails, the finding is about
     * the writer or the expectation, never about an agent.
     */
    #[DataProvider('kinds')]
    public function test_the_premium_reference_is_structurally_sound(string $kind): void
    {
        $verdict = (new StructuralCheck)->judge($kind, $this->writeReference($kind, ReferenceDocuments::premium($kind)));

        $this->assertSame(Outcome::Pass, $verdict->outcome, $verdict->reasoning);
    }

    /**
     * The distinction the whole two-verdict design rests on: a document with no
     * formatting in it is structurally perfect. What is wrong with it is a
     * different question, asked by a different judge.
     */
    #[DataProvider('kinds')]
    public function test_the_plain_reference_is_structurally_sound_too(string $kind): void
    {
        $verdict = (new StructuralCheck)->judge($kind, $this->writeReference($kind, ReferenceDocuments::plain($kind)));

        $this->assertSame(Outcome::Pass, $verdict->outcome, $verdict->reasoning);
    }

    #[DataProvider('kinds')]
    public function test_nothing_at_all_is_not_a_document(string $kind): void
    {
        $verdict = (new StructuralCheck)->judge($kind, []);

        $this->assertSame(Outcome::Fail, $verdict->outcome);
        $this->assertStringContainsString('no readable package', $verdict->reasoning);
    }

    /**
     * Mutation-verified rather than assumed. A check never shown to fail is a
     * check nobody can rely on.
     */
    public function test_a_removed_required_part_is_caught(): void
    {
        $parts = $this->writeReference(DocTools::KIND_DOCUMENT, ReferenceDocuments::premium(DocTools::KIND_DOCUMENT));
        unset($parts['word/styles.xml']);

        $verdict = (new StructuralCheck)->judge(DocTools::KIND_DOCUMENT, $parts);

        $this->assertSame(Outcome::Fail, $verdict->outcome);
        $this->assertStringContainsString('word/styles.xml', $verdict->reasoning);
    }

    public function test_a_malformed_part_is_caught(): void
    {
        $parts = $this->writeReference(DocTools::KIND_WORKBOOK, ReferenceDocuments::premium(DocTools::KIND_WORKBOOK));
        $parts['xl/styles.xml'] = '<styleSheet><fonts>';

        $verdict = (new StructuralCheck)->judge(DocTools::KIND_WORKBOOK, $parts);

        $this->assertSame(Outcome::Fail, $verdict->outcome);
        $this->assertStringContainsString('well-formed', $verdict->reasoning);
    }

    /**
     * The failure that survives every cheaper check: the package unzips, every
     * part parses, and the thing a relationship names is absent. Readers usually
     * repair this silently, which is worse than an error — the document opens,
     * something is missing, and nobody is told which.
     */
    public function test_a_dangling_relationship_is_caught(): void
    {
        $parts = $this->writeReference(DocTools::KIND_DECK, ReferenceDocuments::premium(DocTools::KIND_DECK));
        $parts['ppt/_rels/presentation.xml.rels'] = str_replace(
            '</Relationships>',
            '<Relationship Id="rIdGhost" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide99.xml"/></Relationships>',
            $parts['ppt/_rels/presentation.xml.rels'],
        );

        $verdict = (new StructuralCheck)->judge(DocTools::KIND_DECK, $parts);

        $this->assertSame(Outcome::Fail, $verdict->outcome);
        $this->assertStringContainsString('slide99.xml', $verdict->reasoning);
    }

    // ─── the evidence reader ─────────────────────────────────────────────

    #[DataProvider('kinds')]
    public function test_the_premium_reference_reads_as_carrying_presentation(string $kind): void
    {
        $evidence = ArtifactEvidence::from($kind, $this->writeReference($kind, ReferenceDocuments::premium($kind)));

        $this->assertFalse(
            $evidence->isPlain(),
            'the premium reference read as plain: '.implode(', ', $evidence->observations),
        );
    }

    /**
     * Without this the lab could be green for a document with no formatting
     * whatsoever, which is the exact failure it exists to catch.
     */
    #[DataProvider('kinds')]
    public function test_the_plain_reference_reads_as_plain(string $kind): void
    {
        $evidence = ArtifactEvidence::from($kind, $this->writeReference($kind, ReferenceDocuments::plain($kind)));

        $this->assertTrue(
            $evidence->isPlain(),
            'the plain reference read as styled, so "has flair" cannot fail: '
            .implode(', ', $evidence->observations),
        );
    }

    /**
     * A reference deck's content is ON the slide.
     *
     * Both reference decks used pixel-looking coordinates while dark-slide stores
     * 0..1 fractions of the slide, and the two failed differently:
     *
     * - PREMIUM (`x => 100, w => 800`) put every text box about a hundred
     *   slide-widths to the right. It still passed as premium, because nothing
     *   asked where anything was — so the control that exists to prove the
     *   checker CAN pass was blank when opened.
     * - PLAIN (`x => 0, w => 900`) was anchored at the slide's origin with a box
     *   hundreds of slide-widths wide. Absurd, but its top-left text was on the
     *   slide and visible, so the reader correctly calls it "crosses the right
     *   and bottom edge" rather than invisible. This test would still pass for it
     *   on the old coordinates, and that is right — it is kept here because the
     *   corrected coordinates should stay on the slide, not because it was lost.
     *
     * Asserted against the READER's own verdict rather than by re-deriving
     * geometry here, so the test exercises the thing that caught it.
     *
     * @return iterable<string,array{string}>
     */
    public static function referenceDecks(): iterable
    {
        yield 'premium deck' => ['premium'];
        yield 'plain deck' => ['plain'];
    }

    #[DataProvider('referenceDecks')]
    public function test_a_reference_deck_puts_its_content_on_the_slide(string $which): void
    {
        $schema = $which === 'plain'
            ? ReferenceDocuments::plain(DocTools::KIND_DECK)
            : ReferenceDocuments::premium(DocTools::KIND_DECK);

        $review = implode("\n", ArtifactEvidence::from(
            DocTools::KIND_DECK,
            $this->writeReference(DocTools::KIND_DECK, $schema),
        )->forReview());

        // Positive first: a reader that reports no layout would pass the
        // negative below trivially.
        $this->assertStringContainsString('layout, listed BACK to FRONT', $review);
        $this->assertStringNotContainsString(
            'ENTIRELY OFF THE SLIDE',
            $review,
            "the {$which} reference deck has content nobody can see:\n{$review}",
        );
    }

    /**
     * "no merged regions" is a fact the reviewer needs. An omitted line reads as
     * "not measured", and the two send a reader somewhere different.
     */
    public function test_the_evidence_states_what_is_absent(): void
    {
        $evidence = ArtifactEvidence::from(
            DocTools::KIND_WORKBOOK,
            $this->writeReference(DocTools::KIND_WORKBOOK, ReferenceDocuments::plain(DocTools::KIND_WORKBOOK)),
        );

        $this->assertStringContainsString('no ', implode(', ', $evidence->observations));
    }

    /**
     * The comparison the reviewer is really being handed. If the two references
     * produced the same counts, the evidence would be decoration.
     */
    #[DataProvider('kinds')]
    public function test_the_two_references_separate_on_the_same_measurements(string $kind): void
    {
        $premium = ArtifactEvidence::from($kind, $this->writeReference($kind, ReferenceDocuments::premium($kind)));
        $plain = ArtifactEvidence::from($kind, $this->writeReference($kind, ReferenceDocuments::plain($kind)));

        $this->assertGreaterThan(array_sum($plain->discretionary), array_sum($premium->discretionary));
    }

    /**
     * A count cannot answer "does it wear the brand it was given".
     *
     * The first live run proved it: the reviewer returned UNKNOWN on a deck and
     * was RIGHT to — `brand fonts: 2` does not say whether they are the two
     * typefaces the brief named, and `theme colours: 12` does not say whether
     * the hexes are the three it asked for. So anything a brief can name
     * specifically is reported as the value found, not as a tally.
     */
    public function test_the_evidence_reports_named_values_not_just_counts(): void
    {
        $evidence = ArtifactEvidence::from(
            DocTools::KIND_DECK,
            $this->writeReference(DocTools::KIND_DECK, ReferenceDocuments::premium(DocTools::KIND_DECK)),
        );

        $review = implode('
', $evidence->forReview());

        // The premium deck names these; the reviewer has to be able to see them.
        $this->assertStringContainsString('Playfair Display', $review);
        $this->assertStringContainsString('Inter', $review);
        $this->assertStringContainsString('F97316', $review);
    }

    public function test_the_workbook_evidence_shows_the_actual_number_formats(): void
    {
        // "no number formats" and "formats: currency, percent" send a reader to
        // completely different places, and only the second can be checked.
        $evidence = ArtifactEvidence::from(
            DocTools::KIND_WORKBOOK,
            $this->writeReference(DocTools::KIND_WORKBOOK, ReferenceDocuments::premium(DocTools::KIND_WORKBOOK)),
        );

        $this->assertStringContainsString('$', implode('
', $evidence->forReview()));
    }

    public function test_the_plain_references_offer_no_such_values(): void
    {
        // The control, again: if the plain documents also reported brand fonts
        // and currency formats, the values would prove nothing.
        $deck = ArtifactEvidence::from(
            DocTools::KIND_DECK,
            $this->writeReference(DocTools::KIND_DECK, ReferenceDocuments::plain(DocTools::KIND_DECK)),
        );

        $review = implode('
', $deck->forReview());

        $this->assertStringNotContainsString('Playfair Display', $review);
        $this->assertStringNotContainsString('F97316', $review);
    }

    /**
     * Every writer's schema must actually RESOLVE.
     *
     * The test that was missing, and the omission that cost a false finding.
     * `DocTools::schemaFor()` called `HolySheet\Schema\Schema::jsonSchema()` —
     * a class that does not exist, because holy-sheet publishes its schema as
     * `Agent::toolDefinition()` while its two siblings publish
     * `Schema::jsonSchema()`. So `describe_workbook_schema` threw on every call,
     * the agent built a workbook having never seen the contract, and the lab
     * reported the resulting unformatted spreadsheet as a defect in holy-sheet.
     *
     * Nothing caught it because every other test writes documents by hand and
     * never asks a package what its schema is. An agent-facing lab that cannot
     * hand over the contract is not measuring the package; it is measuring what
     * the model can guess.
     */
    #[DataProvider('kinds')]
    public function test_every_writer_publishes_a_schema_the_lab_can_hand_over(string $kind): void
    {
        $schema = DocTools::schemaFor($kind);

        $this->assertNotSame([], $schema, DocTools::packageFor($kind).' hands the agent nothing');

        // An object with no properties is the same failure wearing a nicer
        // shape: it resolves, it is not empty, and it tells the model nothing.
        $this->assertArrayHasKey(
            'properties',
            $schema,
            DocTools::packageFor($kind).' publishes a schema with no properties in it',
        );
    }

    /**
     * The describe TOOL, not just the accessor behind it.
     *
     * The accessor being right and the tool being broken are different
     * failures, and only the tool is what an agent ever touches.
     */
    #[DataProvider('kinds')]
    public function test_the_describe_tool_returns_that_schema(string $kind): void
    {
        $artifacts = new Artifacts(storage_path('framework/testing/lab-'.bin2hex(random_bytes(4))));
        $tool = (new DocTools($artifacts))->describeFor($kind);

        $handed = json_decode($tool->handle(), true);

        $this->assertIsArray($handed);
        $this->assertArrayHasKey('properties', $handed);

        @rmdir($artifacts->directory());
    }

    /**
     * A long value must never read as an absent one.
     *
     * The patterns capped the capture with a bounded quantifier, which does not
     * truncate a long value — it fails to match it. A 135-character speaker note
     * reading "Open on the revenue number, not the agenda: lead with EMEA at
     * $2.10M..." was reported as "no speaker note text" beside a count of
     * `speaker notes: 1`, and the reviewer correctly failed the deck on that
     * contradiction. The note was present, correct, and exactly what the brief
     * asked for.
     *
     * An evidence reader that claims absence when it means "I did not look
     * properly" makes every verdict downstream confidently wrong, so length is
     * no longer allowed to decide whether something is seen.
     */
    public function test_a_long_value_is_truncated_not_dropped(): void
    {
        $deck = ReferenceDocuments::premium(DocTools::KIND_DECK);

        // Comfortably past any cap that has ever been in these patterns.
        $deck['slides'][0]['notes'] = 'Open on the revenue number, not the agenda: lead with EMEA at '
            .'$2.10M as the standout figure before walking through North and South, and land the '
            .'quarter on growth rather than on absolute revenue.';

        $evidence = ArtifactEvidence::from(
            DocTools::KIND_DECK,
            $this->writeReference(DocTools::KIND_DECK, $deck),
        );

        $review = implode('
', $evidence->forReview());

        $this->assertStringNotContainsString('no speaker note text', $review);
        $this->assertStringContainsString('Open on the revenue number', $review);
    }

    /**
     * The contradiction itself, made impossible.
     *
     * "speaker notes: 1" beside "no speaker note text" cannot both be true, and
     * a reviewer handed both has to guess which to believe.
     */
    public function test_a_counted_part_is_never_reported_as_having_no_content(): void
    {
        $evidence = ArtifactEvidence::from(
            DocTools::KIND_DECK,
            $this->writeReference(DocTools::KIND_DECK, ReferenceDocuments::premium(DocTools::KIND_DECK)),
        );

        $review = implode('
', $evidence->forReview());

        if (str_contains($review, 'speaker notes: ') && ! str_contains($review, 'no speaker notes')) {
            $this->assertStringNotContainsString(
                'no speaker note text',
                $review,
                'the evidence counts a notes part and reports it as empty in the same breath',
            );
        }

        $this->addToAssertionCount(1);
    }

    /**
     * Evidence is read out of XML, so it must be DECODED before anyone sees it.
     *
     * A currency format is stored as `&quot;$&quot;#,##0.00`. Rendered verbatim
     * it put entity noise in front of both the reviewer and the person reading
     * the page, and the model then has to guess whether `&quot;` is part of the
     * format. It is not; it is a quote.
     */
    public function test_evidence_values_are_decoded_not_raw_xml(): void
    {
        $evidence = ArtifactEvidence::from(
            DocTools::KIND_WORKBOOK,
            $this->writeReference(DocTools::KIND_WORKBOOK, ReferenceDocuments::premium(DocTools::KIND_WORKBOOK)),
        );

        $review = implode('
', $evidence->forReview());

        $this->assertStringNotContainsString('&quot;', $review);
        $this->assertStringContainsString('"$"#,##0.00', $review);
    }

    // ─── the brief catalogue ─────────────────────────────────────────────
}
