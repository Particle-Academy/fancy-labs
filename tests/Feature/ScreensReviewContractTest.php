<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Screens\ScreensChecks;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class ScreensReviewContractTest extends TestCase
{
    public static function observed(): array
    {
        $driver = ScreensBenchmarkTest::observed();
        $driver['observations'] += [
            'screen_schema' => ['text' => 'Welcome visitor', 'prop' => 'kept', 'title' => 'schema hint'],
            'released_store' => ['ids' => ['alpha', 'beta', 'document'], 'keys' => ['alpha.user'], 'beta_values' => []],
            'hook_value' => 'Grace',
            'presence_cleared' => ['alpha' => false, 'beta' => false, 'color' => ''],
            'uncontrolled' => ['active' => 'beta'],
            'close_activation' => ['before' => ['beta', 'alpha'], 'after' => ['beta', 'alpha'], 'selected' => 'alpha'],
            'main_commonjs' => ['text' => 'Server screen', 'screen_count' => 1, 'errors' => []],
            'fancy_adapter_esm' => ['text' => 'Adapter content', 'active' => true, 'errors' => []],
            'fancy_adapter_commonjs' => ['text' => 'Adapter content', 'active' => true, 'errors' => []],
        ];
        $driver['observations']['stability'] = ['settled' => true, 'before' => 10, 'after' => 10, 'observed_ms' => 750];

        return $driver;
    }

    public function test_every_review_contract_is_an_independent_required_check(): void
    {
        $judged = ScreensChecks::evaluate(self::observed());
        self::assertSame([], $judged['failures']);
        self::assertCount(26, $judged['steps']);
    }

    public static function broken(): array
    {
        return [
            'schema ignored' => ['screen_schema', [], 'screen-schema'],
            'schema props dropped' => ['screen_schema', ['text' => 'Welcome visitor', 'prop' => null, 'title' => null], 'screen-schema'],
            'store not released' => ['released_store', ['ids' => ['alpha', 'beta', 'document'], 'keys' => ['alpha.user', 'beta.user'], 'beta_values' => ['user' => ['name' => 'Bob']]], 'store-release'],
            'public hook stale' => ['hook_value', 'Ada', 'live-store-values'],
            'presence not cleared' => ['presence_cleared', ['alpha' => true, 'beta' => false, 'color' => '#123456'], 'presence-clear'],
            'uncontrolled click ignored' => ['uncontrolled', ['active' => 'alpha'], 'uncontrolled-switcher'],
            'close also selects' => ['close_activation', ['before' => ['beta', 'alpha'], 'after' => ['beta', 'alpha', 'beta'], 'selected' => 'beta'], 'close-without-activation'],
            'periodic idle render' => ['stability', ['settled' => true, 'before' => 10, 'after' => 17, 'observed_ms' => 750], 'settles'],
            'short quiet gap only' => ['stability', ['settled' => true, 'before' => 10, 'after' => 10, 'observed_ms' => 40], 'settles'],
            'commonjs absent' => ['main_commonjs', ['errors' => ['Cannot load CommonJS']], 'main-commonjs'],
            'esm adapter broken' => ['fancy_adapter_esm', ['errors' => ['Cannot load adapter']], 'fancy-adapter-esm'],
            'commonjs adapter broken' => ['fancy_adapter_commonjs', ['errors' => ['Cannot load adapter']], 'fancy-adapter-commonjs'],
        ];
    }

    #[DataProvider('broken')]
    public function test_each_planted_missing_or_broken_contract_refuses(string $key, mixed $value, string $check): void
    {
        $driver = self::observed();
        $driver['observations'][$key] = $value;
        self::assertContains($check, array_column(ScreensChecks::evaluate($driver)['failures'], 'check'));
    }
}
