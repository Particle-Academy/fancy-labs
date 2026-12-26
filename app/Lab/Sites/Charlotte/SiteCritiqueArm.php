<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use Illuminate\Support\Facades\DB;

/**
 * Which A/B arm a Charlotte lane's revision runs in: the critic's items WITH
 * the capture each concerns (`screenshot`), or the items as text only
 * (`text_only`). Charlotte's `charlotte.critique.revision_includes_screenshot`.
 *
 * `lab.sites.critique_revision_screenshot` (FLABS_CRITIQUE_REVISION_SCREENSHOT):
 * `on`, `off`, or `alternate` (by the lane's position in its run: first on,
 * second off, ...), so one run can carry both arms. Unset: Charlotte's own
 * default. The arm a lane ACTUALLY ran in is read back from its
 * `critique.result` event, never from this.
 */
final class SiteCritiqueArm
{
    public static function forLane(int $laneId): ?bool
    {
        return match (config('lab.sites.critique_revision_screenshot')) {
            'on', true => true,
            'off', false => false,
            // Positions start at 1: lane 1 with screenshots, lane 2 text only, ...
            'alternate' => ((int) DB::table('lab_lanes')->where('id', $laneId)->value('position')) % 2 === 1,
            default => null,
        };
    }
}
