<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Lab\RunLog;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\RefinedReferencePages;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Simulated rubric answers by specimen label, NEVER visual-quality proof. */
final class CalibratedSiteModelFixture implements SiteModelGateway
{
    public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance = '', ?RunLog $log = null): array
    {
        throw new LogicException('Reviewer calibration must not invoke a builder.');
    }

    public function review(int $laneId, LabTest $test, SiteReviewEvidence $evidence, string $model, SiteCallBudget $budget): SiteVerdict
    {
        $budget->admit(0.2);
        $reference = DB::table('lab_lanes')->where('id', $laneId)->value('reference');
        $version = str_ends_with($reference, '-v3') ? 3 : (str_ends_with($reference, '-v2') ? 2 : 1);
        $reference = $version > 1 ? substr($reference, 0, -3) : $reference;
        $scores = array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90);
        $gates = [];
        $specimens = match ($version) {
            3 => ImageReferencePagesV3::specimens(),
            2 => RefinedReferencePages::specimens(),
            default => ReferencePages::specimens($test->slug === ReferencePages::IMAGE_BRIEF),
        };
        if ($reference === 'plain') {
            $scores['visual_design'] = 55;
        } elseif (isset($specimens[$reference])) {
            $specimen = $specimens[$reference];
            $scores[$specimen['low']] = 60;
            $gates = $specimen['gate'] === null ? [] : [$specimen['gate']];
        }
        $budget->record(0.01, ['completion_tokens' => 100]);

        return SiteVerdict::judged($scores, $gates, [], 'Simulated response for a proof-command contract test.');
    }
}
