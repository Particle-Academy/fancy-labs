<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** Translate the single host price table to the published G-103 vocabulary. */
final class SiteHarnessPricing
{
    public static function forModel(string $model, array $providerOptions = []): array
    {
        if (array_diff(array_keys($providerOptions), ['cache_control', 'inference_geo', 'effort']) !== []
            || (array_key_exists('effort', $providerOptions) && $providerOptions['effort'] !== 'medium')
            || ! in_array($providerOptions['cache_control']['ttl'] ?? '5m', ['5m'], true)) {
            throw new SiteBudgetRefused('model_price_unavailable');
        }
        $configured = config('lab.prices.models.'.$model);
        $price = self::rates($configured);
        foreach (['tool_overhead_tokens' => 'toolOverheadTokens', 'image_token_bound' => 'imageTokenBound'] as $from => $to) {
            if (isset($configured[$from])) {
                if (! is_int($configured[$from]) || $configured[$from] < ($to === 'imageTokenBound' ? 1 : 0)) {
                    throw new SiteBudgetRefused('model_price_unavailable');
                }
                $price[$to] = $configured[$from];
            }
        }
        $geo = $providerOptions['inference_geo'] ?? 'global';
        $multipliers = config('lab.prices.inference_geo');
        $multiplier = is_string($geo) && is_array($multipliers) ? ($multipliers[$geo] ?? null) : null;
        if ((! is_int($multiplier) && ! is_float($multiplier)) || ! is_finite((float) $multiplier) || $multiplier <= 0) {
            throw new SiteBudgetRefused('model_price_unavailable');
        }
        // Prism 0.134.0 does not serialize inference_geo in Anthropic's text
        // (also used by stream) or structured payloads. Until the released
        // provider can enforce the requested geo, reserve and price at the
        // configured maximum (currently US 1.1), even for explicit global.
        foreach ($multipliers as $candidate) {
            if ((! is_int($candidate) && ! is_float($candidate)) || ! is_finite((float) $candidate) || $candidate <= 0) {
                throw new SiteBudgetRefused('model_price_unavailable');
            }
        }
        $price['multiplier'] = (float) max($multipliers);
        $tiers = $configured['tiers'] ?? [];
        if (! is_array($tiers) || ! array_is_list($tiers)) {
            throw new SiteBudgetRefused('model_price_unavailable');
        }
        $previous = -1;
        foreach ($tiers as $tier) {
            $rates = self::rates($tier);
            $above = $tier['above_input_tokens'] ?? null;
            if (! is_int($above) || $above <= $previous) {
                throw new SiteBudgetRefused('model_price_unavailable');
            }
            $price['tiers'][] = ['aboveInputTokens' => $above, ...$rates];
            $previous = $above;
        }

        return ['anthropic' => [$model => $price]];
    }

    /**
     * `prism-harness.pricing`: every lane model's exact price, keyed by
     * provider and model, from the SAME `lab.prices` table the per-run
     * contexts use, so there is one table and nothing to drift. A model whose
     * entry is incomplete is left out, and the harness then refuses it as
     * unpriced rather than guessing (fail closed).
     *
     * @param  iterable<string>  $models
     * @return array<string, array<string, array<string, mixed>>>
     */
    public static function table(iterable $models): array
    {
        $table = [];
        foreach ($models as $model) {
            try {
                $table = array_replace_recursive($table, self::forModel($model));
            } catch (SiteBudgetRefused) {
                continue;
            }
        }

        return $table;
    }

    private static function rates(mixed $configured): array
    {
        $price = [];
        foreach (['input' => 'inputPerMTok', 'output' => 'outputPerMTok', 'cache_write' => 'cacheWritePerMTok', 'cache_read' => 'cacheReadPerMTok'] as $from => $to) {
            $value = is_array($configured) ? ($configured[$from] ?? null) : null;
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0) {
                throw new SiteBudgetRefused('model_price_unavailable');
            }
            $price[$to] = (float) $value;
        }

        return $price;
    }
}
