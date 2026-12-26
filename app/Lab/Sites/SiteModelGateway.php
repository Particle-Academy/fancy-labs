<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\RunLog;
use App\Lab\Tests\LabTest;

/** Published harness integration point; test fakes must also admit and record calls. */
interface SiteModelGateway
{
    /** @return array<string,mixed> Builder usage, separate from reviewer usage. */
    public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array;

    public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict;
}
