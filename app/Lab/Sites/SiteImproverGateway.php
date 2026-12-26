<?php

declare(strict_types=1);

namespace App\Lab\Sites;

interface SiteImproverGateway
{
    /** Development evidence only. The caller validates the returned one-change proposal. */
    public function propose(string $guide, array $catalogue, array $development, string $model, SiteCallBudget $budget): array;
}
