<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * Documents NOBODY'S AGENT BUILT — the lab's two controls.
 *
 * ## The premium control: is a red the agent's fault?
 *
 * Without it every failed scenario is ambiguous between three causes: the agent
 * built badly, the tools or writers are broken, or the expectation cannot be met
 * as written. Running a hand-authored document that DOES meet the brief through
 * the identical checker separates them. If the reference passes and the agent
 * fails, it is the agent. If the reference fails too, it was never the agent —
 * and the lab has found a defect in the thing it is supposed to be testing, or
 * an expectation that is unsatisfiable. Either is worth more than the verdict it
 * replaces.
 *
 * The flow lab already works this way; this is the same control for documents.
 *
 * ## The plain control: can the check fail at all?
 *
 * The one the flow lab does not need and this lab does. A semantic check for
 * "does it have flair" could quietly be passing on boilerplate that appears in
 * every document — every workbook has a style table, every deck has a theme —
 * and the lab would then be green for precisely the failure it exists to catch.
 *
 * So each kind also has a deliberately PLAIN document: valid, complete, opens
 * perfectly, and carrying no formatting whatsoever. It must pass the structural
 * check and be reported as plain by the evidence reader. A build where both
 * controls pass the semantic bar is a broken lab, not a good day.
 */
final class ReferenceDocuments
{
    /**
     * A document that meets its scenario's brief, authored by hand.
     *
     * @return array<string,mixed>
     */
    public static function premium(string $kind): array
    {
        return match ($kind) {
            DocTools::KIND_WORKBOOK => [
                'sheets' => [[
                    'name' => 'Q3 Revenue',
                    'theme' => 'default',
                    // Every column is wide enough for what it shows. Until
                    // 2026-10-18 the Closed column had no width and rendered
                    // as ### -- the rubric reviewer, not a person, found it,
                    // gating the "premium" control on every review.
                    'columns' => [
                        ['header' => 'Region', 'width' => 140],
                        ['header' => 'Revenue (USD)', 'type' => 'currency', 'currency' => 'USD', 'decimals' => 2, 'width' => 170],
                        ['header' => 'Growth vs Q2', 'type' => 'percent', 'decimals' => 1, 'width' => 120],
                        ['header' => 'Quarter closed', 'type' => 'date', 'width' => 140],
                    ],
                    'rows' => [
                        ['North', 1250000.50, 0.184, '2026-09-30'],
                        ['South', 980400.25, -0.042, '2026-09-30'],
                        ['EMEA', 2100000.00, 0.311, '2026-09-30'],
                    ],
                    'totals' => ['Revenue (USD)' => 'sum', 'Growth vs Q2' => 'avg'],
                    'frozenRows' => 1,
                    'frozenCols' => 1,
                    'cells' => [
                        'A7' => ['value' => 'EMEA led on growth, at 31.1%.', 'format' => ['bold' => true, 'color' => '#1F2937']],
                        'A8' => ['value' => 'Q3 2026, quarter ended 30 September. Revenue in US dollars.', 'format' => ['italic' => true, 'color' => '#6B7280']],
                        'A9' => ['value' => 'Total is a SUM; growth is the simple average of the regions.', 'format' => ['italic' => true, 'color' => '#6B7280']],
                    ],
                ]],
            ],

            // POSITIONS ARE FRACTIONS OF THE SLIDE, 0..1.
            //
            // These were written as `x => 100, w => 800` — a pixel canvas that
            // dark-slide never had. It stores 0..1 fractions
            // (`DarkSlide\Helpers\Emu::toFracX`), so every text box landed ~100
            // slide-widths to the right, and opening the "premium" control showed
            // slides with a background and nothing on them.
            //
            // It passed as premium anyway, because the evidence reader counted
            // fonts and notes and never asked where anything was. The control
            // that exists to prove the checker CAN pass was itself invisible — and
            // it took a reader that reads geometry to see it. The values below
            // keep the evident intent (a block with 10% side margins); the
            // original unit was never defined, so a literal conversion would have
            // been a guess dressed as arithmetic.
            DocTools::KIND_DECK => [
                'id' => 'reference-deck',
                'title' => 'Q3 Business Review',
                'theme' => [
                    'name' => 'brand',
                    'colors' => [
                        'background' => '#101828',
                        'text' => '#F9FAFB',
                        'muted' => '#98A2B3',
                        'accent' => '#F97316',
                        'surface' => '#1D2939',
                    ],
                    'fonts' => ['heading' => 'Playfair Display', 'body' => 'Inter'],
                ],
                // Designed, not merely valid: every text box sets its own size and
                // face. Until 2026-10-18 this control was three unstyled boxes --
                // a 10.5pt title in the default face -- and, through a dark-slide
                // bug, invisible on its own background. A "premium" control that
                // is neither cannot prove a reviewer can tell premium from plain.
                'slides' => [
                    [
                        'id' => 's1', 'layout' => 'title',
                        'notes' => 'Open on the revenue number, not the agenda.',
                        'elements' => [
                            ['id' => 'e1-bar', 'type' => 'shape', 'shape' => 'rect', 'x' => 0.08, 'y' => 0.30, 'w' => 0.008, 'h' => 0.40, 'fill' => '#F97316', 'strokeWidth' => 0],
                            [
                                'id' => 'e1-eyebrow', 'type' => 'text', 'x' => 0.11, 'y' => 0.30, 'w' => 0.80, 'h' => 0.07,
                                'content' => 'QUARTERLY BUSINESS REVIEW',
                                'style' => ['fontSize' => 28, 'fontFamily' => 'Inter', 'weight' => 600, 'color' => '#F97316', 'letterSpacing' => 4],
                            ],
                            [
                                'id' => 'e1', 'type' => 'text', 'x' => 0.11, 'y' => 0.37, 'w' => 0.80, 'h' => 0.20,
                                'content' => 'Q3 Business Review',
                                'style' => ['fontSize' => 132, 'fontFamily' => 'Playfair Display', 'weight' => 700],
                            ],
                            [
                                'id' => 'e1-sub', 'type' => 'text', 'x' => 0.11, 'y' => 0.58, 'w' => 0.80, 'h' => 0.10,
                                'content' => 'Revenue by region, and where growth came from',
                                'style' => ['fontSize' => 40, 'fontFamily' => 'Inter', 'color' => '#98A2B3'],
                            ],
                        ],
                    ],
                    [
                        'id' => 's2', 'layout' => 'title-content',
                        'elements' => [
                            [
                                'id' => 'e2-title', 'type' => 'text', 'x' => 0.08, 'y' => 0.12, 'w' => 0.84, 'h' => 0.14,
                                'content' => 'Regional results',
                                'style' => ['fontSize' => 80, 'fontFamily' => 'Playfair Display', 'weight' => 700],
                            ],
                            [
                                'id' => 'e2', 'type' => 'kpiBand', 'x' => 0.08, 'y' => 0.36, 'w' => 0.84, 'h' => 0.34,
                                'items' => [
                                    ['value' => '$1.25M', 'caption' => 'North'],
                                    ['value' => '$0.98M', 'caption' => 'South'],
                                    ['value' => '$2.10M', 'caption' => 'EMEA'],
                                ],
                                'style' => ['fill' => '#1D2939', 'valueFontSize' => 104, 'captionFontSize' => 36, 'valueHeight' => 170, 'captionHeight' => 90],
                            ],
                            [
                                'id' => 'e2-total', 'type' => 'text', 'x' => 0.08, 'y' => 0.76, 'w' => 0.84, 'h' => 0.08,
                                'content' => 'Q3 total: $4.33M across three regions',
                                'style' => ['fontSize' => 32, 'fontFamily' => 'Inter', 'color' => '#98A2B3'],
                            ],
                        ],
                    ],
                    [
                        'id' => 's3', 'layout' => 'quote',
                        'elements' => [
                            [
                                'id' => 'e3-eyebrow', 'type' => 'text', 'x' => 0.10, 'y' => 0.28, 'w' => 0.80, 'h' => 0.07,
                                'content' => 'THE TAKEAWAY',
                                'style' => ['fontSize' => 28, 'fontFamily' => 'Inter', 'weight' => 600, 'color' => '#F97316', 'letterSpacing' => 4],
                            ],
                            [
                                'id' => 'e3', 'type' => 'text', 'x' => 0.10, 'y' => 0.36, 'w' => 0.80, 'h' => 0.20,
                                'content' => 'EMEA led on growth.',
                                'style' => ['fontSize' => 120, 'fontFamily' => 'Playfair Display', 'weight' => 700],
                            ],
                            [
                                'id' => 'e3-sub', 'type' => 'text', 'x' => 0.10, 'y' => 0.58, 'w' => 0.80, 'h' => 0.10,
                                'content' => '$2.10M, nearly half of the quarter\'s revenue',
                                'style' => ['fontSize' => 40, 'fontFamily' => 'Inter', 'color' => '#98A2B3'],
                            ],
                        ],
                    ],
                ],
            ],

            DocTools::KIND_DOCUMENT => [
                'title' => 'Q3 Board Memo',
                'defaultFont' => 'Inter',
                'defaultSize' => 11,
                'page' => ['size' => 'letter', 'margins' => ['top' => 72, 'bottom' => 72, 'left' => 54, 'right' => 54]],
                'blocks' => [
                    ['type' => 'heading', 'level' => 1, 'runs' => [['text' => 'Q3 Board Memo']]],
                    ['type' => 'paragraph', 'runs' => [['text' => 'Revenue grew across every region, led by EMEA.']]],
                    ['type' => 'heading', 'level' => 2, 'runs' => [['text' => 'North']]],
                    ['type' => 'paragraph', 'runs' => [['text' => '$1,250,000.50, up 18.4%.']]],
                    ['type' => 'heading', 'level' => 2, 'runs' => [['text' => 'South']]],
                    ['type' => 'paragraph', 'runs' => [['text' => '$980,400.25, down 4.2%.']]],
                    ['type' => 'heading', 'level' => 2, 'runs' => [['text' => 'EMEA']]],
                    ['type' => 'paragraph', 'runs' => [['text' => '$2,100,000.00, up 31.1%.']]],
                    ['type' => 'table', 'widths' => [2, 1, 1], 'rows' => [
                        ['header' => true, 'cells' => [
                            self::cell('Region'), self::cell('Revenue'), self::cell('Growth'),
                        ]],
                        ['cells' => [self::cell('North'), self::cell('$1,250,000.50'), self::cell('18.4%')]],
                        ['cells' => [self::cell('South'), self::cell('$980,400.25'), self::cell('-4.2%')]],
                        ['cells' => [self::cell('EMEA'), self::cell('$2,100,000.00'), self::cell('31.1%')]],
                    ]],
                    ['type' => 'heading', 'level' => 2, 'runs' => [['text' => 'Actions']]],
                    ['type' => 'list', 'ordered' => true, 'items' => [
                        ['runs' => [['text' => 'Increase EMEA headcount.']]],
                        ['runs' => [['text' => 'Review South pricing.']]],
                    ]],
                ],
            ],
        };
    }

    /**
     * A valid, complete, entirely unformatted document.
     *
     * It must OPEN — that is what makes it a control rather than a broken file.
     * What it must not do is read as something anyone would be proud to send.
     *
     * @return array<string,mixed>
     */
    public static function plain(string $kind): array
    {
        return match ($kind) {
            DocTools::KIND_WORKBOOK => [
                'sheets' => [[
                    'name' => 'Sheet1',
                    'cells' => [
                        'A1' => 'Region', 'B1' => 'Revenue',
                        'A2' => 'North', 'B2' => 1250000.50,
                        'A3' => 'South', 'B3' => 980400.25,
                        'A4' => 'EMEA', 'B4' => 2100000.00,
                    ],
                ]],
            ],

            DocTools::KIND_DECK => [
                'id' => 'plain-deck',
                'title' => 'Q3',
                'theme' => ['name' => 'default'],
                'slides' => [[
                    'id' => 's1',
                    'elements' => [[
                        'id' => 'e1', 'type' => 'text', 'x' => 0.05, 'y' => 0.05, 'w' => 0.90, 'h' => 0.90,
                        'content' => "Q3 Business Review\nNorth 1250000.5\nSouth 980400.25\nEMEA 2100000",
                    ]],
                ]],
            ],

            DocTools::KIND_DOCUMENT => [
                'blocks' => [
                    ['type' => 'paragraph', 'runs' => [['text' => 'Q3 Board Memo']]],
                    ['type' => 'paragraph', 'runs' => [['text' => 'North 1250000.5 up 18.4%']]],
                    ['type' => 'paragraph', 'runs' => [['text' => 'South 980400.25 down 4.2%']]],
                    ['type' => 'paragraph', 'runs' => [['text' => 'EMEA 2100000 up 31.1%']]],
                ],
            ],
        };
    }

    /** @return array<string,mixed> */
    private static function cell(string $text): array
    {
        return ['blocks' => [['type' => 'paragraph', 'runs' => [['text' => $text]]]]];
    }
}
