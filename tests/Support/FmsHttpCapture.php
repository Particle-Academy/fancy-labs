<?php

declare(strict_types=1);

namespace Tests\Support;

/** Hand-written consumer observations for checker tests, never a native receipt. */
final class FmsHttpCapture
{
    public static function response(int $status, array $body): array
    {
        return ['status' => $status, 'type' => 'application/json', 'body' => json_encode($body, JSON_THROW_ON_ERROR)];
    }

    public static function quota(string $subject, int $remaining, bool $consume): array
    {
        return self::response(200, ['subject' => $subject, 'remaining' => $remaining, 'can_access' => true, 'is_entitled' => true, 'can_consume' => $consume]);
    }

    public static function good(): array
    {
        return ['schema' => 'flabs.fms-http.v1', 'complete' => true, 'driver_exit' => 0, 'errors' => [],
            'host_boots' => ['status' => 200, 'health_page' => true], 'fixture_visible' => true,
            'versions' => ['name' => 'particle-academy/laravel-fms', 'installed' => true, 'version' => '0.12.0'],
            'live' => [
                'allowed' => self::response(200, ['subject' => 'one', 'reports' => ['example-report']]),
                'denied' => self::response(403, ['message' => 'You do not have access to the required feature(s): reports', 'features' => ['reports']]),
                'quota' => [self::quota('one', 3, true), self::quota('one', 2, true), self::quota('one', 1, true), self::quota('one', 0, false)],
                'consumed' => [self::response(200, ['subject' => 'one', 'used' => 1]), self::response(200, ['subject' => 'one', 'used' => 2]), self::response(200, ['subject' => 'one', 'used' => 3])],
                'exhausted' => self::response(403, ['subject' => 'one', 'remaining' => 0, 'can_access' => true, 'is_entitled' => true, 'can_consume' => false]),
                'other_before' => self::quota('two', 3, true), 'other_consumed' => self::response(200, ['subject' => 'two', 'used' => 1]),
                'other_after' => self::quota('two', 2, true), 'first_after_other' => self::quota('one', 0, false),
                'usage' => self::response(200, ['one' => 3, 'two' => 1]),
            ],
            'execution' => ['methods' => ['canAccess', 'isEntitled', 'canConsume', 'remaining', 'handle'], 'records' => 24],
        ];
    }
}
