<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** One model call at a time; the harness supplies priced worst-case and actual USD. */
interface SiteCallBudget
{
    public function admit(float $worstCaseUsd): void;

    /** Unknown usage is not a zero-cost settlement: leave the admission pending. */
    public function record(float $actualUsd, array $usage = []): void;
}
