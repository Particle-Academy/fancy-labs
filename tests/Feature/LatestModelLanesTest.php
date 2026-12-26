<?php

declare(strict_types=1);

use App\Lab\Lanes\LaneCatalog;
use App\Lab\Sites\SiteHarnessPricing;
use App\Lab\Sites\SiteSpendBudget;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 * Owner, 2026-11-13 (q_6497d32b): every model a builder lane tests is that
 * model's latest version. The lanes next to php:claude-sonnet-5 are Sonnet 5.5,
 * Opus 5.5 and Haiku 5.5; the reviewer stays Sonnet 5.5.
 *
 * Prices are Anthropic's published list prices, USD per million tokens, read
 * from https://platform.claude.com/docs/en/about-claude/pricing on 2026-11-13.
 * A lane runs only on an exact price: a guessed one is a budget that lies.
 *
 * Claude Fable 5.2 is a lane too. Its token prices are published ($8 in, $40
 * out, $10 5m cache write, $0.20 cache read); the pricing page's tool-use
 * table has no Fable row, so its 286 tool tokens are PROVISIONAL, Opus 5.5's
 * figure, by the owner's ruling (q_b389c15e-8276-42bb-af37-e5a0575da661).
 * Replace it once Anthropic publishes Fable's figure.
 */

uses(TestCase::class, RefreshDatabase::class);

const LATEST_PUBLISHED = [
    // model => [input, output, 5m cache write, cache read, tool overhead (auto/none; any/tool where published)]
    'claude-sonnet-5-5' => [2.00, 10.00, 2.50, 0.10, 286],
    'claude-opus-5-5' => [4.00, 20.00, 5.00, 0.20, 286],
    'claude-haiku-5-5' => [0.10, 0.50, 0.125, 0.01, 406],
    // Token prices published; the 286 tool tokens are PROVISIONAL (owner ruling
    // q_b389c15e-8276-42bb-af37-e5a0575da661: Opus 5.5's figure until Anthropic publishes Fable's).
    'claude-fable-5-2' => [8.00, 40.00, 10.00, 0.20, 286],
];

it('offers a builder lane for each latest model', function (string $model): void {
    expect(LaneCatalog::MODELS)->toHaveKey($model)
        ->and(LaneCatalog::errors(['runtime' => 'php', 'builder' => 'model', 'model' => $model], ['lab' => 'sites']))->toBe([]);
})->with(array_keys(LATEST_PUBLISHED));

it('prices each latest model exactly as published', function (string $model): void {
    [$input, $output, $write, $read, $tools] = LATEST_PUBLISHED[$model];
    $price = config('lab.prices.models.'.$model);

    expect($price['input'])->toBe($input)
        ->and($price['output'])->toBe($output)
        ->and($price['cache_write'])->toBe($write)
        ->and($price['cache_read'])->toBe($read)
        ->and($price['tool_overhead_tokens'])->toBe($tools);
})->with(array_keys(LATEST_PUBLISHED));

it('prices Haiku 5.5 above 100,000 prompt tokens at the published long-prompt rates', function (): void {
    expect(config('lab.prices.models.claude-haiku-5-5.tiers'))->toBe([
        ['above_input_tokens' => 100000, 'input' => 0.50, 'output' => 2.50, 'cache_write' => 0.625, 'cache_read' => 0.05],
    ]);
});

it('gives prism-harness an exact price keyed by provider and model, from the one lab table', function (string $model): void {
    expect(config('prism-harness.pricing.anthropic.'.$model))->toBe(SiteHarnessPricing::forModel($model)['anthropic'][$model]);
})->with(array_keys(LATEST_PUBLISHED));

it('can admit a page build on every latest model, under the default per-page limit', function (string $model, float $cap): void {
    $snapshot = (new SiteSpendBudget('latest-'.$model, 'lane-1', $model))->snapshot();

    expect($snapshot['page_cap'])->toBe($cap);
})->with([
    ['claude-sonnet-5-5', 1.00],
    ['claude-opus-5-5', 1.00],
    ['claude-haiku-5-5', 0.25],
    ['claude-fable-5-2', 1.00],
]);

it('keeps the reviewer on Sonnet 5.5', function (): void {
    expect(config('lab.site_reviewer_model'))->toBe('claude-sonnet-5-5');
});

it('labels Claude Fable 5.2 as a lane and keeps its tool-use bound marked provisional in the price table', function (): void {
    expect(LaneCatalog::MODELS['claude-fable-5-2'] ?? null)->toBe('Fable 5.2')
        ->and((string) file_get_contents(config_path('lab.php')))->toContain('q_b389c15e-8276-42bb-af37-e5a0575da661');
});
