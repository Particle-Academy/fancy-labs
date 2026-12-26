<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * What a model call cost, in USD, from the tokens the provider REPORTED.
 *
 * Priced from `config('lab.prices')` -- sourced and dated, never remembered. The
 * four parts are disjoint for Anthropic as Prism maps them: `prompt_tokens` is the
 * UNCACHED input, and cache writes and reads are reported beside it, so adding
 * them double-counts nothing. Thinking tokens are a breakdown OF the output
 * tokens (the Usage class says so), so they are not added again.
 *
 * A model's long-context `tiers` apply when the call's whole input passes the
 * tier's threshold. Site calls are priced by the harness, not here.
 *
 * A model with no price is `null` -- "unpriced", never zero. A ledger that reads an
 * unknown model as free under-reports exactly the runs nobody planned for.
 */
final class TokenCost
{
    /** @param array<string, mixed> $usage a Prism Usage->toArray() */
    public static function of(string $model, array $usage): ?float
    {
        $price = config('lab.prices.models.'.$model);
        if (! is_array($price)) {
            return null;
        }

        // A long-context tier prices the WHOLE call once its input (uncached,
        // cache writes and cache reads together) passes the tier's threshold:
        // Haiku 5.5 above 100K input tokens. The highest tier passed applies.
        $input = (int) ($usage['prompt_tokens'] ?? 0) + (int) ($usage['cache_write_input_tokens'] ?? 0) + (int) ($usage['cache_read_input_tokens'] ?? 0);
        foreach ((array) ($price['tiers'] ?? []) as $tier) {
            if (is_array($tier) && $input > (int) ($tier['above_input_tokens'] ?? PHP_INT_MAX)) {
                $price = array_replace($price, array_intersect_key($tier, array_flip(['input', 'output', 'cache_write', 'cache_read'])));
            }
        }

        $cost = ((int) ($usage['prompt_tokens'] ?? 0)) * (float) $price['input']
            + ((int) ($usage['completion_tokens'] ?? 0)) * (float) $price['output']
            + ((int) ($usage['cache_write_input_tokens'] ?? 0)) * (float) $price['cache_write']
            + ((int) ($usage['cache_read_input_tokens'] ?? 0)) * (float) $price['cache_read'];

        return round($cost / 1_000_000, 6);
    }
}
