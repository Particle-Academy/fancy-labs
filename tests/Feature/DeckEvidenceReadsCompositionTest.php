<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use DarkSlide\Agent as DarkSlideAgent;
use Tests\TestCase;

/**
 * The evidence a reviewer gets for a deck says where things ARE.
 *
 * ## The defect
 *
 * The first composition trial the Overseer drafted asked spatial questions — an
 * off-axis headline, a type ratio of at least 3x, an accent shape overlapping a
 * text block and sitting in front of it. The reviewer returned UNKNOWN:
 *
 *   "the observations list fonts, colors, shape/text counts but give no
 *    positional, sizing, or z-order data"
 *
 * It was right. The evidence reader reported `shapes: 7` and the theme fonts.
 * Every spatial answer was in the file and the reader discarded all of them, so
 * any trial about composition was unjudgeable by construction.
 *
 * ## Why the deck is built here rather than read from a stored artifact
 *
 * The real trial deck lives under `storage/`, which is not committed. So the
 * test writes a deck with KNOWN geometry through the same writer the lab uses,
 * then reads it back — which also means it exercises writer and reader together,
 * the chain the lab exists to test.
 */
final class DeckEvidenceReadsCompositionTest extends TestCase
{
    private function evidenceFor(array $elements): array
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'composition-'.bin2hex(random_bytes(4)).'.pptx';

        DarkSlideAgent::write([
            'id' => 'composition-probe',
            'title' => 'Composition probe',
            'theme' => [
                'name' => 'probe',
                'colors' => ['background' => '#12141B', 'text' => '#F3EFE6', 'muted' => '#8A8F9C', 'accent' => '#FF5A36', 'surface' => '#1B1E27'],
                'fonts' => ['heading' => 'Bebas Neue', 'body' => 'Inter'],
            ],
            'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => $elements]],
        ], $path);

        try {
            return ArtifactEvidence::from(DocTools::KIND_DECK, Artifacts::partsOf($path))->forReview();
        } finally {
            @unlink($path);
        }
    }

    /** The composition from the first live trial, in known fractions. */
    private function trialLikeDeck(): array
    {
        return $this->evidenceFor([
            ['id' => 'rule', 'type' => 'shape', 'shape' => 'line', 'x' => 0.06, 'y' => 0.13, 'w' => 0.40, 'h' => 0.002],
            ['id' => 'headline', 'type' => 'text', 'x' => 0.02, 'y' => 0.40, 'w' => 1.05, 'h' => 0.45,
                'content' => 'MERIDIAN', 'style' => ['fontSize' => 96, 'align' => 'left']],
            ['id' => 'accent', 'type' => 'shape', 'shape' => 'ellipse', 'x' => 0.70, 'y' => 0.55, 'w' => 0.25, 'h' => 0.30],
            ['id' => 'caption', 'type' => 'text', 'x' => 0.60, 'y' => 0.92, 'w' => 0.30, 'h' => 0.05,
                'content' => 'NO. 04', 'style' => ['fontSize' => 24, 'align' => 'left']],
        ]);
    }

    private function joined(array $lines): string
    {
        return implode("\n", $lines);
    }

    public function test_the_reviewer_is_told_where_each_element_is(): void
    {
        $evidence = $this->joined($this->trialLikeDeck());

        // Fractions of the slide — the vocabulary a brief is written in.
        $this->assertStringContainsString('x 0.020 y 0.400 w 1.050 h 0.450', $evidence, 'the headline has no position in the evidence');
        $this->assertStringContainsString('x 0.700 y 0.550 w 0.250 h 0.300', $evidence, 'the accent has no position in the evidence');
    }

    public function test_the_type_scale_is_measured_from_the_file_not_the_request(): void
    {
        $evidence = $this->joined($this->trialLikeDeck());

        // The deck ASKED for fontSize 96 and 24. The file carries 36pt and 9pt.
        //
        // That is not a reader bug and it is the reason the reader exists.
        // dark-slide's `fontSize` is a DESIGN PIXEL on a 1920px canvas, written
        // as px * 720 / 1920 points so it keeps its share of the slide, as
        // fancy-slides draws it (dark-slide 0.10; before that it was halved, 96
        // to 48pt). The first live composition trial is the proof the gap
        // between request and file matters: the agent's transcript said
        // "MERIDIAN set in Bebas Neue at 232pt", and the file held 116pt.
        //
        // A reviewer handed the request would have judged the request. The
        // evidence reports what the document actually is. If dark-slide changes
        // its scale again this goes red, and whoever fixes it should read this.
        $this->assertStringContainsString('distinct type sizes, largest first: 36pt, 9pt', $evidence);
        $this->assertStringContainsString('largest to smallest type ratio: 4.0x', $evidence);
    }

    public function test_an_overlap_names_which_element_is_in_front(): void
    {
        $evidence = $this->joined($this->trialLikeDeck());

        // Stacking is document order: the accent is written after the headline.
        $this->assertMatchesRegularExpression(
            "/bounding boxes overlap: #\d+ text 'headline' and #\d+ ellipse 'accent'.*#\d+ is IN FRONT/",
            $evidence,
        );
    }

    public function test_a_text_overlap_is_never_presented_as_covered_letters(): void
    {
        $evidence = $this->joined($this->trialLikeDeck());

        // THE REGRESSION THAT MATTERS MOST. The accent sits in the right of a
        // left-aligned headline box that is wider than the slide. "100% overlap,
        // in front" is true of the boxes and probably false of the letters. A
        // reviewer shown only the first half passes a trial on a visual claim
        // the file does not support.
        $this->assertStringContainsString('BOX-TO-BOX ONLY', $evidence);
        $this->assertStringContainsString('a text box can be far wider than its letters', $evidence);
        $this->assertStringContainsString('left-aligned', $evidence);
    }

    public function test_edges_and_thin_rules_are_reported(): void
    {
        $evidence = $this->joined($this->trialLikeDeck());

        $this->assertStringContainsString('crosses the right edge', $evidence);
        $this->assertStringContainsString('thin — reads as a rule', $evidence);
    }

    public function test_content_placed_off_the_slide_is_called_invisible(): void
    {
        // The case the geometry reader exposed in the lab's own premium
        // reference deck: coordinates authored as if they were pixels, putting
        // every text box ~100 slide-widths away. Structurally valid, reported as
        // "premium", and blank when opened.
        $evidence = $this->joined($this->evidenceFor([
            ['id' => 'lost', 'type' => 'text', 'x' => 100, 'y' => 200, 'w' => 800, 'h' => 120, 'content' => 'Nobody sees this'],
        ]));

        $this->assertStringContainsString('ENTIRELY OFF THE SLIDE — not visible', $evidence);
    }

    public function test_the_slide_group_container_is_not_reported_as_a_shape(): void
    {
        // Every slide's `<p:grpSpPr>` carries a 0x0 transform. Reading every
        // `<a:xfrm>` in the file reports a phantom shape at the origin.
        $evidence = $this->joined($this->trialLikeDeck());

        // The POSITIVE half first. On its own the negative below passes for a
        // reader that reports no geometry at all — the previous reader included —
        // because a string it never emits is trivially absent. That is an
        // assertion that cannot fail, and it passed against the old code.
        $this->assertStringContainsString('layout, listed BACK to FRONT', $evidence, 'no layout is reported, so the absence below proves nothing');
        $this->assertSame(4, preg_match_all('/^\s+#\d+ /m', $evidence), 'expected exactly the four authored elements — a fifth is the phantom group transform');

        $this->assertStringNotContainsString('w 0.000 h 0.000', $evidence);
    }

    public function test_it_reports_whether_any_font_is_actually_in_the_file(): void
    {
        // A theme that NAMES Bebas Neue is not a deck that renders in it. The
        // first composition trial embedded nothing, and on a machine without
        // those fonts its condensed display headline rendered in a wide fallback
        // sans — while the evidence listed the named typefaces as though they
        // were what showed. Fallback width also changed what visibly overlapped.
        $evidence = $this->joined($this->trialLikeDeck());

        $this->assertStringContainsString('fonts embedded in the file: NONE', $evidence);
        $this->assertStringContainsString('changes text width and can change what visibly overlaps', $evidence);
    }

    public function test_it_says_what_the_file_cannot_show(): void
    {
        // OOXML stores no z attribute. A brief expecting "z explicitly set" asks
        // something reading cannot verify — and the reviewer must be told that,
        // rather than inferring from silence that it was checked.
        $evidence = $this->joined($this->trialLikeDeck());

        $this->assertStringContainsString('OOXML stores no z value', $evidence);
        $this->assertStringContainsString('never whether a z was explicitly set', $evidence);
    }
}
