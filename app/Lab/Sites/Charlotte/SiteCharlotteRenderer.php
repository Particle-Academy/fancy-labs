<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteDraftCapture;
use App\Lab\Sites\SiteSessions;
use Charlotte\Critique\PageRenderer;
use Charlotte\Sessions\SessionRecord;
use Prism\Browser\Capture\CapturedPage;

/**
 * The lab's site capture as Charlotte's {@see PageRenderer}: with it bound,
 * every Charlotte lane runs render, critique, revise. The lane comes from the
 * host scope (never the session's text), and the capture is of the draft at
 * exactly the ready revision Charlotte asks for.
 *
 * The critic gets each width as VIEWPORT SECTIONS at native resolution
 * ({@see ViewportSections}), never one full-page strip; at most
 * `charlotte.critique.max_captures_per_width` per width, from the top. The
 * full-page captures themselves are kept ({@see SiteCritiqueBaseline}) so the
 * page as it was BEFORE the revision can be judged too.
 */
final readonly class SiteCharlotteRenderer implements PageRenderer
{
    public function __construct(private SiteCharlotteScope $scope, private SiteDraftCapture $capture, private SiteCritiqueBaseline $baseline) {}

    public function render(SessionRecord $session, string $page, string $revision, array $widths): array
    {
        $lane = $this->scope->page($session->tenant, $page);
        $pages = $this->capture->captureDraft($lane, $revision);
        $this->baseline->hold($lane, $revision, (new SiteSessions)->draftSnapshot($lane, $revision)['doc'], $pages);
        $max = max(1, (int) config('charlotte.critique.max_captures_per_width', 6));
        $shots = [];
        $sections = [];
        foreach ($pages as $captured) {
            if (! in_array($captured->width, $widths, true)) {
                continue;
            }
            array_push($shots, ...ViewportSections::split($captured, $max));
            $sections[$captured->width] = ['kept' => min($max, ViewportSections::count($captured)), 'of' => ViewportSections::count($captured)];
        }
        $this->scope->log()?->append('site.critique_capture', [
            'revision' => $revision, 'widths' => array_map(static fn (CapturedPage $p): int => $p->width, $pages), 'sections' => $sections,
        ]);

        return $shots;
    }
}
