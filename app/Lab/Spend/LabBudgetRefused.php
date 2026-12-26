<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use RuntimeException;

/** A paid call refused BEFORE it ran, because it would take a lab budget past its cap. */
final class LabBudgetRefused extends RuntimeException
{
    public function __construct(public readonly int $budgetId, public readonly string $budgetName, public readonly float $spentUsd, public readonly float $pendingUsd, public readonly float $estimateUsd, public readonly float $capUsd)
    {
        parent::__construct(sprintf(
            'Budget "%s" refused the call: $%.4f spent and $%.4f reserved of $%.2f; a call estimated at up to $%.4f would exceed it. Nothing was called.',
            $budgetName, $spentUsd, $pendingUsd, $capUsd, $estimateUsd,
        ));
    }
}
