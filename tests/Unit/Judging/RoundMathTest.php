<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\Rounds\RoundMath;
use PHPUnit\Framework\TestCase;

/**
 * Research 7.8, with the four round pairs it says mu and lambda must classify:
 * a fix with no side effect, a fix with a seeded regression, no fix, and a fix
 * that breaks a gate.
 */
final class RoundMathTest extends TestCase
{
    private const T_PREV = ['b1', 'b2', 'b3', 'b4'];

    private static function items(array $p, array $perRepeat = []): array
    {
        $out = [];
        foreach ($p as $id => $v) {
            $out[$id] = ['p' => $v, 'weight' => 1.0, 'per_repeat' => $perRepeat[$id] ?? []];
        }

        return $out;
    }

    private static function criteria(array $scores, float $eps = 0.1, array $perRepeat = []): array
    {
        $out = [];
        foreach ($scores as $c => $s) {
            $out[$c] = ['score' => $s, 'applicable' => true, 'reliable' => true, 'eps' => $eps, 'per_repeat' => $perRepeat[$c] ?? [0 => $s, 1 => $s, 2 => $s]];
        }

        return $out;
    }

    private static function gates(string $g4 = 'pass'): array
    {
        return [['id' => 'G1', 'status' => 'pass'], ['id' => 'G4', 'status' => $g4]];
    }

    private static function compute(array $prevItems, array $curItems, array $prevCrit, array $curCrit, string $g4 = 'pass'): array
    {
        return RoundMath::compute([
            'round' => 1,
            'target_items' => [...self::T_PREV, 'cr1:1'],
            'previous_target_items' => self::T_PREV,
            'change_request_items' => [['id' => 'cr1:1', 'weight' => 1.0, 'targets' => ['C6']]],
            'items_previous' => $prevItems, 'items_current' => $curItems,
            'criteria_previous' => $prevCrit, 'criteria_current' => $curCrit,
            'gates_previous' => self::gates(), 'gates_current' => self::gates($g4),
            'mu' => 0.5, 'lambda' => 1.0, 'noise_multiplier' => 2.0, 'd_history' => [0 => 0.0],
        ]);
    }

    public function test_a_fix_with_no_side_effect_is_toward(): void
    {
        $r = self::compute(
            self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]),
            self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 1.0]),
            self::criteria(['C3' => 0.75, 'C6' => 0.5]), self::criteria(['C3' => 0.75, 'C6' => 0.75]),
        );
        $this->assertSame(1.0, $r['sat']);
        $this->assertNull($r['fix_rate'], 'nothing in T_0 had failed, so there is nothing to fix');
        $this->assertEqualsWithDelta(0.8, $r['a_previous_on_current_target'], 1e-9);
        $this->assertEqualsWithDelta(1.0, $r['a_current'], 1e-9);
        $this->assertEqualsWithDelta(0.2, $r['m'], 1e-9);
        $this->assertSame('up', $r['deltas']['C6']['direction']);
        $this->assertTrue($r['deltas']['C6']['targeted']);
        $this->assertSame('flat', $r['deltas']['C3']['direction']);
        $this->assertSame(0, $r['regressions']['total']);
        $this->assertSame('TOWARD', $r['verdict']);
        $this->assertFalse($r['satisfied_with_regressions']);
    }

    public function test_a_fix_with_a_seeded_regression_is_away_and_never_reported_clean(): void
    {
        $r = self::compute(
            self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]),
            self::items(['b1' => 0.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 1.0]),
            self::criteria(['C3' => 0.75, 'C6' => 0.5]), self::criteria(['C3' => 0.25, 'C6' => 0.75]),
        );
        $this->assertSame(['b1'], $r['regressions']['items']);
        $this->assertSame(['C3'], $r['regressions']['criteria']);
        $this->assertSame(2, $r['regressions']['total']);
        // (0.8 - 0.8) + 0.5 * (-0.5) - 1 * 2 / 5
        $this->assertEqualsWithDelta(-0.65, $r['m'], 1e-9);
        $this->assertSame('AWAY', $r['verdict']);
        $this->assertTrue($r['satisfied_with_regressions'], 'every request satisfied, but not clean');
    }

    public function test_no_fix_is_neutral(): void
    {
        $same = self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]);
        $r = self::compute($same, $same, self::criteria(['C3' => 0.75, 'C6' => 0.5]), self::criteria(['C3' => 0.75, 'C6' => 0.5]));
        $this->assertSame(0.0, $r['sat']);
        $this->assertEqualsWithDelta(0.0, $r['m'], 1e-9);
        $this->assertSame('NEUTRAL', $r['verdict']);
    }

    public function test_a_fix_that_breaks_a_gate_is_away_whatever_m_says(): void
    {
        $r = self::compute(
            self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]),
            self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 1.0]),
            self::criteria(['C3' => 0.75, 'C6' => 0.5]), self::criteria(['C3' => 0.75, 'C6' => 0.75]), g4: 'fail',
        );
        $this->assertGreaterThan(0, $r['m']);
        $this->assertSame(['G4'], $r['regressions']['gates']);
        $this->assertSame('AWAY', $r['verdict']);
    }

    public function test_a_change_within_the_noise_floor_is_flat_and_movement_noise_comes_from_repeats(): void
    {
        $prevItems = self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0], ['cr1:1' => [0 => 0.0, 1 => 0.0, 2 => 0.0]]);
        // The judged CR item passes on repeats 0 and 2 only: real but noisy.
        $curItems = self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 1.0], ['cr1:1' => [0 => 1.0, 1 => 0.0, 2 => 1.0]]);
        $r = self::compute($prevItems, $curItems,
            self::criteria(['C3' => 0.75, 'C6' => 0.5]), self::criteria(['C3' => 0.70, 'C6' => 0.5]));
        $this->assertSame('flat', $r['deltas']['C3']['direction'], '|-0.05| is inside eps 0.1');
        $this->assertSame([], $r['regressions']['criteria']);
        // M per repeat: 0.175, -0.025, 0.175 -> SD 0.11547, eps_M 0.23094.
        $this->assertEqualsWithDelta(0.175, $r['m'], 1e-9);
        $this->assertEqualsWithDelta(2 * 0.1154700538, $r['eps_m'], 1e-6);
        $this->assertCount(3, $r['m_per_repeat']);
        $this->assertSame('NEUTRAL', $r['verdict'], 'a fix the judges see only two times in three is inside the movement noise');
    }

    public function test_fix_rate_counts_earlier_failures_that_now_pass(): void
    {
        $r = self::compute(
            self::items(['b1' => 0.0, 'b2' => 0.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]),
            self::items(['b1' => 1.0, 'b2' => 0.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]),
            self::criteria(['C3' => 0.75]), self::criteria(['C3' => 0.75]),
        );
        $this->assertSame(0.5, $r['fix_rate']);
        $this->assertSame([0 => 0.0, 1 => 0.4], $r['trajectory']);
    }

    public function test_the_parameters_are_returned_with_the_result(): void
    {
        $same = self::items(['b1' => 1.0, 'b2' => 1.0, 'b3' => 1.0, 'b4' => 1.0, 'cr1:1' => 0.0]);
        $r = self::compute($same, $same, self::criteria(['C3' => 0.75]), self::criteria(['C3' => 0.75]));
        $this->assertSame(0.5, $r['params']['mu']);
        $this->assertSame(1.0, $r['params']['lambda']);
        $this->assertSame(2.0, $r['params']['noise_multiplier']);
        $this->assertSame(['C3' => 0.1], $r['params']['eps']);
        $this->assertSame(RoundMath::FORMULA, $r['params']['formula']);
    }
}
