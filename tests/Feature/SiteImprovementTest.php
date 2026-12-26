<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteImprovement;
use Prism\Harness\Modes\ModeRegistry;
use Tests\TestCase;
use UnexpectedValueException;

final class SiteImprovementTest extends TestCase
{
    private function edit(): array
    {
        return ['kind' => 'guide_edit', 'evidence_lane_ids' => [11], 'rationale' => 'The development page has a weak mobile CTA.',
            'source_quote' => 'Keep the CTA clear.', 'replacement' => 'Keep the CTA clear at 375 px.', 'capability_gap' => ''];
    }

    public function test_one_edit_cites_only_development_evidence_and_produces_one_exact_candidate(): void
    {
        $guide = "Start.\nKeep the CTA clear.\nFinish.";
        $proposal = SiteImprovement::parse($this->edit(), $guide, [11, 12]);
        $this->assertSame("Start.\nKeep the CTA clear at 375 px.\nFinish.", $proposal->candidateGuide);
        $this->assertSame([11], $proposal->evidenceLaneIds);
        $this->assertSame('guide_edit', $proposal->kind);
    }

    public function test_a_capability_gap_has_no_guide_patch(): void
    {
        $answer = $this->edit();
        $answer['kind'] = 'capability_gap';
        $answer['source_quote'] = $answer['replacement'] = '';
        $answer['capability_gap'] = 'A navigation node needs a mobile menu affordance.';
        $proposal = SiteImprovement::parse($answer, 'A guide.', [11]);
        $this->assertNull($proposal->candidateGuide);
        $this->assertSame('capability_gap', $proposal->kind);
    }

    public function test_heldout_ids_multiple_actions_and_ambiguous_edits_are_refused(): void
    {
        $heldout = $this->edit();
        $heldout['evidence_lane_ids'] = [99];
        $both = $this->edit();
        $both['capability_gap'] = 'Also add an unrelated node.';
        $extra = $this->edit();
        $extra['command'] = 'run something';
        $empty = $this->edit();
        $empty['replacement'] = '';
        foreach ([[$heldout, 'Keep the CTA clear.'], [$both, 'Keep the CTA clear.'], [$extra, 'Keep the CTA clear.'],
            [$empty, 'Keep the CTA clear.'], [$this->edit(), 'Different text.'], [$this->edit(), 'Keep the CTA clear. Keep the CTA clear.']] as [$answer, $guide]) {
            try {
                SiteImprovement::parse($answer, $guide, [11]);
                $this->fail('An invalid or multi-action improvement was accepted.');
            } catch (UnexpectedValueException $error) {
                $this->assertSame('The site improver must propose one evidenced change.', $error->getMessage());
            }
        }
    }

    public function test_improver_mode_has_no_build_tools_and_only_one_step(): void
    {
        $mode = app(ModeRegistry::class)->resolve('site_improver');
        $this->assertSame([], $mode->tools);
        $this->assertSame(1, $mode->maxSteps);
        $this->assertSame(['type' => 'ephemeral'], $mode->providerOptions['cache_control']);
    }

    public function test_host_refuses_lane_ids_outside_the_positive_safe_integer_range(): void
    {
        $safeMaximum = 9_007_199_254_740_991;
        foreach ([0, -1, 11.5, $safeMaximum + 1, PHP_INT_MAX, NAN, INF, '11'] as $id) {
            $answer = $this->edit();
            $answer['evidence_lane_ids'] = [$id];
            try {
                SiteImprovement::parse($answer, 'Keep the CTA clear.', [0, -1, 11, $safeMaximum + 1, PHP_INT_MAX]);
                $this->fail('An invalid evidence lane id was accepted.');
            } catch (UnexpectedValueException $error) {
                $this->assertSame('The site improver must propose one evidenced change.', $error->getMessage());
            }
        }
        $answer = $this->edit();
        $answer['evidence_lane_ids'] = [1, $safeMaximum];
        $proposal = SiteImprovement::parse($answer, 'Keep the CTA clear.', [1, $safeMaximum]);
        $this->assertSame([1, $safeMaximum], $proposal->evidenceLaneIds);
    }
}
