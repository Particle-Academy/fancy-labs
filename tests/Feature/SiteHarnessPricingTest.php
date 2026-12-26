<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessPricing;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\Exceptions\RunNotPermitted;
use Prism\Harness\Subagents\CallBudget;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Tool;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\Usage;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteHarnessPricingTest extends TestCase
{
    public function test_the_approved_medium_effort_preserves_all_prices_and_bounds(): void
    {
        $this->assertSame(SiteHarnessPricing::forModel('claude-sonnet-5'),
            SiteHarnessPricing::forModel('claude-sonnet-5', ['effort' => 'medium']));
        $this->expectException(SiteBudgetRefused::class);
        SiteHarnessPricing::forModel('claude-sonnet-5', ['effort' => 'unsupported']);
    }

    public static function publishedBounds(): array
    {
        return [
            'sonnet55' => ['claude-sonnet-5-5', 286, 5000],
            'sonnet5' => ['claude-sonnet-5', 474, 5000],
            'haiku55' => ['claude-haiku-5-5', 406, 5000],
            'haiku45' => ['claude-haiku-4-5-20251001', 588, 1600],
            'opus55' => ['claude-opus-5-5', 286, 5000],
            'opus5' => ['claude-opus-5', 406, 5000],
        ];
    }

    #[DataProvider('publishedBounds')]
    public function test_model_bounds_cover_the_published_tool_choice_maximum_and_vision_tier(string $model, int $toolBound, int $imageBound): void
    {
        $mapped = SiteHarnessPricing::forModel($model)['anthropic'][$model];
        $this->assertSame($toolBound, $mapped['toolOverheadTokens'] ?? null);
        $this->assertSame($imageBound, $mapped['imageTokenBound'] ?? null);
    }

    public function test_every_priced_site_model_can_bound_three_images_and_tools(): void
    {
        $images = array_map(static fn ($page) => $page->image, SiteCaptureFixtures::pages());
        foreach (array_keys(config('lab.prices.models')) as $model) {
            $request = Prism::text()->using('anthropic', $model)
                ->withMessages([new UserMessage('Review the three widths.', $images)])
                ->withTools([(new Tool)->as('fixture')->for('A bounded fixture tool.')])->toRequest();
            $mapped = SiteHarnessPricing::forModel($model)['anthropic'][$model];
            $bound = $this->price($model)->inputTokenBound($request);
            $this->assertGreaterThan(0, $mapped['toolOverheadTokens'] ?? 0, $model);
            $this->assertGreaterThan(0, $mapped['imageTokenBound'] ?? 0, $model);
            $this->assertGreaterThanOrEqual(3 * $mapped['imageTokenBound'] + $mapped['toolOverheadTokens'], $bound, $model);
        }
    }

    public function test_missing_image_or_tool_bounds_still_refuse_capped_input(): void
    {
        $images = array_map(static fn ($page) => $page->image, SiteCaptureFixtures::pages());
        $request = Prism::text()->using('anthropic', 'claude-sonnet-5-5')
            ->withMessages([new UserMessage('Review the three widths.', $images)])
            ->withTools([(new Tool)->as('fixture')->for('A bounded fixture tool.')])->toRequest();
        $original = config('lab.prices.models.claude-sonnet-5-5');
        foreach (['image_token_bound', 'tool_overhead_tokens'] as $missing) {
            config(['lab.prices.models.claude-sonnet-5-5' => array_diff_key($original, [$missing => true])]);
            try {
                $this->price('claude-sonnet-5-5')->inputTokenBound($request);
                $this->fail('Missing '.$missing.' was accepted.');
            } catch (RunNotPermitted $error) {
                $this->assertSame('budget_input_unbounded', $error->code());
            }
        }
    }

    private function price(string $model, array $options = []): CallBudget
    {
        $context = RunContext::root('pricing-fixture', new RunBudget(4, maxCostUsd: 10, maxOutputTokensPerCall: 100),
            pricing: SiteHarnessPricing::forModel($model, $options));

        return CallBudget::forRun($context, 'anthropic', $model, []);
    }

    public function test_mapping_uses_the_one_configured_table_including_cache_buckets(): void
    {
        config(['lab.prices.models.claude-sonnet-5-5.input' => 3.0]);
        $price = $this->price('claude-sonnet-5-5');
        $usage = new Usage(promptTokens: 1000000, completionTokens: 1000000, cacheWriteInputTokens: 1000000, cacheReadInputTokens: 1000000);
        $this->assertEqualsWithDelta(17.16, $price->costOf($usage), 0.00000001);
        $mapped = SiteHarnessPricing::forModel('claude-sonnet-5-5')['anthropic']['claude-sonnet-5-5'];
        $this->assertSame(286, $mapped['toolOverheadTokens']);
        $this->assertSame(5000, $mapped['imageTokenBound']);
    }

    public function test_haiku_long_context_uses_published_tiers_for_actual_and_admission(): void
    {
        $price = $this->price('claude-haiku-5-5');
        $this->assertEqualsWithDelta(0.011, $price->costOf(new Usage(promptTokens: 100000, completionTokens: 0)), 0.00000001);
        $this->assertEqualsWithDelta(0.05500055, $price->costOf(new Usage(promptTokens: 100001, completionTokens: 0)), 0.00000001);
        $request = Prism::text()->using('anthropic', 'claude-haiku-5-5')->withPrompt(str_repeat('a', 100001))->toRequest();
        $this->assertGreaterThan(100000, $price->inputTokenBound($request));
        $this->assertGreaterThan(0.05, $price->worstCase($request));
    }

    public function test_us_geo_maps_its_configured_multiplier_but_never_reprices_upstream_cost(): void
    {
        $price = $this->price('claude-sonnet-5-5', ['inference_geo' => 'us']);
        $this->assertEqualsWithDelta(2.2, $price->costOf(new Usage(promptTokens: 1000000, completionTokens: 0)), 0.00000001);
        $this->assertSame(0.123, $price->costOf(new Usage(promptTokens: 1000000, completionTokens: 0, cost: 0.123)));
    }

    public function test_missing_rate_is_refused_instead_of_invented(): void
    {
        config(['lab.prices.models.claude-sonnet-5-5.cache_read' => null]);
        $this->expectException(SiteBudgetRefused::class);
        SiteHarnessPricing::forModel('claude-sonnet-5-5');
    }

    public function test_unpriced_cache_ttl_and_unknown_geo_are_refused(): void
    {
        foreach ([['cache_control' => ['ttl' => '1h']], ['inference_geo' => 'unknown']] as $options) {
            try {
                SiteHarnessPricing::forModel('claude-sonnet-5-5', $options);
                $this->fail('Unpriced provider option accepted.');
            } catch (SiteBudgetRefused $error) {
                $this->assertSame('model_price_unavailable', $error->code());
            }
        }
    }
}
