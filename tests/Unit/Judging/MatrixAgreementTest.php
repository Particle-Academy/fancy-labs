<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\Calibration\MatrixMetrics;
use PHPUnit\Framework\TestCase;

/**
 * Raw agreement beside a chance-corrected statistic (Prism, 2026-11-12), so
 * the C6 v1/v2 A/B is comparable: raw agreement alone rewards a judge that
 * gives everything 0.75, because most units ARE 0.75.
 */
final class MatrixAgreementTest extends TestCase
{
    private static function row(string $judge, string $unit, float $score, int $k = 0): array
    {
        return ['judge_id' => $judge, 'criterion_id' => 'C6', 'rubric_variant' => 'anchored', 'unit' => $unit, 'repeat_index' => $k,
            'score' => $score, 'cost_usd' => 0.0, 'latency_ms' => 1, 'error' => null];
    }

    public function test_raw_exact_and_within_one_step_agreement_sit_beside_the_kappa(): void
    {
        $points = [1 => ['kind' => 'clean', 'brief' => 'b', 'target_kind' => null, 'target_id' => null]];
        $rows = [];
        foreach (['/a' => [0.75, 0.75, 0.75], '/b' => [0.75, 0.75, 0.75], '/c' => [0.5, 0.75, 0.75], '/d' => [0.25, 0.5, 0.5]] as $unit => [$cand, $r1, $r2]) {
            $rows[] = self::row('cand', $unit, $cand);
            $rows[] = self::row('r1', $unit, $r1);
            $rows[] = self::row('r2', $unit, $r2);
        }
        $m = MatrixMetrics::compute($points, [1 => $rows], ['cand'], ['r1', 'r2'], ['C6'])['cand']['C6'];
        $this->assertSame(0.5, $m['raw_exact'], '2 of 4 units match the panel median exactly');
        $this->assertSame(1.0, $m['raw_within_step'], 'every unit is within one step');
        $this->assertNotNull($m['agreement']);
        $this->assertLessThan($m['raw_within_step'], $m['agreement'], 'chance correction is stricter than raw agreement');
    }

    public function test_the_panel_alpha_covers_every_judge_per_criterion(): void
    {
        $points = [1 => ['kind' => 'clean', 'brief' => 'b', 'target_kind' => null, 'target_id' => null]];
        $agree = [];
        foreach (['/a' => 1.0, '/b' => 0.5, '/c' => 0.0, '/d' => 0.75] as $unit => $s) {
            foreach (['j1', 'j2', 'j3'] as $j) {
                $agree[] = self::row($j, $unit, $s);
            }
        }
        $panel = MatrixMetrics::panel($points, [1 => $agree], ['C6']);
        $this->assertSame(1.0, $panel['C6']['alpha']);
        $this->assertSame(1.0, $panel['C6']['raw_pairwise_exact']);
        $this->assertSame(4, $panel['C6']['units']);

        $mixed = $agree;
        $mixed[] = self::row('j4', '/a', 0.0);
        $mixed[] = self::row('j4', '/c', 1.0);
        $panel = MatrixMetrics::panel($points, [1 => $mixed], ['C6']);
        $this->assertLessThan(1.0, $panel['C6']['alpha']);
        $this->assertLessThan(1.0, $panel['C6']['raw_pairwise_exact']);
    }
}
