<?php

declare(strict_types=1);

namespace Tests\Unit\Judging;

use App\Lab\Judging\Stats\Scale;
use PHPUnit\Framework\TestCase;

final class ScaleStatsTest extends TestCase
{
    public function test_the_scale_is_vision2webs_five_anchored_levels(): void
    {
        $this->assertSame([0.0, 0.25, 0.5, 0.75, 1.0], Scale::LEVELS);
        $this->assertTrue(Scale::isLevel(0.75));
        $this->assertFalse(Scale::isLevel(0.7));
        $this->assertSame(0.5, Scale::nearest(0.6));
        $this->assertSame(0.75, Scale::nearest(0.625), 'a tie rounds up, so the median of 0.5 and 0.75 is not marked down');
    }

    public function test_median_and_sample_sd(): void
    {
        $this->assertSame(0.5, Scale::median([1.0, 0.5, 0.0]));
        $this->assertSame(0.625, Scale::median([0.5, 0.75]));
        $this->assertNull(Scale::median([]));
        $this->assertEqualsWithDelta(0.25, Scale::sd([0.5, 0.75, 1.0]), 1e-9);
        $this->assertSame(0.0, Scale::sd([0.5]), 'one repeat has no spread to measure; reported as 0 with n=1 beside it');
    }

    public function test_quadratic_weighted_kappa(): void
    {
        $this->assertSame(1.0, Scale::qwk([0.0, 0.5, 1.0, 0.25], [0.0, 0.5, 1.0, 0.25]));
        // Off by one step everywhere is still strong agreement under quadratic weights.
        $offByOne = Scale::qwk([0.0, 0.25, 0.5, 0.75, 1.0, 0.0, 1.0], [0.25, 0.25, 0.75, 0.75, 1.0, 0.0, 0.75]);
        $this->assertGreaterThan(0.7, $offByOne);
        $this->assertLessThan(1.0, $offByOne);
        // Reversed is negative.
        $this->assertLessThan(0.0, Scale::qwk([0.0, 0.25, 0.75, 1.0], [1.0, 0.75, 0.25, 0.0]));
        $this->assertNull(Scale::qwk([], []));
    }

    public function test_qwk_with_no_variance_in_either_rater_is_agreement_only_when_identical(): void
    {
        $this->assertSame(1.0, Scale::qwk([0.75, 0.75], [0.75, 0.75]));
        $this->assertSame(0.0, Scale::qwk([0.75, 0.75], [0.5, 0.5]));
    }
}
