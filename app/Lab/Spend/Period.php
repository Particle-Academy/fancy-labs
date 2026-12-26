<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A budget's period: one_off (from the moment it was created, for good), daily
 * or monthly (calendar day / month in the app's timezone). The key names the
 * period an alert fired in, so it fires once per period and again in the next.
 */
final class Period
{
    public const ALL = ['one_off', 'daily', 'monthly'];

    public static function assert(string $period): string
    {
        if (! in_array($period, self::ALL, true)) {
            throw new InvalidArgumentException("A period is one of: one_off, daily, monthly (not \"{$period}\").");
        }

        return $period;
    }

    /** When the current period began; a one-off began when its budget was made. */
    public static function start(string $period, DateTimeInterface|string|null $createdAt = null, ?CarbonImmutable $now = null): ?CarbonImmutable
    {
        $now ??= CarbonImmutable::now();

        return match (self::assert($period)) {
            'daily' => $now->startOfDay(),
            'monthly' => $now->startOfMonth(),
            'one_off' => $createdAt === null ? null : CarbonImmutable::parse($createdAt),
        };
    }

    public static function key(string $period, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();

        return match (self::assert($period)) {
            'daily' => $now->format('Y-m-d'),
            'monthly' => $now->format('Y-m'),
            'one_off' => 'all',
        };
    }

    public static function label(string $period): string
    {
        return match ($period) {
            'daily' => 'today',
            'monthly' => 'this month',
            default => 'in total',
        };
    }
}
