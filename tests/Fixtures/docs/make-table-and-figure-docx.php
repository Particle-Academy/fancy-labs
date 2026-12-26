<?php

declare(strict_types=1);

/*
 * Rebuilds tests/Fixtures/docs/table-and-figure.docx.
 *
 *     php tests/Fixtures/docs/make-table-and-figure-docx.php
 *
 * Hand-written WordprocessingML rather than a writer's output, so the fixture
 * holds exactly the shapes the evidence reader has to cope with and nothing
 * moves when a writer is upgraded:
 *
 * - an opening split into many runs, so the facts that matter sit well past the
 *   15th <w:t> (the old reader kept only the first 15),
 * - a paragraph longer than 120 characters whose key figure is at the END (the
 *   old reader cut every run at 120),
 * - a fee table with a merged total row,
 * - a figure: an inline picture with alt text, and its caption,
 * - a text box, whose text must appear once and not inside its anchor paragraph,
 * - a header, a footer and a footnote, none of which the old reader opened.
 *
 * DocumentEvidenceReadsTheWholeDocumentTest asserts on these.
 */

$out = $argv[1] ?? __DIR__.'/table-and-figure.docx';

$ns = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" '
    .'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
    .'xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" '
    .'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
    .'xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture" '
    .'xmlns:wps="http://schemas.microsoft.com/office/word/2010/wordprocessingShape" '
    .'xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006" '
    .'xmlns:v="urn:schemas-microsoft-com:vml"';

$run = static fn (string $text, bool $bold = false): string => '<w:r>'.($bold ? '<w:rPr><w:b/></w:rPr>' : '').'<w:t xml:space="preserve">'.htmlspecialchars($text, ENT_XML1).'</w:t></w:r>';
$para = static fn (string $runs, string $style = ''): string => '<w:p>'.($style !== '' ? '<w:pPr><w:pStyle w:val="'.$style.'"/></w:pPr>' : '').$runs.'</w:p>';
$cell = static fn (string $text, int $span = 1): string => '<w:tc><w:tcPr>'.($span > 1 ? '<w:gridSpan w:val="'.$span.'"/>' : '').'</w:tcPr>'.'<w:p>'.$run($text).'</w:p></w:tc>';
$row = static fn (string ...$cells): string => '<w:tr>'.implode('', $cells).'</w:tr>';

// Eighteen runs before anything a reviewer needs, the way a writer splits a
// cover block into labels and values.
$cover = '';
foreach (['PREPARED FOR', 'Greystone Foods', 'PREPARED BY', 'Harbor & Pike Consulting', 'DATE', '19 October 2026', 'VALID THROUGH', '18 November 2026'] as $i => $text) {
    $cover .= $para($run($text, $i % 2 === 0));
}

$body = $para($run('Supply-Chain Data Platform ').$run('Assessment', true), 'Title')
    .$cover
    .$para($run('Executive Summary'), 'Heading1')
    .$para(
        $run('Harbor & Pike Consulting proposes a ')
        .$run('nine-week, three-phase assessment', true)
        .$run(' of the supply-chain data platform. ')
    )
    .$para($run(
        'The engagement concludes in a costed eighteen-month roadmap, and the professional fees of $141,500 are '
        .'billed by phase, with expenses capped at 6% of fees ($8,490) for a ceiling of $149,990.'
    ))
    .$para($run('Fees by Phase'), 'Heading1')
    .'<w:tbl><w:tblPr><w:tblStyle w:val="TableGrid"/></w:tblPr><w:tblGrid><w:gridCol/><w:gridCol/><w:gridCol/></w:tblGrid>'
    .$row($cell('Phase'), $cell('Duration'), $cell('Fee (USD)'))
    .$row($cell('Discovery'), $cell('3 weeks'), $cell('$42,000'))
    .$row($cell('Assessment'), $cell('4 weeks'), $cell('$68,500'))
    .$row($cell('Roadmap'), $cell('2 weeks'), $cell('$31,000'))
    .$row($cell('Total fees', 2), $cell('$141,500'))
    .'</w:tbl>'
    // The figure: an inline picture carrying alt text, then its caption.
    .'<w:p><w:r><w:drawing><wp:inline><wp:extent cx="3600000" cy="1800000"/>'
    .'<wp:docPr id="1" name="Picture 1" descr="Bar chart of fees by phase: Assessment is the largest"/>'
    .'<a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:pic>'
    .'<pic:nvPicPr><pic:cNvPr id="1" name="fees.png"/><pic:cNvPicPr/></pic:nvPicPr>'
    .'<pic:blipFill><a:blip r:embed="rId9"/></pic:blipFill><pic:spPr/></pic:pic></a:graphicData></a:graphic>'
    .'</wp:inline></w:drawing></w:r></w:p>'
    .$para($run('Figure 1. Fees by phase'), 'Caption')
    // A text box, written the way Word writes one: a DrawingML choice and a
    // VML fallback carrying the SAME text. It must be read once.
    .'<w:p>'.$run('Next step: ')
    .'<w:r><mc:AlternateContent><mc:Choice Requires="wps"><w:drawing><wp:anchor><wp:docPr id="2" name="Text Box 2"/>'
    .'<a:graphic><a:graphicData uri="http://schemas.microsoft.com/office/word/2010/wordprocessingShape"><wps:wsp><wps:txbx><w:txbxContent>'
    .$para($run('Countersign by 18 November 2026'))
    .'</w:txbxContent></wps:txbx></wps:wsp></a:graphicData></a:graphic></wp:anchor></w:drawing></mc:Choice>'
    .'<mc:Fallback><w:pict><v:shape><v:textbox><w:txbxContent>'
    .$para($run('Countersign by 18 November 2026'))
    .'</w:txbxContent></v:textbox></v:shape></w:pict></mc:Fallback></mc:AlternateContent></w:r>'
    .$run('see the acceptance block.').'</w:p>'
    .$para($run('Out of Scope'), 'Heading1')
    .'<w:p><w:pPr><w:numPr><w:ilvl w:val="0"/><w:numId w:val="1"/></w:numPr></w:pPr>'.$run('Data migration between systems').'<w:r><w:footnoteReference w:id="1"/></w:r></w:p>'
    .'<w:sectPr><w:headerReference w:type="default" r:id="rId2"/><w:footerReference w:type="default" r:id="rId3"/><w:pgSz w:w="12240" w:h="15840"/></w:sectPr>';

$document = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:document '.$ns.'><w:body>'.$body.'</w:body></w:document>';
$header = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:hdr '.$ns.'>'.$para($run('Confidential: Draft Proposal')).'</w:hdr>';
$footer = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:ftr '.$ns.'><w:p>'.$run('Proposal for Greystone Foods, page ')
    .'<w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText xml:space="preserve"> PAGE </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r>'
    .$run('1').'<w:r><w:fldChar w:fldCharType="end"/></w:r></w:p></w:ftr>';
$footnotes = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:footnotes '.$ns.'>'
    .'<w:footnote w:type="separator" w:id="-1"><w:p><w:r><w:separator/></w:r></w:p></w:footnote>'
    .'<w:footnote w:type="continuationSeparator" w:id="0"><w:p><w:r><w:continuationSeparator/></w:r></w:p></w:footnote>'
    .'<w:footnote w:id="1">'.$para($run('Migration is priced separately once the roadmap is reviewed.')).'</w:footnote>'
    .'</w:footnotes>';

$styles = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n".'<w:styles '.$ns.'><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Calibri" w:hAnsi="Calibri"/></w:rPr></w:rPrDefault></w:docDefaults></w:styles>';

$types = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
    .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
    .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
    .'<Default Extension="xml" ContentType="application/xml"/>'
    .'<Default Extension="png" ContentType="image/png"/>'
    .'<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
    .'<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/>'
    .'<Override PartName="/word/header1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.header+xml"/>'
    .'<Override PartName="/word/footer1.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footer+xml"/>'
    .'<Override PartName="/word/footnotes.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.footnotes+xml"/>'
    .'</Types>';

$rootRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
    .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
    .'</Relationships>';

$docRels = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
    .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
    .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
    .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/header" Target="header1.xml"/>'
    .'<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footer" Target="footer1.xml"/>'
    .'<Relationship Id="rId4" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/footnotes" Target="footnotes.xml"/>'
    .'<Relationship Id="rId9" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image1.png"/>'
    .'</Relationships>';

// A 1x1 transparent PNG: the reader never decodes the picture, only its alt text.
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');

@unlink($out);
$zip = new ZipArchive;
if ($zip->open($out, ZipArchive::CREATE) !== true) {
    fwrite(STDERR, "cannot write {$out}\n");
    exit(1);
}
foreach ([
    '[Content_Types].xml' => $types,
    '_rels/.rels' => $rootRels,
    'word/document.xml' => $document,
    'word/styles.xml' => $styles,
    'word/header1.xml' => $header,
    'word/footer1.xml' => $footer,
    'word/footnotes.xml' => $footnotes,
    'word/_rels/document.xml.rels' => $docRels,
    'word/media/image1.png' => $png,
] as $name => $bytes) {
    $zip->addFromString($name, $bytes);
}
$zip->close();

echo "wrote {$out}\n";
