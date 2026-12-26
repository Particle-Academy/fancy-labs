<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteVerdict;
use Tests\TestCase;

/**
 * The website-builder rubric's arithmetic. The model scores dimensions and flags
 * gates; this class does the sums, so the formula cannot drift with a model's
 * mood. A gate the lab can MEASURE is set from the measurement, whatever the
 * model said.
 */
final class SiteVerdictTest extends TestCase
{
    private function dims(int $all): array
    {
        return array_fill_keys(array_keys(SiteVerdict::WEIGHTS), $all);
    }

    public function test_the_weights_sum_to_one(): void
    {
        $this->assertEqualsWithDelta(1.0, array_sum(SiteVerdict::WEIGHTS), 1e-9);
    }

    public function test_the_score_is_the_weighted_sum(): void
    {
        $v = SiteVerdict::judged(['brief_fit' => 90, 'visual_design' => 80, 'responsive' => 70, 'accessibility' => 100, 'editability' => 60], [], [], 's');
        $this->assertSame(round(0.25 * 90 + 0.25 * 80 + 0.20 * 70 + 0.15 * 100 + 0.15 * 60, 1), $v->score());
    }

    public function test_any_gate_zeroes_the_score(): void
    {
        $v = SiteVerdict::judged($this->dims(95), ['invented_fact'], [], 's');
        $this->assertSame(0.0, $v->score());
        $this->assertFalse($v->professional());
    }

    public function test_an_unknown_gate_from_the_model_is_ignored(): void
    {
        $v = SiteVerdict::judged($this->dims(90), ['looks_meh'], [], 's');
        $this->assertSame([], $v->gatesHit);
    }

    public function test_measured_overflow_gates_the_page_even_if_the_model_missed_it(): void
    {
        $v = SiteVerdict::judged($this->dims(95), [], [], 's')->withMeasured(['375' => ['scrollWidth' => 412, 'viewportWidth' => 375]]);
        $this->assertContains('mobile_overflow', $v->gatesHit);
        $this->assertSame(0.0, $v->score());
    }

    public function test_no_overflow_measured_adds_no_gate(): void
    {
        $v = SiteVerdict::judged($this->dims(95), [], [], 's')->withMeasured(['375' => ['scrollWidth' => 375, 'viewportWidth' => 375]]);
        $this->assertSame([], $v->gatesHit);
    }

    public function test_professional_needs_85_overall_and_80_on_visual_and_responsive(): void
    {
        $this->assertTrue(SiteVerdict::judged($this->dims(86), [], [], 's')->professional());

        $weakResponsive = $this->dims(92);
        $weakResponsive['responsive'] = 79;
        $this->assertFalse(SiteVerdict::judged($weakResponsive, [], [], 's')->professional());

        $this->assertFalse(SiteVerdict::judged($this->dims(84), [], [], 's')->professional());
    }

    public function test_not_judged_is_null_never_zero(): void
    {
        $v = SiteVerdict::notJudged('the capture is not available');
        $this->assertNull($v->score());
        $this->assertNull($v->professional());
        $this->assertSame('the capture is not available', $v->toArray()['not_judged_because']);
    }
}
