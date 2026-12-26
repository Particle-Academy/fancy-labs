<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteImproverGateway;

/** A stipulated proposal for lifecycle tests; no provider or real design judgment. */
final class FakeSiteImprover implements SiteImproverGateway
{
    public array $received = [];

    public int $calls = 0;

    public bool $gap = false;

    public function propose(string $guide, array $catalogue, array $development, string $model, SiteCallBudget $budget): array
    {
        $budget->admit(0.1);
        $this->calls++;
        $this->received = $development;
        $budget->record(0.01, ['completion_tokens' => 100]);

        return ['kind' => $this->gap ? 'capability_gap' : 'guide_edit', 'evidence_lane_ids' => [$development[0]['lane_id']],
            'rationale' => 'A stipulated development defect needs this one change.',
            'source_quote' => $this->gap ? '' : 'Good on a phone first.',
            'replacement' => $this->gap ? '' : 'Good on a phone first. Keep the primary CTA in the initial viewport.',
            'capability_gap' => $this->gap ? 'A navigation node needs a mobile menu affordance.' : ''];
    }
}
