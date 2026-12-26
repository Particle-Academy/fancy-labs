<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteLabRunner;
use Prism\Browser\Capture\CapturedPage;

/**
 * The page as the design critic saw it, BEFORE its revision: the document at
 * the critiqued ready revision and the full-page, measured captures the
 * renderer took of it. {@see SiteLabRunner} judges it with the
 * same reviewer as the finished page, so the lab can count revisions that
 * made a page worse.
 *
 * Held in memory, bound `scoped`: Charlotte's turn runs on the sync queue
 * inside the lane's own job (config/charlotte.php), so the renderer and the
 * runner share one process and one job. Reusing the critic's own captures
 * means the before page is judged on exactly what was critiqued, and costs no
 * second render.
 */
final class SiteCritiqueBaseline
{
    /** @var array<int, array{revision: string, doc: array, pages: list<CapturedPage>}> */
    private array $held = [];

    /** @param list<CapturedPage> $pages */
    public function hold(int $laneId, string $revision, array $doc, array $pages): void
    {
        // The FIRST critique of a turn is the baseline: with max_revisions above
        // 1 a later one would be a page the critic had already changed.
        $this->held[$laneId] ??= ['revision' => $revision, 'doc' => $doc, 'pages' => $pages];
    }

    /** @return array{revision: string, doc: array, pages: list<CapturedPage>}|null */
    public function take(int $laneId): ?array
    {
        $held = $this->held[$laneId] ?? null;
        unset($this->held[$laneId]);

        return $held;
    }
}
