<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Lab\Sites\SiteRsi;
use App\Lab\Spend\StreamTiming;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** One phase transition; model work must never be silently retried. */
final class AdvanceSiteRsiJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public function __construct(public readonly string $sessionId)
    {
        $this->timeout = StreamTiming::jobTimeoutSeconds();
    }

    public function handle(): void
    {
        app(SiteRsi::class)->advance($this->sessionId);
    }

    public function failed(?Throwable $error): void
    {
        app(SiteRsi::class)->halt($this->sessionId, 'rsi_coordinator_failed');
    }
}
