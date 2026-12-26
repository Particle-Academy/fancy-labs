<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Closure;

/** Re-check the host context before every admission; always settle a real bill. */
final readonly class GuardedSiteBudget implements SiteBudgetAccount
{
    public function __construct(private SiteCallBudget $budget, private Closure $guard) {}

    public function admit(float $worstCaseUsd): void
    {
        ($this->guard)();
        $this->budget->admit($worstCaseUsd);
    }

    public function record(float $actualUsd, array $usage = []): void
    {
        $this->budget->record($actualUsd, $usage);
    }

    public function snapshot(): array
    {
        return $this->account()->snapshot();
    }

    public function reserveCall(string $callId, float $worstCaseUsd, Closure $onReserved): void
    {
        ($this->guard)();
        $this->account()->reserveCall($callId, $worstCaseUsd, $onReserved);
    }

    public function settleCall(string $callId, float $chargedUsd, array $usage = []): void
    {
        $this->account()->settleCall($callId, $chargedUsd, $usage);
    }

    private function account(): SiteBudgetAccount
    {
        return $this->budget instanceof SiteBudgetAccount ? $this->budget : throw new SiteBudgetRefused('budget_account_unavailable');
    }
}
