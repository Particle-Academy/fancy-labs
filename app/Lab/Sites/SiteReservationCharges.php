<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\DB;

/** Read settled reservation charges without presenting them as measured usage. */
final class SiteReservationCharges
{
    public static function forSession(string $session, ?string $subject = null): array
    {
        $totals = ['provider_error_usd' => 0.0, 'unknown_usage_usd' => 0.0, 'reading_stopped_usd' => 0.0];
        $rows = DB::table('spend_ledger')->where('session', $session)
            ->when($subject !== null, static fn ($query) => $query->where('subject', $subject))
            ->select(['cost_usd', 'usage'])->cursor();
        foreach ($rows as $row) {
            $usage = json_decode((string) $row->usage, true);
            if (! is_array($usage) || ($usage['usage_known'] ?? null) !== false
                || ! in_array($usage['settlement'] ?? null, ['reserved_maximum', 'zero_usage_reserved_maximum', 'expired_reserved_maximum', 'interrupted_stream_reserved_maximum'], true)) {
                continue;
            }
            $key = match ($usage['outcome'] ?? null) {
                'failed' => 'provider_error_usd',
                'abandoned' => 'reading_stopped_usd',
                default => 'unknown_usage_usd',
            };
            $totals[$key] += (float) $row->cost_usd;
        }

        return array_map(static fn (float $usd): float => round($usd, 6), $totals);
    }
}
