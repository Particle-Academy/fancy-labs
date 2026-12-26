<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Sites\Fonts\SiteCaptureFonts;
use App\Lab\Sites\Fonts\SiteFontBindings;
use Illuminate\Support\Facades\URL;
use Prism\Browser\Capture\CaptureRequest;
use Prism\Browser\Capture\PageCapture;

/** The published SDK validates origins, bounds, PNGs and measured facts. */
final readonly class BrowserPageCapture implements SiteDraftCapture, SitePageCapture
{
    public function __construct(private SiteSessions $sessions, private PageCapture $browser) {}

    public function capture(int $laneId): array
    {
        return $this->captureAt($laneId, $this->sessions->reviewSnapshot($laneId), []);
    }

    /** The draft at `$revision`; the render route refuses (404) once the draft has moved past it. */
    public function captureDraft(int $laneId, string $revision): array
    {
        return $this->captureAt($laneId, $this->sessions->draftSnapshot($laneId, $revision), ['revision' => $revision]);
    }

    private function captureAt(int $laneId, array $snapshot, array $query): array
    {
        $fonts = app(SiteFontBindings::class)->resolve($laneId, $snapshot['revision'], $snapshot['doc'], true);
        $path = URL::temporarySignedRoute('sites.render', now()->addMinutes(15), ['laneId' => $laneId, ...$query], absolute: false);
        // The queue has no request host. Use the operator's URL, never a model URL.
        $url = rtrim((string) config('app.url'), '/').$path;

        $pages = $this->browser->capture($url, new CaptureRequest(
            [375, 768, 1280], fullPage: true, clip: false,
            waitForReadyAttribute: true, measure: true, requireImages: true, requireFonts: $fonts['required'],
        ));
        $set = (new SiteAssets)->forLane($laneId);
        foreach ($pages as $page) {
            SiteCaptureFonts::evidence($fonts, $page);
            SiteCaptureImages::verifiedEvidence($snapshot['doc'], $set, $page, $url);
        }

        return $pages;
    }
}
