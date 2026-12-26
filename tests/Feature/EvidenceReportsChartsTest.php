<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\ArtifactEvidence;
use App\Lab\Docs\Artifacts;
use App\Lab\Docs\DocTools;
use DarkSlide\Agent as DarkSlideAgent;
use HolySheet\Agent as HolySheetAgent;
use Tests\TestCase;

/**
 * The evidence says whether a document carries charts, and which.
 *
 * It counted fills, merges, formulas and tables, and had no line for charts in
 * any of the three kinds. So a chart the agent DID make was invisible to the
 * reviewer: run #117's workbook drew "MRR grew from $428.5K in Jan to $714.5K by
 * Dec FY2026" as a line chart -- holy-sheet wrote it and reads it back -- and
 * the semantic review failed the lane for "no chart object ... the trend visible
 * at a glance is not evidenced". The writer was right; the lab dropped the fact.
 *
 * The files are written by the installed writers, so this checks the reader
 * against what they really emit.
 */
final class EvidenceReportsChartsTest extends TestCase
{
    /** @param array<string,mixed> $schema */
    private function evidence(string $kind, array $schema, string $ext): string
    {
        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'chart-evidence-'.bin2hex(random_bytes(4)).'.'.$ext;

        $kind === DocTools::KIND_WORKBOOK
            ? HolySheetAgent::write($schema, $path)
            : DarkSlideAgent::write($schema, $path);

        try {
            $parts = Artifacts::partsOf($path);
        } finally {
            @unlink($path);
        }

        return implode("\n", ArtifactEvidence::from($kind, $parts)->forReview());
    }

    public function test_a_workbook_chart_is_reported_with_its_type_and_title(): void
    {
        $evidence = $this->evidence(DocTools::KIND_WORKBOOK, [
            'sheets' => [[
                'name' => 'MRR',
                'cells' => [
                    'A1' => 'Month', 'B1' => 'MRR',
                    'A2' => 'Jan', 'B2' => 100, 'A3' => 'Feb', 'B3' => 120, 'A4' => 'Mar', 'B4' => 150,
                ],
                'charts' => [[
                    'type' => 'line',
                    'title' => 'MRR grew every month',
                    'categories' => 'A2:A4',
                    'series' => [['name' => 'MRR', 'values' => 'B2:B4']],
                    'position' => ['from' => 'D2', 'to' => 'J15'],
                ]],
            ]],
        ], 'xlsx');

        $this->assertStringContainsString('charts: 1', $evidence);
        $this->assertStringContainsString('chart types and titles: line "MRR grew every month"', $evidence);
    }

    public function test_a_workbook_without_charts_says_so(): void
    {
        $evidence = $this->evidence(DocTools::KIND_WORKBOOK, [
            'sheets' => [['name' => 'S', 'cells' => ['A1' => 'x']]],
        ], 'xlsx');

        $this->assertStringContainsString('no charts', $evidence);
    }

    public function test_a_deck_chart_is_reported_too(): void
    {
        $evidence = $this->evidence(DocTools::KIND_DECK, [
            'id' => 'chart-probe',
            'title' => 'Chart probe',
            'theme' => [
                'name' => 'probe',
                'colors' => ['background' => '#FFFFFF', 'text' => '#111827', 'muted' => '#6B7280', 'accent' => '#2563EB', 'surface' => '#F3F4F6'],
                'fonts' => ['heading' => 'Inter', 'body' => 'Inter'],
            ],
            'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => [[
                'id' => 'c1', 'type' => 'chart', 'x' => 0.1, 'y' => 0.1, 'w' => 0.8, 'h' => 0.7,
                'option' => [
                    'title' => ['text' => 'Depot on-time rate'],
                    'xAxis' => ['type' => 'category', 'data' => ['Leeds', 'Bristol']],
                    'yAxis' => ['type' => 'value'],
                    'series' => [['type' => 'bar', 'name' => 'On time', 'data' => [96.1, 95.4]]],
                ],
            ]]]],
        ], 'pptx');

        $this->assertStringContainsString('charts: 1', $evidence);
        // ECharts' vertical bar is a COLUMN chart in Office terms (barDir col).
        $this->assertStringContainsString('chart types and titles: column "Depot on-time rate"', $evidence);
    }
}
