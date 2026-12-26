<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteRsiDecision;
use App\Lab\Sites\SiteRsiSample;
use App\Lab\Sites\SiteVerdict;
use Tests\TestCase;

final class SiteRsiDecisionTest extends TestCase
{
    private function samples(int $dev = 85, int $heldout = 85, float $cost = 0.1): array
    {
        $samples = [];
        for ($id = 1; $id <= 12; $id++) {
            $split = $id <= 9 ? 'dev' : 'heldout';
            $score = $split === 'dev' ? $dev : $heldout;
            $samples[] = new SiteRsiSample($id, 'digest-'.$id, $split, 'claude-sonnet-5-5', 'claude-sonnet-5-5',
                SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), $score), [], [], 'Fixture only.'), $cost);
        }

        return $samples;
    }

    public function test_development_must_improve_or_hold_while_build_cost_falls(): void
    {
        $baseline = $this->samples();
        $this->assertTrue(SiteRsiDecision::compare($baseline, $this->samples(dev: 90))->accepted);
        $this->assertTrue(SiteRsiDecision::compare($baseline, $this->samples(cost: 0.08))->accepted);
        $same = SiteRsiDecision::compare($baseline, $this->samples());
        $this->assertFalse($same->accepted);
        $this->assertContains('dev_did_not_improve', $same->reasons);
    }

    public function test_a_heldout_regression_or_new_gate_forces_revert(): void
    {
        $baseline = $this->samples();
        $regressed = SiteRsiDecision::compare($baseline, $this->samples(dev: 95, heldout: 84));
        $this->assertFalse($regressed->accepted);
        $this->assertContains('heldout_regressed', $regressed->reasons);
        $candidate = $this->samples(dev: 95);
        $s = $candidate[0];
        $candidate[0] = new SiteRsiSample($s->testId, $s->digest, $s->split, $s->buildModel, $s->reviewModel,
            SiteVerdict::judged(array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 95), ['invented_fact'], [], 'Fixture gate.'), 0.1);
        $gated = SiteRsiDecision::compare($baseline, $candidate);
        $this->assertFalse($gated->accepted);
        $this->assertContains('new_gate', $gated->reasons);
    }

    public function test_unjudged_or_changed_datasets_cannot_be_accepted_as_improvements(): void
    {
        $baseline = $this->samples();
        $candidate = $this->samples(dev: 90);
        $s = $candidate[0];
        $candidate[0] = new SiteRsiSample($s->testId, $s->digest, $s->split, $s->buildModel, $s->reviewModel,
            SiteVerdict::notJudged('No capture.'), 0.1);
        $this->assertContains('not_judged', SiteRsiDecision::compare($baseline, $candidate)->reasons);
        $this->assertContains('dataset_changed', SiteRsiDecision::compare($baseline, array_slice($this->samples(), 0, 11))->reasons);
    }

    public function test_completion_requires_three_stable_passes_of_the_same_guide(): void
    {
        $hash = str_repeat('a', 64);
        $stack = str_repeat('c', 64);
        $passes = array_map(fn (int $score): array => ['guide_hash' => $hash, 'stack_hash' => $stack, 'samples' => $this->samples($score, $score)], [88, 90, 92]);
        $this->assertTrue(SiteRsiDecision::stable($passes));
        $this->assertFalse(SiteRsiDecision::stable(array_slice($passes, 0, 2)));
        $passes[2]['guide_hash'] = str_repeat('b', 64);
        $this->assertFalse(SiteRsiDecision::stable($passes));
        $passes[2] = ['guide_hash' => $hash, 'stack_hash' => $stack, 'samples' => $this->samples(99, 99)];
        $this->assertFalse(SiteRsiDecision::stable($passes));
    }

    public function test_changed_models_and_unpriced_builds_cannot_win_by_cost(): void
    {
        $baseline = $this->samples();
        $candidate = $this->samples(dev: 90);
        $s = $candidate[0];
        $candidate[0] = new SiteRsiSample($s->testId, $s->digest, $s->split, 'claude-haiku-5-5', $s->reviewModel, $s->verdict, 0.01);
        $this->assertContains('provenance_changed', SiteRsiDecision::compare($baseline, $candidate)->reasons);
        $candidate[0] = new SiteRsiSample($s->testId, $s->digest, $s->split, $s->buildModel, $s->reviewModel, $s->verdict, null);
        $this->assertContains('unpriced', SiteRsiDecision::compare($baseline, $candidate)->reasons);
        foreach ([INF, 1e20] as $invalidCost) {
            $candidate[0] = new SiteRsiSample($s->testId, $s->digest, $s->split, $s->buildModel, $s->reviewModel, $s->verdict, $invalidCost);
            $this->assertContains('unpriced', SiteRsiDecision::compare($baseline, $candidate)->reasons);
        }
    }

    public function test_stability_requires_the_same_briefs_and_stack_and_no_weak_dimension(): void
    {
        $hash = str_repeat('a', 64);
        $stack = str_repeat('c', 64);
        $passes = array_fill(0, 3, ['guide_hash' => $hash, 'stack_hash' => $stack, 'samples' => $this->samples(90, 90)]);
        $s = $passes[2]['samples'][0];
        $passes[2]['samples'][0] = new SiteRsiSample($s->testId, 'changed', $s->split, $s->buildModel, $s->reviewModel, $s->verdict, $s->buildCost);
        $this->assertFalse(SiteRsiDecision::stable($passes));
        $passes[2]['samples'] = $this->samples(90, 90);
        $passes[2]['stack_hash'] = str_repeat('d', 64);
        $this->assertFalse(SiteRsiDecision::stable($passes));
        $passes[2]['stack_hash'] = $stack;
        $scores = array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90);
        $scores['accessibility'] = 69;
        $passes[2]['samples'][0] = new SiteRsiSample($s->testId, $s->digest, $s->split, $s->buildModel, $s->reviewModel,
            SiteVerdict::judged($scores, [], [], 'A weak dimension.'), 0.1);
        $this->assertFalse(SiteRsiDecision::stable($passes));
    }
}
