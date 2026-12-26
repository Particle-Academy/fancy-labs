<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Prism\Browser\Capture\CapturedPage;

/** Capture frozen host pages; neither a URL nor browser operations are model tools. */
interface SitePageCapture
{
    /** @return list<CapturedPage> Full, measured PNGs at 375, 768 and 1280 CSS pixels. */
    public function capture(int $laneId): array;
}
