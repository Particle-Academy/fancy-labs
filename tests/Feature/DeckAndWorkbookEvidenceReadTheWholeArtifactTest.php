<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\ArtifactRenderer;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use DarkSlide\Agent as DarkSlideAgent;
use HolySheet\Agent as HolySheetAgent;
use Tests\TestCase;

/**
 * The semantic reviewer is shown ALL of a deck's and a workbook's text.
 *
 * The same defect as the documents reader (DocumentEvidenceReadsTheWholeDocumentTest):
 * a deck was shown its first 15 `<a:t>` runs and first 5 speaker-note runs, in
 * part order rather than slide order; a workbook was shown 12 inline strings
 * from its FIRST sheet only, with shared strings never resolved and formulas
 * never shown with a result. A fact on slide 4, on a second sheet, or in a
 * formula's result was invisible, and a reviewer told to "judge only what the
 * observations show" reads invisible as absent.
 *
 * Decks and workbooks written by the installed writers check the reader
 * against what they really emit; hand-built packages cover the shapes those
 * writers do not produce (title placeholders, real bullets, groups, pictures,
 * shared strings) but other tools do.
 */
final class DeckAndWorkbookEvidenceReadTheWholeArtifactTest extends TestCase
{
    /** @param array<string,mixed> $schema */
    private function write(string $kind, array $schema): array
    {
        $ext = DocTools::extensionFor($kind);
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'whole-evidence-'.bin2hex(random_bytes(4)).'.'.$ext;
        $kind === DocTools::KIND_WORKBOOK ? HolySheetAgent::write($schema, $path) : DarkSlideAgent::write($schema, $path);

        try {
            return Artifacts::partsOf($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @param  array<string,string>  $parts
     * @param  array<string, list<list<string>>>  $computed
     */
    private function review(string $kind, array $parts, array $computed = []): string
    {
        $this->assertNotSame([], $parts, 'The package did not open; every assertion below would be about nothing.');

        return implode("\n", ArtifactEvidence::from($kind, $parts, $computed)->forReview());
    }

    /** Six slides, each with three text boxes and a note: 18 slide runs and 6 note runs. */
    private function longDeck(): array
    {
        $slides = [];
        for ($i = 1; $i <= 6; $i++) {
            $elements = [];
            foreach (['a', 'b', 'c'] as $j => $part) {
                $elements[] = ['id' => "e{$i}{$part}", 'type' => 'text', 'x' => 0.1, 'y' => 0.1 + 0.25 * $j, 'w' => 0.8, 'h' => 0.2, 'content' => "Slide {$i} line {$part}"];
            }
            $slides[] = ['id' => "s{$i}", 'layout' => 'title-content', 'notes' => "Speaker note for slide {$i}.", 'elements' => $elements];
        }
        $slides[5]['elements'][2]['content'] = 'EMEA closed the quarter at $2.10M, the largest region.';
        $slides[4]['elements'][] = [
            'id' => 'tbl', 'type' => 'table', 'x' => 0.1, 'y' => 0.6, 'w' => 0.8, 'h' => 0.3,
            'columns' => ['Region', 'Revenue'], 'rows' => [['North', '$1.25M'], ['South', '$0.98M']],
        ];

        return ['id' => 'long', 'title' => 'Long', 'theme' => ['name' => 'default'], 'slides' => $slides];
    }

    public function test_a_deck_shows_every_slide_in_order_including_the_last(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->write(DocTools::KIND_DECK, $this->longDeck()));

        $this->assertStringContainsString('EMEA closed the quarter at $2.10M, the largest region.', $review);
        $this->assertLessThan(strpos($review, '## slide 6'), strpos($review, '## slide 5'));
        $this->assertMatchesRegularExpression('/deck text: read in full, \d+ characters/', $review);
    }

    public function test_a_deck_table_is_read_row_by_row(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->write(DocTools::KIND_DECK, $this->longDeck()));

        // One row per line, so a reviewer can tell which cells belong together.
        $this->assertMatchesRegularExpression('/^Region \| Revenue$/m', $review);
        $this->assertMatchesRegularExpression('/^South \| \$0\.98M$/m', $review);
    }

    public function test_every_slides_notes_are_shown_with_their_slide(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->write(DocTools::KIND_DECK, $this->longDeck()));

        $this->assertStringContainsString('notes: Speaker note for slide 6.', $review);
        $this->assertLessThan(strpos($review, 'notes: Speaker note for slide 6.'), strpos($review, '## slide 6'));
    }

    /** A package written the way PowerPoint writes one, with slides listed out of file order. */
    private function handBuiltDeck(): array
    {
        $ns = 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"';
        $rel = static fn (string $id, string $type, string $target): string => '<Relationship Id="'.$id.'" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/'.$type.'" Target="'.$target.'"/>';
        $rels = static fn (string ...$r): string => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'.implode('', $r).'</Relationships>';
        $sp = static fn (string $ph, string $paras): string => '<p:sp><p:nvSpPr><p:cNvPr id="2" name="s"/><p:cNvSpPr/><p:nvPr>'.$ph.'</p:nvPr></p:nvSpPr><p:spPr/><p:txBody><a:bodyPr/>'.$paras.'</p:txBody></p:sp>';
        $p = static fn (string $text, string $pPr = ''): string => '<a:p>'.$pPr.'<a:r><a:t>'.$text.'</a:t></a:r></a:p>';
        $slide = static fn (string $tree): string => '<?xml version="1.0"?><p:sld '.$ns.'><p:cSld><p:spTree>'.$tree.'</p:spTree></p:cSld></p:sld>';

        return [
            'ppt/presentation.xml' => '<?xml version="1.0"?><p:presentation '.$ns.'><p:sldIdLst><p:sldId id="256" r:id="rId3"/><p:sldId id="257" r:id="rId2"/></p:sldIdLst></p:presentation>',
            'ppt/_rels/presentation.xml.rels' => $rels($rel('rId2', 'slide', 'slides/slide1.xml'), $rel('rId3', 'slide', 'slides/slide2.xml')),
            // Listed in FILE order, as a zip lists them; the presentation shows
            // slide2.xml first.
            'ppt/slides/slide1.xml' => $slide(
                $sp('<p:ph type="title"/>', $p('Closing title'))
                .'<p:grpSp><p:nvGrpSpPr><p:cNvPr id="5" name="g"/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/>'.$sp('', $p('Grouped caption')).'</p:grpSp>'
                .'<p:pic><p:nvPicPr><p:cNvPr id="6" name="Picture 6" descr="Map of the three regions"/><p:cNvPicPr/><p:nvPr/></p:nvPicPr><p:blipFill/><p:spPr/></p:pic>'
            ),
            'ppt/slides/slide2.xml' => $slide(
                $sp('<p:ph type="ctrTitle"/>', $p('Opening title'))
                .$sp('<p:ph type="body" idx="1"/>', $p('Revenue grew', '<a:pPr><a:buChar char="&#8226;"/></a:pPr>').$p('in every region', '<a:pPr lvl="1"><a:buChar char="&#8226;"/></a:pPr>'))
            ),
            'ppt/slides/_rels/slide2.xml.rels' => $rels($rel('rId1', 'notesSlide', '../notesSlides/notesSlide1.xml')),
            'ppt/notesSlides/notesSlide1.xml' => '<?xml version="1.0"?><p:notes '.$ns.'><p:cSld><p:spTree>'
                .$sp('<p:ph type="sldImg"/>', '')
                .$sp('<p:ph type="body" idx="1"/>', $p('Lead with growth.'))
                .$sp('<p:ph type="sldNum" idx="5"/>', $p('1'))
                .'</p:spTree></p:cSld></p:notes>',
        ];
    }

    public function test_slides_follow_the_presentation_order_not_the_file_names(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->handBuiltDeck());

        $this->assertLessThan(strpos($review, 'Closing title'), strpos($review, 'Opening title'));
    }

    public function test_titles_bullets_groups_and_pictures_are_marked(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->handBuiltDeck());

        $this->assertStringContainsString('title: Opening title', $review);
        $this->assertStringContainsString("- Revenue grew\n  - in every region", $review);
        $this->assertStringContainsString('Grouped caption', $review);
        $this->assertStringContainsString('[picture: Map of the three regions]', $review);
    }

    public function test_notes_are_the_notes_body_not_the_slide_number(): void
    {
        $review = $this->review(DocTools::KIND_DECK, $this->handBuiltDeck());

        $this->assertStringContainsString('notes: Lead with growth.', $review);
        $this->assertStringNotContainsString('notes: Lead with growth. / 1', $review);
    }

    /** Two sheets; the fact that matters is on the second, past any first-sheet sample. */
    private function twoSheetWorkbook(): array
    {
        $rows = [];
        for ($i = 1; $i <= 10; $i++) {
            $rows[] = ["Deal {$i}", 1000 * $i];
        }

        return ['sheets' => [
            [
                'name' => 'Deals',
                'columns' => [['header' => 'Deal'], ['header' => 'Value', 'type' => 'number']],
                'rows' => $rows,
                'cells' => ['D2' => '=SUM(B2:B11)'],
            ],
            [
                'name' => 'Summary',
                'cells' => ['A1' => 'Recommendation', 'A2' => 'Close Deal 10 first: it is the largest at 10,000.'],
            ],
        ]];
    }

    public function test_every_sheet_is_read_not_just_the_first(): void
    {
        $review = $this->review(DocTools::KIND_WORKBOOK, $this->write(DocTools::KIND_WORKBOOK, $this->twoSheetWorkbook()));

        $this->assertStringContainsString('## sheet "Summary"', $review);
        $this->assertStringContainsString('Close Deal 10 first: it is the largest at 10,000.', $review);
        $this->assertStringContainsString('Deal 10', $review);
        $this->assertMatchesRegularExpression('/workbook text: read in full, \d+ characters/', $review);
    }

    public function test_a_formula_is_shown_with_its_computed_result(): void
    {
        $parts = $this->write(DocTools::KIND_WORKBOOK, $this->twoSheetWorkbook());
        $computed = ['Deals' => [['Deal', 'Value', '', ''], ['Deal 1', '1000', '', '55000']]];

        $review = $this->review(DocTools::KIND_WORKBOOK, $parts, $computed);

        $this->assertStringContainsString('D2 =SUM(B2:B11) → 55000', $review);
        $this->assertStringContainsString('formula results: computed by recalculation', $review);
    }

    /**
     * End to end through the real renderer: holy-sheet writes `SUM(B2:B11)`
     * with no cached result, LibreOffice recalculates it, and the evidence
     * shows 55000 -- the value the semantic reviewer needs to check a total.
     */
    public function test_a_real_recalculation_reaches_the_evidence(): void
    {
        $renderer = ArtifactRenderer::fromConfig();
        if (! $renderer->available()) {
            $this->markTestSkipped('LibreOffice is not installed here; set FLABS_SOFFICE to run the render tests.');
        }

        $dir = storage_path('framework/testing/recalc-'.bin2hex(random_bytes(4)));
        @mkdir($dir, 0777, true);
        $path = $dir.DIRECTORY_SEPARATOR.'workbook-0.xlsx';
        HolySheetAgent::write($this->twoSheetWorkbook(), $path);

        $rendering = $renderer->render($path, $dir.DIRECTORY_SEPARATOR.'rendered');
        $this->assertTrue($rendering->ok, (string) $rendering->failure);

        $review = $this->review(DocTools::KIND_WORKBOOK, Artifacts::partsOf($path), $rendering->sheets);

        $this->assertStringContainsString('D2 =SUM(B2:B11) → 55000', $review);
    }

    public function test_without_a_recalculation_a_formula_result_is_unknown_not_empty(): void
    {
        $review = $this->review(DocTools::KIND_WORKBOOK, $this->write(DocTools::KIND_WORKBOOK, $this->twoSheetWorkbook()));

        $this->assertStringContainsString('D2 =SUM(B2:B11) → (not computed)', $review);
        $this->assertStringContainsString('formula results: NOT computed', $review);
    }

    public function test_shared_strings_are_resolved(): void
    {
        $main = 'xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"';
        $parts = [
            'xl/workbook.xml' => '<?xml version="1.0"?><workbook '.$main.'><sheets><sheet name="Plan" sheetId="1" r:id="rId1"/></sheets></workbook>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>',
            'xl/sharedStrings.xml' => '<?xml version="1.0"?><sst '.$main.'><si><t>Owner</t></si><si><r><t>Elena </t></r><r><t>Marsh</t></r></si></sst>',
            'xl/worksheets/sheet1.xml' => '<?xml version="1.0"?><worksheet '.$main.'><sheetData><row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="C1" t="b"><v>1</v></c></row></sheetData></worksheet>',
            'xl/styles.xml' => '<styleSheet/>',
        ];

        $review = $this->review(DocTools::KIND_WORKBOOK, $parts);

        $this->assertStringContainsString('row 1: A1 Owner | B1 Elena Marsh | C1 TRUE', $review);
    }

    public function test_deck_and_workbook_truncate_only_at_the_limit_and_say_so(): void
    {
        config(['lab.evidence_text_chars' => 200]);

        $deck = $this->review(DocTools::KIND_DECK, $this->write(DocTools::KIND_DECK, $this->longDeck()));
        $book = $this->review(DocTools::KIND_WORKBOOK, $this->write(DocTools::KIND_WORKBOOK, $this->twoSheetWorkbook()));

        $this->assertMatchesRegularExpression('/deck text: TRUNCATED at the 200-character limit, showing \d+ of \d+ characters/', $deck);
        // The tail: the layout lines excerpt each box at 40 characters, so the
        // opening of this sentence is visible there whatever the budget.
        $this->assertStringNotContainsString('the largest region.', $deck);
        $this->assertMatchesRegularExpression('/workbook text: TRUNCATED at the 200-character limit, showing \d+ of \d+ characters/', $book);
        $this->assertStringNotContainsString('Close Deal 10 first', $book);
    }
}
