<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Rubrics\RubricCatalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Rubric C6 v2 (Prism's advice, 2026-11-12), as a NEW version beside v1, so
 * the next calibration can A/B them. v1 was used by paid calibrations and is
 * frozen: its digests are pinned to the values the live lab recorded.
 */
final class RubricVersionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_v1_is_byte_for_byte_the_version_the_live_lab_froze(): void
    {
        $catalog = new RubricCatalog;
        $this->assertSame('6273c1d881a55e6f887ea5bb0e85076e945d7f6fab54536c9ba3791528fea50d', $catalog->get('site-quality', 'anchored', 1)->digest);
        $this->assertSame('4dcda0afd498670df1ada8cc581eb5dc3b9b1e3fd077a149177cb292af741d84', $catalog->get('site-quality', 'deduction', 1)->digest);
    }

    public function test_both_versions_exist_and_the_default_stays_v1_until_the_ab_decides(): void
    {
        $catalog = new RubricCatalog;
        $this->assertSame([1, 2], $catalog->versions('site-quality'));
        $this->assertSame(1, $catalog->get('site-quality', 'anchored')->version);
        $this->assertSame(2, $catalog->get('site-quality', 'anchored', 2)->version);
        $catalog->freeze('site-quality', 'anchored', 1);
        $catalog->freeze('site-quality', 'anchored', 2);
        $this->assertDatabaseCount('judging_rubric_versions', 2);
    }

    public function test_v2_changes_c6_only_in_both_variants(): void
    {
        $catalog = new RubricCatalog;
        foreach (['anchored', 'deduction'] as $variant) {
            $v1 = $catalog->get('site-quality', $variant, 1);
            $v2 = $catalog->get('site-quality', $variant, 2);
            $this->assertSame($v1->criteria, $v2->criteria, 'criteria, weights and sources are unchanged');
            foreach (array_keys($v1->phrasing) as $c) {
                if ($c !== 'C6') {
                    $this->assertSame($v1->phrasing[$c], $v2->phrasing[$c], "{$c} is unchanged in {$variant}");
                }
            }
            $this->assertNotSame($v1->phrasing['C6'], $v2->phrasing['C6']);
        }
    }

    public function test_c6_v2_judges_text_only_states_its_exclusions_and_asks_for_quotes_first(): void
    {
        foreach (['anchored', 'deduction'] as $variant) {
            $c6 = (new RubricCatalog)->get('site-quality', $variant, 2)->phrasing['C6'];
            $this->assertSame('text', $c6['inputs'], 'no screenshots: layout cannot halo into copy');
            $this->assertSame('quotes', $c6['evidence']);
            $this->assertStringContainsString('Ignore visual layout, spacing and styling', $c6['exclusions']);
            foreach (['C3', 'C5', 'C7'] as $other) {
                $this->assertStringContainsString($other, $c6['exclusions']);
            }
        }
    }

    public function test_c6_v2_anchors_carry_no_presentation_wording(): void
    {
        foreach (['anchored', 'deduction'] as $variant) {
            $c6 = (new RubricCatalog)->get('site-quality', $variant, 2)->phrasing['C6'];
            $scored = strtolower($c6['question'].' '.implode(' ', $c6['levels'] ?? $c6['deductions']));
            foreach (['scannable', 'scan', 'wall of text', 'walls of text', 'layout', 'spacing', 'styling', 'visual', 'font', 'colour', 'color'] as $word) {
                $this->assertStringNotContainsString($word, $scored, "{$variant}: '{$word}' is presentation, not copy");
            }
        }
    }

    public function test_c6_v2_has_a_worked_example_per_level_a_boundary_case_and_a_crowded_layout_counterexample(): void
    {
        foreach (['anchored', 'deduction'] as $variant) {
            $examples = (new RubricCatalog)->get('site-quality', $variant, 2)->phrasing['C6']['examples'];
            $levels = array_column($examples, 'score');
            foreach (['0', '0.25', '0.5', '0.75', '1'] as $level) {
                $this->assertContains($level, $levels, "{$variant}: no example at {$level}");
            }
            $kinds = array_column($examples, 'kind');
            $this->assertContains('boundary', $kinds);
            $counter = array_values(array_filter($examples, static fn ($e) => $e['kind'] === 'counterexample'));
            $this->assertCount(1, $counter);
            $this->assertStringContainsString('crowded', strtolower($counter[0]['case']));
            $this->assertContains($counter[0]['score'], ['0.75', '1'], 'good content on a crowded page scores high on copy');
            $boundary = array_values(array_filter($examples, static fn ($e) => $e['kind'] === 'boundary'))[0];
            $this->assertContains($boundary['score'], ['0.5', '0.75'], 'the boundary sits on the 2-versus-3 line');
            foreach ($examples as $e) {
                $this->assertNotSame('', trim($e['rationale']));
            }
            $this->assertCount(count($examples), array_unique(array_column($examples, 'case')), 'examples are varied');
        }
    }

    public function test_the_rendered_c6_v2_text_puts_each_rationale_before_its_score(): void
    {
        $text = (new RubricCatalog)->get('site-quality', 'anchored', 2)->prompt('C6');
        $this->assertStringContainsString('Ignore visual layout, spacing and styling', $text);
        $r = strpos($text, 'Rationale:');
        $s = strpos($text, 'Score:', $r);
        $this->assertNotFalse($r);
        $this->assertNotFalse($s);
        $this->assertLessThan($s, $r);
    }
}
