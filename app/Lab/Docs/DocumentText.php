<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * The whole text of a `.docx`, in reading order, for the semantic reviewer.
 *
 * ## Why this exists
 *
 * The evidence used to carry "text in the document" as the first 15 `<w:t>`
 * runs, each cut at 120 characters, and never opened a header, footer or
 * footnote. A writer emits one run per label, value and bold phrase, so 15 runs
 * end inside the opening paragraph. Run 712 (test-25) came back UNKNOWN because
 * the reviewer could not see the fee table, the 6% / $8,490 expense cap, the
 * phase durations or the out-of-scope list, all of which were in the file. Run
 * 706 FAILED the same brief for an expense cap the document states twice.
 *
 * ## What it reads
 *
 * - Body paragraphs, with their runs JOINED, so a sentence is one line and not
 *   a list of fragments. Headings are marked `#`/`##`, list items `-`.
 * - Tables row by row, cells separated by ` | `; a nested table is read in
 *   place inside its cell.
 * - Figures as `[figure: <alt text>]`, from the drawing's `wp:docPr`; the
 *   caption is an ordinary paragraph and is read as one.
 * - Text boxes as `[text box] ...` after their anchor paragraph. Word writes a
 *   text box twice (a DrawingML choice and a VML fallback); the fallback is
 *   skipped, so the text appears once.
 * - Every header, footer, footnote and endnote part, labelled.
 *
 * Deleted text (`w:delText`) and field instructions (`w:instrText`) are not
 * text on the page and are not read; a field's displayed result is.
 *
 * The limit and the truncation notice are {@see TextBudget}'s, shared with the
 * deck and workbook readers.
 */
final readonly class DocumentText
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const WP = 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing';

    private const MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    /** @param list<string> $lines the whole text, one line per paragraph or table row */
    private function __construct(public array $lines) {}

    /** @param array<string,string> $parts the unzipped package */
    public static function read(array $parts): self
    {
        $lines = [];
        foreach (self::partsNamed($parts, '/^word\/header\d*\.xml$/') as $xml) {
            foreach (self::blocks($xml) as $line) {
                $lines[] = '[header] '.$line;
            }
        }
        foreach (self::blocks($parts['word/document.xml'] ?? '', 'body') as $line) {
            $lines[] = $line;
        }
        foreach (['footnotes' => 'footnote', 'endnotes' => 'endnote'] as $part => $label) {
            foreach (self::notes($parts["word/{$part}.xml"] ?? '', $label) as $line) {
                $lines[] = $line;
            }
        }
        foreach (self::partsNamed($parts, '/^word\/footer\d*\.xml$/') as $xml) {
            foreach (self::blocks($xml) as $line) {
                $lines[] = '[footer] '.$line;
            }
        }

        return new self($lines);
    }

    /** @return list<string> */
    public function observations(?int $limit = null): array
    {
        return TextBudget::observations(
            $this->lines,
            'document',
            'body, tables, figures, text boxes, headers, footers and notes',
            "text in the document, in reading order (tables one row per line, cells separated by ' | ')",
            $limit,
        );
    }

    /**
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private static function partsNamed(array $parts, string $pattern): array
    {
        $names = array_values(array_filter(array_keys($parts), static fn (string $n): bool => preg_match($pattern, $n) === 1));
        natsort($names);

        return array_map(static fn (string $n): string => $parts[$n], array_values($names));
    }

    private static function root(string $xml): ?DOMElement
    {
        if (trim($xml) === '') {
            return null;
        }
        $dom = new DOMDocument;
        // LIBXML_NONET: a package is untrusted input; no external fetches.
        if (@$dom->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT) !== true) {
            return null;
        }

        return $dom->documentElement;
    }

    /**
     * Block-level text of a part: `w:body` for the document, the root for a
     * header or footer.
     *
     * @return list<string>
     */
    private static function blocks(string $xml, ?string $container = null): array
    {
        $root = self::root($xml);
        if ($root === null) {
            return [];
        }
        if ($container !== null) {
            $found = $root->getElementsByTagNameNS(self::W, $container)->item(0);
            if (! $found instanceof DOMElement) {
                return [];
            }
            $root = $found;
        }

        $out = [];
        self::walkBlocks($root, $out);

        return $out;
    }

    /** @return list<string> */
    private static function notes(string $xml, string $label): array
    {
        $root = self::root($xml);
        if ($root === null) {
            return [];
        }

        $out = [];
        foreach ($root->childNodes as $note) {
            if (! $note instanceof DOMElement || $note->namespaceURI !== self::W || $note->localName !== $label) {
                continue;
            }
            // Separator and continuation notes are rules, not text.
            if ($note->getAttributeNS(self::W, 'type') !== '') {
                continue;
            }
            $lines = [];
            self::walkBlocks($note, $lines);
            if ($lines !== []) {
                $out[] = "[{$label} ".$note->getAttributeNS(self::W, 'id').'] '.implode(' ', $lines);
            }
        }

        return $out;
    }

    /** @param list<string> $out */
    private static function walkBlocks(DOMNode $container, array &$out): void
    {
        foreach ($container->childNodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }
            if ($node->namespaceURI === self::MC && $node->localName === 'Fallback') {
                continue;
            }
            if ($node->namespaceURI !== self::W) {
                self::walkBlocks($node, $out);

                continue;
            }

            match ($node->localName) {
                'p' => self::paragraph($node, $out),
                'tbl' => self::table($node, $out),
                // Content controls, custom XML, smart tags: read what they hold.
                'sdt', 'sdtContent', 'customXml', 'smartTag', 'ins', 'moveTo' => self::walkBlocks($node, $out),
                default => null,
            };
        }
    }

    /** @param list<string> $out */
    private static function paragraph(DOMElement $p, array &$out): void
    {
        $boxes = [];
        $figures = [];
        $text = self::inline($p, $boxes, $figures);
        $text = trim((string) preg_replace('/[ \t]+/u', ' ', $text));

        if ($text !== '') {
            $out[] = self::prefix($p).$text;
        }
        foreach ($figures as $figure) {
            $out[] = $figure;
        }
        foreach ($boxes as $box) {
            $out[] = '[text box] '.$box;
        }
    }

    /** `#` per heading level, `-` for a list item. */
    private static function prefix(DOMElement $p): string
    {
        foreach ($p->childNodes as $pPr) {
            if (! $pPr instanceof DOMElement || $pPr->localName !== 'pPr') {
                continue;
            }
            foreach ($pPr->childNodes as $prop) {
                if (! $prop instanceof DOMElement) {
                    continue;
                }
                if ($prop->localName === 'pStyle' && preg_match('/^Heading(\d)$/', $prop->getAttributeNS(self::W, 'val'), $m) === 1) {
                    return str_repeat('#', (int) $m[1]).' ';
                }
                if ($prop->localName === 'numPr') {
                    return '- ';
                }
            }
        }

        return '';
    }

    /**
     * A paragraph's own text. Text boxes and figures inside it are collected
     * separately rather than spliced into the sentence they are anchored to.
     *
     * @param  list<string>  $boxes
     * @param  list<string>  $figures
     */
    private static function inline(DOMNode $node, array &$boxes, array &$figures): string
    {
        $text = '';

        foreach ($node->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }
            if ($child->namespaceURI === self::MC && $child->localName === 'Fallback') {
                continue;
            }
            if ($child->namespaceURI === self::WP && $child->localName === 'docPr') {
                $alt = trim($child->getAttribute('descr')) ?: trim($child->getAttribute('title'));
                if ($alt !== '') {
                    $figures[] = "[figure: {$alt}]";
                }

                continue;
            }
            if ($child->namespaceURI === self::W) {
                switch ($child->localName) {
                    case 't':
                        $text .= $child->textContent;

                        continue 2;
                    case 'tab':
                    case 'br':
                    case 'cr':
                        $text .= ' ';

                        continue 2;
                    case 'noBreakHyphen':
                        $text .= '-';

                        continue 2;
                    case 'txbxContent':
                        $lines = [];
                        self::walkBlocks($child, $lines);
                        if ($lines !== []) {
                            $boxes[] = implode(' / ', $lines);
                        }

                        continue 2;
                    case 'delText':
                    case 'instrText':
                    case 'del':
                    case 'pPr':
                    case 'rPr':
                        continue 2;
                }
            }
            $text .= self::inline($child, $boxes, $figures);
        }

        return $text;
    }

    /** @param list<string> $out */
    private static function table(DOMElement $tbl, array &$out): void
    {
        foreach ($tbl->childNodes as $tr) {
            if (! $tr instanceof DOMElement || $tr->localName !== 'tr') {
                continue;
            }
            $cells = [];
            $nested = [];
            foreach ($tr->childNodes as $tc) {
                if (! $tc instanceof DOMElement || $tc->localName !== 'tc') {
                    continue;
                }
                $lines = [];
                foreach ($tc->childNodes as $block) {
                    if ($block instanceof DOMElement && $block->localName === 'tbl') {
                        self::table($block, $nested);
                    } elseif ($block instanceof DOMElement && $block->localName === 'p') {
                        self::paragraph($block, $lines);
                    }
                }
                $cells[] = implode(' / ', $lines);
            }
            if (array_filter($cells, static fn (string $c): bool => $c !== '') !== []) {
                $out[] = implode(' | ', $cells);
            }
            foreach ($nested as $line) {
                $out[] = '  '.$line;
            }
        }
    }
}
