<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Docs\TokenCost;
use Tests\TestCase;

/**
 * The cost ledger's arithmetic (document-builder plan 1.8). The owner's hard
 * ceiling is $1 per document on sonnet, so this number gates releases; every
 * expectation below is worked by hand from config('lab.prices').
 */
final class TokenCostTest extends TestCase
{
    public function test_each_token_class_is_priced_at_its_own_rate(): void
    {
        // sonnet-5.5: $2 in, $10 out, $2.50 cache write, $0.10 cache read per million
        // (cache read is 0.05x input on the 5.5 line, not the older 0.1x).
        $usage = [
            'prompt_tokens' => 100_000,          // $0.20
            'completion_tokens' => 20_000,       // $0.20
            'cache_write_input_tokens' => 40_000, // $0.10
            'cache_read_input_tokens' => 500_000, // $0.05
            'thought_tokens' => 15_000,          // part OF completion -- not added again
        ];

        $this->assertSame(0.55, TokenCost::of('claude-sonnet-5-5', $usage));
    }

    public function test_haiku_5_5_is_an_order_of_magnitude_cheaper(): void
    {
        $usage = ['prompt_tokens' => 100_000, 'completion_tokens' => 20_000];

        // $0.10 and $0.50 per million: 0.01 + 0.01.
        $this->assertSame(0.02, TokenCost::of('claude-haiku-5-5', $usage));
    }

    public function test_missing_cache_fields_count_as_zero(): void
    {
        $this->assertSame(0.0, TokenCost::of('claude-sonnet-5-5', ['prompt_tokens' => 0, 'completion_tokens' => 0]));
    }

    public function test_an_unpriced_model_is_null_never_free(): void
    {
        $this->assertNull(TokenCost::of('some-unlisted-model', ['prompt_tokens' => 1_000_000]));
    }

    public function test_every_price_carries_its_source(): void
    {
        $this->assertStringContainsString('pricing', (string) config('lab.prices.source'));
        $rates = ['input', 'output', 'cache_write', 'cache_read'];
        $bounds = ['tool_overhead_tokens', 'image_token_bound'];
        $allowed = [...$rates, ...$bounds, 'tiers'];
        foreach (config('lab.prices.models') as $model => $price) {
            $this->assertIsArray($price, $model);
            $this->assertSame([], array_values(array_diff($rates, array_keys($price))), $model.' missing rates');
            $this->assertSame([], array_values(array_diff(array_keys($price), $allowed)), $model.' unknown price keys');
            foreach ($rates as $key) {
                $rate = $price[$key];
                $this->assertTrue((is_int($rate) || is_float($rate)) && is_finite((float) $rate) && $rate >= 0, $model.'.'.$key.' must be a finite non-negative number');
            }
            foreach ($bounds as $key) {
                if (array_key_exists($key, $price)) {
                    $this->assertIsInt($price[$key], $model.'.'.$key);
                    $this->assertGreaterThan(0, $price[$key], $model.'.'.$key);
                }
            }
            if (array_key_exists('tiers', $price)) {
                $this->assertIsArray($price['tiers'], $model.'.tiers');
                $this->assertTrue(array_is_list($price['tiers']), $model.'.tiers must be a list');
            }
        }
    }
}
