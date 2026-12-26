<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Closure;

/** Durable SDK-call identity; the tentative callback shares the admission transaction. */
interface SiteBudgetAccount extends SiteCallBudget
{
    public function snapshot(): array;

    public function reserveCall(string $callId, float $worstCaseUsd, Closure $onReserved): void;

    public function settleCall(string $callId, float $chargedUsd, array $usage = []): void;
}
