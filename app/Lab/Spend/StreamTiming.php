<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use App\Lab\Sites\SiteBudgetRefused;
use Prism\Prism\Streaming\StreamDeadline;

/** One transport bound, shared by admission, workers, locks and queue visibility. */
final class StreamTiming
{
    public const DEFAULT_STREAM_SECONDS = 800;

    public const DEFAULT_REQUEST_SECONDS = 300;

    private const SETTLEMENT_MARGIN_SECONDS = 99;

    public static function reservationTtlSeconds(): int
    {
        return self::bound(requireFinite: true);
    }

    public static function jobTimeoutSeconds(): int
    {
        // Free references still run when SDK deadlines are explicitly disabled.
        // Paid admission below refuses an unbounded transfer instead of guessing.
        return self::bound(requireFinite: false);
    }

    public static function retryAfterSeconds(): int
    {
        return self::jobTimeoutSeconds() + 1;
    }

    public static function staleAfterSeconds(float $hours): int
    {
        return max((int) ceil($hours * 3600), self::retryAfterSeconds());
    }

    private static function bound(bool $requireFinite): int
    {
        // prism-harness config can load before prism config. The fallback is
        // read only while that key is absent, not over a cached configuration.
        $raw = config('prism.stream_deadline', env('PRISM_STREAM_DEADLINE', self::DEFAULT_STREAM_SECONDS));
        $seconds = StreamDeadline::secondsFrom([StreamDeadline::OPTION => $raw]);
        if ($seconds === null) {
            if ($requireFinite) {
                throw new SiteBudgetRefused('finite_stream_deadline_required', 'Paid calls need a finite PRISM_STREAM_DEADLINE so their reservation cannot expire during an unbounded stream.');
            }
            $seconds = self::DEFAULT_STREAM_SECONDS;
        }
        $request = config('prism.request_timeout', (int) env('PRISM_REQUEST_TIMEOUT', self::DEFAULT_REQUEST_SECONDS));
        if ((! is_int($request) && ! is_float($request)) || ! is_finite((float) $request) || $request <= 0) {
            if ($requireFinite) {
                throw new SiteBudgetRefused('finite_request_timeout_required', 'Paid calls need a positive finite PRISM_REQUEST_TIMEOUT so their reservation covers the request.');
            }
            $request = self::DEFAULT_REQUEST_SECONDS;
        }

        // A non-stream call shares the reservation table. Very short stream
        // limits cannot make its longer request timeout unsafe.
        return (int) ceil(max(2 * $seconds + 1, $request)) + self::SETTLEMENT_MARGIN_SECONDS;
    }
}
