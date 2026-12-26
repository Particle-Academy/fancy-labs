<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use DOMDocument;
use DOMElement;

/**
 * Every sheet's cells, with formula results, for the semantic reviewer.
 *
 * The evidence used to carry 12 inline strings from the FIRST sheet. A second
 * sheet did not exist; a shared string (what Excel writes for almost every
 * text cell) was never resolved, so such a sheet read as "no text on the
 * sheet"; numbers and formulas were not shown at all. holy-sheet writes
 * formulas with no cached result, so "is the total right" could not be
 * answered from the file alone.
 *
 * Read per sheet, in workbook order:
 *
 * - `## sheet "Name"`, then one line per non-empty row:
 *   `row 12: A12 Acme | D12 84000 | G12 =D12*F12 → 33600`;
 * - text (inline or shared), numbers as stored, booleans as TRUE/FALSE;
 * - a formula as `=expr → result`, where the result is the RECALCULATED value
 *   from the render ({@see Rendering::$sheets}) when there is one, else the
 *   cached value in the file, else `(not computed)`. Unknown is said, never
 *   shown as blank: a blank reads as a formula that produced nothing.
 *
 * The limit and the truncation notice are {@see TextBudget}'s.
 */
final readonly class WorkbookText
{
    private const S = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @param list<string> $lines */
    private function __construct(
        public array $lines,
        public int $formulas,
        public int $computed,
        public bool $recalculated,
    ) {}

    /**
     * @param  array<string,string>  $parts  the unzipped package
     * @param  array<string, list<list<string>>>  $computed  recalculated values by sheet name, row, column (as `Rendering::$sheets`)
     */
    public static function read(array $parts, array $computed = []): self
    {
        $shared = self::sharedStrings($parts['xl/sharedStrings.xml'] ?? '');
        $lines = [];
        $formulas = 0;
        $resolved = 0;

        foreach (self::sheetsInOrder($parts) as [$name, $path]) {
            $lines[] = '## sheet "'.$name.'"';
            $root = self::root($parts[$path] ?? '');
            if ($root === null) {
                continue;
            }
            foreach ($root->getElementsByTagNameNS(self::S, 'row') as $row) {
                $cells = [];
                foreach ($row->getElementsByTagNameNS(self::S, 'c') as $c) {
                    $ref = $c->getAttribute('r');
                    $formula = self::child($c, 'f');
                    $value = self::value($c, $shared);

                    if ($formula !== null) {
                        $formulas++;
                        $expr = trim($formula->textContent);
                        $expr = $expr === '' ? '(shared formula)' : '='.$expr;
                        $result = self::computed($computed, $name, $ref) ?? ($value === '' ? null : $value);
                        if ($result !== null) {
                            $resolved++;
                        }
                        $cells[] = "{$ref} {$expr} → ".($result ?? '(not computed)');
                    } elseif ($value !== '') {
                        $cells[] = "{$ref} {$value}";
                    }
                }
                if ($cells !== []) {
                    $lines[] = 'row '.$row->getAttribute('r').': '.implode(' | ', $cells);
                }
            }
        }

        return new self($lines, $formulas, $resolved, $computed !== []);
    }

    /** @return list<string> */
    public function observations(?int $limit = null): array
    {
        $lines = TextBudget::observations(
            $this->lines,
            'workbook',
            'every sheet, every non-empty cell, formulas with their results',
            "cells, sheet by sheet (one row per line: reference, then value; a formula as '=expr → result')",
            $limit,
        );

        if ($this->formulas > 0) {
            array_splice($lines, 1, 0, [$this->recalculated
                ? "formula results: computed by recalculation for {$this->computed} of {$this->formulas} formulas"
                : 'formula results: NOT computed for '.($this->formulas - $this->computed)." of {$this->formulas} formulas (no recalculation was available); a result shown as (not computed) is unknown, not empty"]);
        }

        return $lines;
    }

    /**
     * @param  array<string,string>  $parts
     * @return list<array{0: string, 1: string}> sheet name, part path
     */
    private static function sheetsInOrder(array $parts): array
    {
        $out = [];
        $workbook = self::root($parts['xl/workbook.xml'] ?? '');
        $rels = [];
        preg_match_all('/<Relationship\b[^>]*>/', $parts['xl/_rels/workbook.xml.rels'] ?? '', $m);
        foreach ($m[0] as $rel) {
            if (preg_match('/\bId="([^"]*)"/', $rel, $id) === 1 && preg_match('/Target="([^"]*)"/', $rel, $t) === 1) {
                $target = html_entity_decode($t[1], ENT_QUOTES | ENT_XML1);
                $rels[$id[1]] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.preg_replace('#^\./#', '', $target);
            }
        }

        $seen = [];
        if ($workbook !== null) {
            foreach ($workbook->getElementsByTagNameNS(self::S, 'sheet') as $sheet) {
                $path = $rels[$sheet->getAttributeNS(self::R, 'id')] ?? null;
                if ($path !== null && isset($parts[$path])) {
                    $out[] = [$sheet->getAttribute('name'), $path];
                    $seen[$path] = true;
                }
            }
        }

        $rest = array_values(array_filter(
            array_keys($parts),
            static fn (string $n): bool => preg_match('/^xl\/worksheets\/sheet\d+\.xml$/', $n) === 1 && ! isset($seen[$n]),
        ));
        natsort($rest);
        foreach ($rest as $path) {
            $out[] = [basename($path, '.xml'), $path];
        }

        return $out;
    }

    /** @return list<string> */
    private static function sharedStrings(string $xml): array
    {
        $root = self::root($xml);
        if ($root === null) {
            return [];
        }
        $out = [];
        foreach ($root->getElementsByTagNameNS(self::S, 'si') as $si) {
            $out[] = self::text($si);
        }

        return $out;
    }

    /** A cell's displayed value from the file, '' when it holds none. @param list<string> $shared */
    private static function value(DOMElement $c, array $shared): string
    {
        $type = $c->getAttribute('t');
        if ($type === 'inlineStr') {
            $is = self::child($c, 'is');

            return $is === null ? '' : self::text($is);
        }
        $v = self::child($c, 'v');
        $raw = $v === null ? '' : $v->textContent;

        return match ($type) {
            's' => $shared[(int) $raw] ?? '',
            'b' => $raw === '' ? '' : ($raw === '1' ? 'TRUE' : 'FALSE'),
            default => $raw,
        };
    }

    /** Text of an `si` / `is`: its `t` runs, excluding phonetic guides. */
    private static function text(DOMElement $node): string
    {
        $text = '';
        foreach ($node->getElementsByTagNameNS(self::S, 't') as $t) {
            $parent = $t->parentNode;
            if ($parent instanceof DOMElement && $parent->localName === 'rPh') {
                continue;
            }
            $text .= $t->textContent;
        }

        return $text;
    }

    /** @param array<string, list<list<string>>> $computed */
    private static function computed(array $computed, string $sheet, string $ref): ?string
    {
        if (! isset($computed[$sheet]) || preg_match('/^([A-Z]+)(\d+)$/', strtoupper($ref), $m) !== 1) {
            return null;
        }
        $col = 0;
        foreach (str_split($m[1]) as $ch) {
            $col = $col * 26 + (ord($ch) - 64);
        }
        $value = $computed[$sheet][(int) $m[2] - 1][$col - 1] ?? null;

        return $value === null ? null : (string) $value;
    }

    private static function child(DOMElement $parent, string $local): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $local) {
                return $child;
            }
        }

        return null;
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
}
