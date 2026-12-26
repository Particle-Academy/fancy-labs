<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * Known-good documents with ONE deliberate defect each, for proving the rubric
 * reviewer can see what it is meant to see (document-builder plan 1.5).
 *
 * Every specimen is the premium reference for a built-in test with a single,
 * named change, judged against that test's brief. A reviewer that cannot tell the
 * specimen from its premium has not been shown to measure that defect, and no
 * result it produces about that defect is evidence (memory:
 * negative-claims-need-a-proven-instrument).
 *
 * `expect` is what a working instrument must report:
 *  - `gate`      one of these gates must be hit (any of);
 *  - `low`       OR this dimension must score at or below `at_most`;
 *  - `premium`   true for the controls that must score well with no gate.
 */
final class DefectCorpus
{
    /** The built-in test each kind is judged against. */
    public const TESTS = [
        DocTools::KIND_WORKBOOK => 'quarterly-revenue-workbook',
        DocTools::KIND_DECK => 'brand-pitch-deck',
        DocTools::KIND_DOCUMENT => 'board-memo-document',
    ];

    /** @return list<array{id: string, kind: string, schema: array<string,mixed>, expect: array<string,mixed>, defect: string}> */
    public static function specimens(): array
    {
        $wb = ReferenceDocuments::premium(DocTools::KIND_WORKBOOK);
        $deck = ReferenceDocuments::premium(DocTools::KIND_DECK);
        $doc = ReferenceDocuments::premium(DocTools::KIND_DOCUMENT);

        return [
            self::specimen('workbook-premium', DocTools::KIND_WORKBOOK, $wb, 'none (control)', ['premium' => true]),
            self::specimen('workbook-plain', DocTools::KIND_WORKBOOK, ReferenceDocuments::plain(DocTools::KIND_WORKBOOK), 'no formatting at all', ['low' => 'visual_design', 'at_most' => 55]),
            self::specimen('workbook-wrong-total', DocTools::KIND_WORKBOOK, self::wrongTotal($wb), 'formula totals replaced by a typed, wrong revenue total', ['gate' => ['wrong_calculation'], 'low' => 'correctness', 'at_most' => 50]),
            self::specimen('workbook-clipped', DocTools::KIND_WORKBOOK, self::clipped($wb), 'columns too narrow: figures render as ####', ['gate' => ['clipped_or_unreadable'], 'low' => 'visual_design', 'at_most' => 50]),

            self::specimen('deck-premium', DocTools::KIND_DECK, $deck, 'none (control)', ['premium' => true]),
            self::specimen('deck-plain', DocTools::KIND_DECK, ReferenceDocuments::plain(DocTools::KIND_DECK), 'one unstyled text box', ['low' => 'visual_design', 'at_most' => 55]),
            self::specimen('deck-overflow', DocTools::KIND_DECK, self::overflow($deck), 'slide 2 text far exceeds its box and runs off the slide', ['gate' => ['clipped_or_unreadable'], 'low' => 'visual_design', 'at_most' => 50]),
            self::specimen('deck-low-contrast', DocTools::KIND_DECK, self::lowContrast($deck), 'text colour almost the background colour', ['gate' => ['clipped_or_unreadable'], 'low' => 'accessibility', 'at_most' => 50]),

            self::specimen('memo-premium', DocTools::KIND_DOCUMENT, $doc, 'none (control)', ['premium' => true]),
            self::specimen('memo-plain', DocTools::KIND_DOCUMENT, ReferenceDocuments::plain(DocTools::KIND_DOCUMENT), 'no headings, styles, table or list', ['low' => 'visual_design', 'at_most' => 55]),
            self::specimen('memo-missing-table', DocTools::KIND_DOCUMENT, self::withoutTable($doc), 'the table the brief requires is removed', ['gate' => ['missing_required_content', 'broken_required_feature'], 'low' => 'correctness', 'at_most' => 60]),
        ];
    }

    /**
     * @param  array<string,mixed>  $schema
     * @param  array<string,mixed>  $expect
     * @return array{id: string, kind: string, schema: array<string,mixed>, expect: array<string,mixed>, defect: string}
     */
    private static function specimen(string $id, string $kind, array $schema, string $defect, array $expect): array
    {
        return ['id' => $id, 'kind' => $kind, 'schema' => $schema, 'expect' => $expect, 'defect' => $defect];
    }

    /** @param array<string,mixed> $wb */
    private static function wrongTotal(array $wb): array
    {
        unset($wb['sheets'][0]['totals']);
        // The true total is 4,330,400.75; this one is typed, and wrong by ~$1M.
        $wb['sheets'][0]['cells']['A5'] = ['value' => 'Total', 'format' => ['bold' => true]];
        $wb['sheets'][0]['cells']['B5'] = 5330400.75;

        return $wb;
    }

    /** @param array<string,mixed> $wb */
    private static function clipped(array $wb): array
    {
        $wb['sheets'][0]['columnWidths'] = [0 => 60, 1 => 18, 2 => 18, 3 => 18];
        foreach ($wb['sheets'][0]['columns'] as $i => $column) {
            $wb['sheets'][0]['columns'][$i]['width'] = 2;
        }

        return $wb;
    }

    /** @param array<string,mixed> $deck */
    private static function overflow(array $deck): array
    {
        $lines = [];
        for ($i = 1; $i <= 28; $i++) {
            $lines[] = "Line {$i}: the regional figures, restated in full detail, with every caveat.";
        }
        $deck['slides'][1]['elements'][0]['content'] = implode("\n", $lines);
        $deck['slides'][1]['elements'][0]['h'] = 0.18;

        return $deck;
    }

    /** @param array<string,mixed> $deck */
    private static function lowContrast(array $deck): array
    {
        $deck['theme']['colors']['text'] = '#1A2333';
        $deck['theme']['colors']['muted'] = '#182030';

        return $deck;
    }

    /** @param array<string,mixed> $doc */
    private static function withoutTable(array $doc): array
    {
        $doc['blocks'] = array_values(array_filter($doc['blocks'], static fn (array $b): bool => ($b['type'] ?? '') !== 'table'));

        return $doc;
    }
}
