<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Prism\Browser\Capture\CapturedPage;

/**
 * Capture a lane's DRAFT at one revision, mid-turn: what Charlotte's design
 * critic looks at once cms_finish has passed its gates. The review capture
 * ({@see SitePageCapture}) renders only the frozen, finished page, which does
 * not exist until the builder's turn ends. Same browser, same bounds; never a
 * model tool.
 */
interface SiteDraftCapture
{
    /** @return list<CapturedPage> Full, measured PNGs at 375, 768 and 1280 CSS pixels, of exactly that revision. */
    public function captureDraft(int $laneId, string $revision): array;
}
