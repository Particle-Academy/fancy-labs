<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Panel\CostEstimate;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Panel\PanelRefused;
use Tests\TestCase;

final class CostEstimateTest extends TestCase
{
    public function test_worst_case_prices_images_at_their_bound_output_at_max_tokens_and_the_largest_geo(): void
    {
        $judge = JudgeSpec::find('sonnet-5-5');
        // 3,000 chars -> 1,000 tokens; 2 images x 5,000; 286 tool overhead; max_tokens out; geo 1.1.
        $e = CostEstimate::of($judge, 3000, 2);
        $this->assertSame(11286, $e['input_tokens']);
        $this->assertSame($judge->maxTokens, $e['output_tokens']);
        $this->assertEqualsWithDelta((11286 * 2.00 + $judge->maxTokens * 10.00) / 1_000_000 * 1.1, $e['usd'], 0.000001);
    }

    public function test_a_cache_marker_on_the_judge_mode_prices_input_as_cache_writes(): void
    {
        $judge = JudgeSpec::find('sonnet-5-5');
        $plain = CostEstimate::of($judge, 3000, 2)['usd'];
        config(['prism-harness.agent.modes.site_judge.provider_options' => ['cache_control' => ['type' => 'ephemeral'], 'inference_geo' => 'global']]);
        $cached = CostEstimate::of($judge, 3000, 2)['usd'];
        $this->assertEqualsWithDelta((11286 * 2.50 + $judge->maxTokens * 10.00) / 1_000_000 * 1.1, $cached, 0.000001);
        $this->assertGreaterThan($plain, $cached);
    }

    public function test_the_shipped_judge_mode_carries_no_cache_marker(): void
    {
        $this->assertArrayNotHasKey('cache_control', config('prism-harness.agent.modes.site_judge.provider_options'));
    }

    public function test_an_unpriced_model_is_refused_never_free(): void
    {
        config(['judging.judges.x' => ['provider' => 'openai', 'model' => 'gpt-unpriced', 'family' => 'openai', 'max_tokens' => 100]]);
        $this->expectException(PanelRefused::class);
        CostEstimate::of(JudgeSpec::find('x'), 100, 0);
    }
}
