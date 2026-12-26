<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\Stats\Krippendorff;
use PHPUnit\Framework\TestCase;

/**
 * Reliability is only worth reporting if the statistic is the real one.
 *
 * The fixture is Krippendorff's own worked example ("Computing Krippendorff's
 * Alpha-Reliability", 2011): 4 observers, 12 units, values 1 to 5, with missing
 * data. Its published answers are nominal 0.743, ordinal 0.815, interval 0.849.
 * Three metrics agreeing with three published numbers is what makes the
 * coincidence-matrix machinery trustworthy, not one.
 */
final class KrippendorffTest extends TestCase
{
    /** @return list<array<string, float|null>> unit => [observer => value] */
    private static function example(): array
    {
        $rows = [
            'A' => [1, 2, 3, 3, 2, 1, 4, 1, 2, null, null, null],
            'B' => [1, 2, 3, 3, 2, 2, 4, 1, 2, 5, null, 3],
            'C' => [null, 3, 3, 3, 2, 3, 4, 2, 2, 5, 1, null],
            'D' => [1, 2, 3, 3, 2, 4, 4, 1, 2, 5, 1, null],
        ];
        $units = [];
        for ($u = 0; $u < 12; $u++) {
            foreach ($rows as $observer => $values) {
                $units[$u][$observer] = $values[$u] === null ? null : (float) $values[$u];
            }
        }

        return $units;
    }

    public function test_it_reproduces_krippendorffs_published_example_for_three_metrics(): void
    {
        $this->assertEqualsWithDelta(0.743, Krippendorff::alpha(self::example(), 'nominal'), 0.0005);
        $this->assertEqualsWithDelta(0.815, Krippendorff::alpha(self::example(), 'ordinal'), 0.0005);
        $this->assertEqualsWithDelta(0.849, Krippendorff::alpha(self::example(), 'interval'), 0.0005);
    }

    public function test_perfect_agreement_is_one_and_identical_values_are_perfect_agreement(): void
    {
        $this->assertSame(1.0, Krippendorff::alpha([['a' => 0.5, 'b' => 0.5], ['a' => 1.0, 'b' => 1.0]], 'ordinal'));
        // Every value the same: no disagreement observed, none expected. Reported
        // as perfect agreement rather than as a division by zero.
        $this->assertSame(1.0, Krippendorff::alpha([['a' => 0.75, 'b' => 0.75, 'c' => 0.75]], 'ordinal'));
    }

    public function test_systematic_disagreement_is_below_the_tentative_bar(): void
    {
        $units = [['a' => 0.0, 'b' => 1.0], ['a' => 1.0, 'b' => 0.0], ['a' => 0.25, 'b' => 0.75], ['a' => 0.75, 'b' => 0.25]];
        $this->assertLessThan(0.667, Krippendorff::alpha($units, 'ordinal'));
    }

    public function test_units_with_fewer_than_two_values_are_not_pairable_and_no_pairs_is_null(): void
    {
        $this->assertNull(Krippendorff::alpha([['a' => 1.0, 'b' => null], ['a' => null, 'b' => 0.5]], 'ordinal'));
        $this->assertNull(Krippendorff::alpha([], 'ordinal'));
    }

    public function test_an_unknown_metric_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Krippendorff::alpha(self::example(), 'ratio-ish');
    }
}
