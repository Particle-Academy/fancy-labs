<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\Judging\Scoring\Aggregator;
use Tests\TestCase;

final class AggregatorTest extends TestCase
{
    private const ROUTES = ['/', '/pricing', '/signup'];

    /** @param array<string, array<string, list<float>>> $byJudge judge => route => repeats; same for both variants unless $variants given */
    private static function scores(string $criterion, array $byJudge, ?array $variantShift = null): array
    {
        $rows = [];
        foreach ($byJudge as $judge => $byUnit) {
            foreach (['anchored', 'deduction'] as $v) {
                foreach ($byUnit as $unit => $repeats) {
                    foreach ($repeats as $k => $score) {
                        $shift = $variantShift[$v] ?? 0.0;
                        $rows[] = ['criterion_id' => $criterion, 'judge_id' => $judge, 'rubric_variant' => $v, 'unit' => $unit, 'repeat_index' => $k,
                            'score' => max(0.0, min(1.0, $score + $shift)), 'item_verdicts' => [], 'error' => null];
                    }
                }
            }
        }

        return $rows;
    }

    private static function criteria(): array
    {
        return (new RubricCatalog)->get('site-quality', 'anchored')->criteria;
    }

    private static function items(): array
    {
        return [
            ['id' => 'fact:/:1', 'kind' => 'executable', 'text' => 'f', 'weight' => 1.0, 'criteria' => ['C1'], 'source' => 'brief.acceptance'],
            ['id' => 'form:/signup:signup', 'kind' => 'executable', 'text' => 'form', 'weight' => 1.0, 'criteria' => ['C1', 'C2'], 'source' => 'brief.acceptance'],
            ['id' => 'semantic:1', 'kind' => 'judged', 'text' => 'No invented prices.', 'weight' => 1.0, 'criteria' => ['C1'], 'source' => 'brief.semantic'],
            ['id' => 'brief', 'kind' => 'context', 'text' => 'The brief.', 'weight' => 0.0, 'criteria' => [], 'source' => 'brief.text'],
        ];
    }

    private static function c1(array $verdicts): array
    {
        $rows = [];
        foreach ($verdicts as $judge => $verdict) {
            foreach (['anchored', 'deduction'] as $v) {
                $rows[] = ['criterion_id' => 'C1', 'judge_id' => $judge, 'rubric_variant' => $v, 'unit' => 'site', 'repeat_index' => 0, 'score' => null,
                    'item_verdicts' => [['id' => 'semantic:1', 'verdict' => $verdict, 'reason' => 'r']], 'error' => null];
            }
        }

        return $rows;
    }

    public function test_agreeing_judges_are_reliable_and_the_panel_median_is_the_score(): void
    {
        $agree = [];
        foreach (['j1', 'j2', 'j3'] as $i => $j) {
            $agree[$j] = ['/' => [0.75], '/pricing' => [0.5], '/signup' => [$i === 2 ? 0.75 : 1.0]];
        }
        $r = Aggregator::aggregate(self::criteria(), self::scores('C3', $agree), self::items(), ['fact:/:1' => ['p' => 1.0], 'form:/signup:signup' => ['p' => 1.0]], ['lcp_ms_median' => 1200]);
        $c3 = $r['criteria']['C3'];
        $this->assertTrue($c3['reliable'], 'alpha '.var_export($c3['alpha'], true));
        $this->assertGreaterThanOrEqual(0.667, $c3['alpha']);
        $this->assertEqualsWithDelta(0.75, $c3['score'], 1e-9);
        $this->assertEqualsWithDelta(0.75, $c3['judges']['j1'], 1e-9);
        $this->assertNotContains('C3', $r['excluded']);
    }

    public function test_a_low_agreement_criterion_is_flagged_excluded_from_q_and_sent_to_human_review(): void
    {
        $disagree = [
            'j1' => ['/' => [1.0], '/pricing' => [0.0], '/signup' => [1.0]],
            'j2' => ['/' => [0.0], '/pricing' => [1.0], '/signup' => [0.25]],
            'j3' => ['/' => [0.5], '/pricing' => [0.75], '/signup' => [0.0]],
        ];
        $codeItems = ['fact:/:1' => ['p' => 1.0], 'form:/signup:signup' => ['p' => 0.0]];
        $r = Aggregator::aggregate(self::criteria(), self::scores('C3', $disagree), self::items(), $codeItems, ['lcp_ms_median' => 1200]);
        $c3 = $r['criteria']['C3'];
        $this->assertLessThan(0.667, $c3['alpha']);
        $this->assertFalse($c3['reliable']);
        $this->assertTrue($c3['needs_human_review']);
        $this->assertContains('low_agreement', $c3['flags']);
        $this->assertContains('C3', $r['excluded']);

        // Q is computed only from what is applicable and reliable: C1 (0.5, the judged
        // item is unjudged so C1 is unreliable too), C2 (0), C10 (1). Everything judged
        // and unscored is excluded.
        $this->assertFalse($r['criteria']['C1']['reliable']);
        $this->assertEqualsWithDelta((0.15 * 0.0 + 0.03 * 1.0) / (0.15 + 0.03), $r['q'], 1e-5);
    }

    public function test_rubric_variants_that_disagree_beyond_the_noise_floor_are_flagged(): void
    {
        $steady = [];
        foreach (['j1', 'j2', 'j3'] as $j) {
            $steady[$j] = ['/' => [0.75, 0.75, 0.75], '/pricing' => [0.5, 0.5, 0.75], '/signup' => [1.0, 1.0, 1.0]];
        }
        $r = Aggregator::aggregate(self::criteria(), self::scores('C5', $steady, ['anchored' => 0.0, 'deduction' => -0.5]), self::items(), [], ['lcp_ms_median' => 1200]);
        $c5 = $r['criteria']['C5'];
        $this->assertNotNull($c5['repeat_sd']);
        $this->assertEqualsWithDelta(2 * $c5['repeat_sd'], $c5['eps'], 1e-5);
        $this->assertContains('variant_disagreement', $c5['flags']);
        $this->assertTrue($c5['needs_human_review']);
        $this->assertCount(3, $c5['per_repeat']);
    }

    public function test_judged_checklist_items_are_decided_by_majority_and_c1_is_pass_plus_half_partial(): void
    {
        $r = Aggregator::aggregate(self::criteria(), self::c1(['j1' => 'pass', 'j2' => 'pass', 'j3' => 'fail']), self::items(),
            ['fact:/:1' => ['p' => 1.0], 'form:/signup:signup' => ['p' => 0.0]], ['lcp_ms_median' => 3000]);
        $this->assertSame(1.0, $r['items']['semantic:1']['p']);
        $this->assertSame('panel', $r['items']['semantic:1']['basis']);
        $this->assertArrayNotHasKey('brief', $r['items'], 'the brief text is context, never scored');
        $this->assertEqualsWithDelta(2 / 3, $r['criteria']['C1']['score'], 1e-5);
        $this->assertSame(0.0, $r['criteria']['C2']['score']);
        $this->assertSame(0.5, $r['criteria']['C10']['score'], '3.0 s LCP is "needs improvement"');
    }

    public function test_missing_inputs_are_not_applicable_rather_than_zero(): void
    {
        $items = [['id' => 'fact:/:1', 'kind' => 'executable', 'text' => 'f', 'weight' => 1.0, 'criteria' => ['C1'], 'source' => 'brief.acceptance']];
        $r = Aggregator::aggregate(self::criteria(), [], $items, ['fact:/:1' => ['p' => 1.0]], ['lcp_ms_median' => null]);
        $this->assertFalse($r['criteria']['C2']['applicable']);
        $this->assertFalse($r['criteria']['C10']['applicable']);
        $this->assertContains('unscored', $r['criteria']['C3']['flags']);
        $this->assertSame(1.0, $r['q'], 'only C1 counted: every judged criterion was unscored and excluded');
        $this->assertContains('C3', $r['excluded']);
    }
}
