<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Every slide's text, in presentation order, for the semantic reviewer.
 *
 * The evidence used to carry the first 15 `<a:t>` runs across all slides and
 * the first 5 speaker-note runs, in PART order rather than slide order. A deck
 * of more than a few slides was judged on its opening, and a note on slide 6
 * did not exist as far as the reviewer could tell.
 *
 * Read per slide, in the order `ppt/presentation.xml` lists them (falling back
 * to file order only when it cannot be resolved):
 *
 * - `## slide N`, then each shape in drawing order, groups included;
 * - a title placeholder as `title: ...` (subtitle as `subtitle: ...`);
 * - paragraphs with their runs JOINED; a real bullet (`a:buChar` /
 *   `a:buAutoNum`) as `- `, indented two spaces per level;
 * - tables one row per line, cells separated by ` | `;
 * - pictures as `[picture: <alt text>]`, charts as `[chart]`;
 * - the slide's speaker notes as `notes: ...`, from the notes BODY
 *   placeholder only, so the slide image and the slide number are not
 *   mistaken for notes.
 *
 * The limit and the truncation notice are {@see TextBudget}'s.
 */
final readonly class DeckText
{
    private const A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    private const P = 'http://schemas.openxmlformats.org/presentationml/2006/main';

    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @param list<string> $lines */
    private function __construct(public array $lines) {}

    /** @param array<string,string> $parts the unzipped package */
    public static function read(array $parts): self
    {
        $lines = [];

        foreach (self::slidesInOrder($parts) as $n => $slidePath) {
            $lines[] = '## slide '.($n + 1);
            $root = self::root($parts[$slidePath] ?? '');
            if ($root !== null) {
                foreach (self::spTrees($root) as $tree) {
                    self::walkTree($tree, $lines);
                }
            }

            $notesPath = self::related($parts, $slidePath, 'notesSlide');
            $notes = $notesPath === null ? [] : self::notes($parts[$notesPath] ?? '');
            if ($notes !== []) {
                $lines[] = 'notes: '.implode(' / ', $notes);
            }
        }

        return new self($lines);
    }

    /** @return list<string> */
    public function observations(?int $limit = null): array
    {
        return TextBudget::observations(
            $this->lines,
            'deck',
            'every slide in order, with titles, bullets, tables, pictures and speaker notes',
            "text on the slides, in presentation order (tables one row per line, cells separated by ' | ')",
            $limit,
        );
    }

    /**
     * Slide part paths in presentation order.
     *
     * @param  array<string,string>  $parts
     * @return list<string>
     */
    private static function slidesInOrder(array $parts): array
    {
        $ordered = [];
        $presentation = self::root($parts['ppt/presentation.xml'] ?? '');
        $rels = self::rels($parts['ppt/_rels/presentation.xml.rels'] ?? '');
        if ($presentation !== null) {
            foreach ($presentation->getElementsByTagNameNS(self::P, 'sldId') as $id) {
                $target = $rels[$id->getAttributeNS(self::R, 'id')] ?? null;
                $path = $target === null ? null : self::resolve('ppt/presentation.xml', $target);
                if ($path !== null && isset($parts[$path]) && ! in_array($path, $ordered, true)) {
                    $ordered[] = $path;
                }
            }
        }

        // Anything the list did not name (or no list at all) follows in file order.
        $rest = array_values(array_filter(
            array_keys($parts),
            static fn (string $n): bool => preg_match('/^ppt\/slides\/slide\d+\.xml$/', $n) === 1 && ! in_array($n, $ordered, true),
        ));
        natsort($rest);

        return [...$ordered, ...array_values($rest)];
    }

    /**
     * The part a slide points at by relationship type, e.g. its notes.
     *
     * @param  array<string,string>  $parts
     */
    private static function related(array $parts, string $partPath, string $type): ?string
    {
        $relsPath = dirname($partPath).'/_rels/'.basename($partPath).'.rels';
        $xml = $parts[$relsPath] ?? '';
        if ($xml === '' || preg_match_all('/<Relationship\b[^>]*>/', $xml, $m) === 0) {
            return null;
        }
        foreach ($m[0] as $rel) {
            if (preg_match('/Type="[^"]*\/'.preg_quote($type, '/').'"/', $rel) === 1 && preg_match('/Target="([^"]*)"/', $rel, $t) === 1) {
                return self::resolve($partPath, html_entity_decode($t[1], ENT_QUOTES | ENT_XML1));
            }
        }

        return null;
    }

    /** @return array<string,string> relationship id => target */
    private static function rels(string $xml): array
    {
        $out = [];
        preg_match_all('/<Relationship\b[^>]*>/', $xml, $m);
        foreach ($m[0] as $rel) {
            if (preg_match('/\bId="([^"]*)"/', $rel, $id) === 1 && preg_match('/Target="([^"]*)"/', $rel, $t) === 1) {
                $out[$id[1]] = html_entity_decode($t[1], ENT_QUOTES | ENT_XML1);
            }
        }

        return $out;
    }

    /** A relationship target, resolved against the part that holds it. */
    private static function resolve(string $from, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $segments = explode('/', dirname($from));
        foreach (explode('/', $target) as $seg) {
            if ($seg === '..') {
                array_pop($segments);
            } elseif ($seg !== '.' && $seg !== '') {
                $segments[] = $seg;
            }
        }

        return implode('/', array_filter($segments, static fn (string $s): bool => $s !== '' && $s !== '.'));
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

    /** @return list<DOMElement> */
    private static function spTrees(DOMElement $root): array
    {
        $out = [];
        foreach ($root->getElementsByTagNameNS(self::P, 'spTree') as $tree) {
            $out[] = $tree;
        }

        return $out;
    }

    /** @param list<string> $out */
    private static function walkTree(DOMNode $tree, array &$out): void
    {
        foreach ($tree->childNodes as $node) {
            if (! $node instanceof DOMElement || $node->namespaceURI !== self::P) {
                continue;
            }
            match ($node->localName) {
                'sp' => self::shape($node, $out),
                'grpSp' => self::walkTree($node, $out),
                'graphicFrame' => self::frame($node, $out),
                'pic' => self::picture($node, $out),
                default => null,
            };
        }
    }

    /** @param list<string> $out */
    private static function shape(DOMElement $sp, array &$out): void
    {
        $placeholder = self::placeholderType($sp);
        $paragraphs = self::paragraphs($sp);
        if ($paragraphs === []) {
            return;
        }

        if ($placeholder === 'title' || $placeholder === 'ctrTitle') {
            $out[] = 'title: '.implode(' / ', array_column($paragraphs, 'text'));

            return;
        }
        if ($placeholder === 'subTitle') {
            $out[] = 'subtitle: '.implode(' / ', array_column($paragraphs, 'text'));

            return;
        }
        foreach ($paragraphs as $p) {
            $out[] = $p['bullet'] ? str_repeat('  ', $p['level']).'- '.$p['text'] : $p['text'];
        }
    }

    private static function placeholderType(DOMElement $sp): ?string
    {
        foreach ($sp->getElementsByTagNameNS(self::P, 'ph') as $ph) {
            return $ph->getAttribute('type') ?: 'body';
        }

        return null;
    }

    /**
     * Each non-empty paragraph's joined text, bullet flag and level.
     *
     * @return list<array{text: string, bullet: bool, level: int}>
     */
    private static function paragraphs(DOMElement $container): array
    {
        $out = [];
        foreach ($container->getElementsByTagNameNS(self::A, 'p') as $p) {
            $text = '';
            foreach ($p->childNodes as $child) {
                if (! $child instanceof DOMElement || $child->namespaceURI !== self::A) {
                    continue;
                }
                if ($child->localName === 'r' || $child->localName === 'fld') {
                    foreach ($child->getElementsByTagNameNS(self::A, 't') as $t) {
                        $text .= $t->textContent;
                    }
                } elseif ($child->localName === 'br') {
                    $text .= ' ';
                }
            }
            $text = trim((string) preg_replace('/\s+/u', ' ', $text));
            if ($text === '') {
                continue;
            }

            $bullet = false;
            $level = 0;
            foreach ($p->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'pPr') {
                    $level = (int) $child->getAttribute('lvl');
                    $bullet = $child->getElementsByTagNameNS(self::A, 'buChar')->length > 0
                        || $child->getElementsByTagNameNS(self::A, 'buAutoNum')->length > 0;
                }
            }
            $out[] = ['text' => $text, 'bullet' => $bullet, 'level' => $level];
        }

        return $out;
    }

    /** A table frame row by row; a chart frame as a marker. @param list<string> $out */
    private static function frame(DOMElement $frame, array &$out): void
    {
        $tables = $frame->getElementsByTagNameNS(self::A, 'tbl');
        if ($tables->length === 0) {
            foreach ($frame->getElementsByTagNameNS(self::A, 'graphicData') as $data) {
                if (str_contains($data->getAttribute('uri'), '/chart')) {
                    $out[] = '[chart]';
                }
            }

            return;
        }

        foreach ($tables as $tbl) {
            foreach ($tbl->childNodes as $tr) {
                if (! $tr instanceof DOMElement || $tr->localName !== 'tr') {
                    continue;
                }
                $cells = [];
                foreach ($tr->childNodes as $tc) {
                    if ($tc instanceof DOMElement && $tc->localName === 'tc') {
                        // A merged-over cell carries no text of its own.
                        if ($tc->getAttribute('hMerge') === '1' || $tc->getAttribute('vMerge') === '1') {
                            continue;
                        }
                        $cells[] = implode(' / ', array_column(self::paragraphs($tc), 'text'));
                    }
                }
                if (array_filter($cells, static fn (string $c): bool => $c !== '') !== []) {
                    $out[] = implode(' | ', $cells);
                }
            }
        }
    }

    /** @param list<string> $out */
    private static function picture(DOMElement $pic, array &$out): void
    {
        foreach ($pic->getElementsByTagNameNS(self::P, 'cNvPr') as $pr) {
            $alt = trim($pr->getAttribute('descr')) ?: trim($pr->getAttribute('title'));
            $out[] = $alt === '' ? '[picture, no alt text]' : "[picture: {$alt}]";

            return;
        }
    }

    /**
     * The notes BODY text. The slide image, slide number, date and header
     * placeholders on a notes page are furniture, not notes.
     *
     * @return list<string>
     */
    private static function notes(string $xml): array
    {
        $root = self::root($xml);
        if ($root === null) {
            return [];
        }

        $out = [];
        foreach ($root->getElementsByTagNameNS(self::P, 'sp') as $sp) {
            $type = self::placeholderType($sp);
            if ($type !== null && $type !== 'body') {
                continue;
            }
            foreach (self::paragraphs($sp) as $p) {
                $out[] = $p['text'];
            }
        }

        return $out;
    }
}
