<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

/**
 * A worst-case price for a planned judge call, from the lab's sourced price
 * table (config lab.prices), BEFORE it is made. Input tokens are bounded from
 * the rendered prompt (1 token per 3 characters, conservative for English and
 * HTML), each image at the model's configured image bound, plus tool overhead;
 * output at the judge's max_tokens; times the largest inference-geography
 * multiplier, as SiteHarnessPricing reserves. A model with no price cannot be
 * estimated and is refused: unpriced is never free.
 */
final class CostEstimate
{
    /** @return array{input_tokens:int, output_tokens:int, usd:float} */
    public static function call(JudgeCall $call): array
    {
        return self::of($call->judge, mb_strlen($call->system) + mb_strlen($call->prompt), count($call->images));
    }

    /** @return array{input_tokens:int, output_tokens:int, usd:float} */
    public static function of(JudgeSpec $judge, int $chars, int $images): array
    {
        $price = config('lab.prices.models.'.$judge->model);
        if ($judge->provider !== 'anthropic' || ! is_array($price) || ! isset($price['input'], $price['output'])) {
            throw new PanelRefused("Refused: judge {$judge->id} ({$judge->provider}/{$judge->model}) has no price in lab.prices; unpriced is never free.");
        }
        $input = (int) ceil($chars / 3) + $images * (int) ($price['image_token_bound'] ?? 5000) + (int) ($price['tool_overhead_tokens'] ?? 0);
        $rate = $price;
        foreach ($price['tiers'] ?? [] as $tier) {
            if ($input > (int) $tier['above_input_tokens']) {
                $rate = $tier;
            }
        }
        $geo = max(array_map('floatval', (array) config('lab.prices.inference_geo', ['global' => 1.0])));
        // A cache marker in the judge mode bills input as cache WRITES: price the
        // worst case at the higher of the two rates, never the cheaper one.
        $inputRate = (float) $rate['input'];
        if (isset(config('prism-harness.agent.modes.site_judge.provider_options', [])['cache_control'])) {
            $inputRate = max($inputRate, (float) ($rate['cache_write'] ?? $inputRate));
        }
        $usd = ($input * $inputRate + $judge->maxTokens * (float) $rate['output']) / 1_000_000 * $geo;

        return ['input_tokens' => $input, 'output_tokens' => $judge->maxTokens, 'usd' => round($usd, 6)];
    }
}
