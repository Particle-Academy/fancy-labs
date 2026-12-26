<?php

declare(strict_types=1);

/*
| The `pixel` benchmark (App\Lab\Pixel): the Fancy verification badge and its
| beacon embedded on a host page in a real browser through the candidate
| fancy-pixel, with a collector standing in for the ingestion host, and the
| candidate fancy-heuristics' HeuristicsPixelDetector asked about what the
| browser showed. The structural text is what App\Lab\Pixel\PixelChecks checks,
| step by step; keep the two in step.
*/

$structural = <<<'TXT'
The Fancy badge is embedded on a host page in a real browser through the candidate @particle-academy/fancy-pixel, loaded as a consumer loads it (its global build from a <script> tag, configured by data-* attributes and the fancyPixelQ queue), with a collector standing in for the ingestion host; then the candidate particle-academy/fancy-heuristics, installed as a consumer installs it, is asked whether it recognises the badge.
- The run records the fancy-pixel version it loaded, the bundle the browser was served is byte-for-byte the one installed, and the fancy-heuristics version and commit are recorded.
- The script-tag embed mounts exactly one pixel: badge style, floating mode, an open shadow root, a non-zero box inside the viewport, and no page error.
- The badge's wordmark reads exactly "Powered by Fancy", and its name part reads exactly "Fancy".
- The link's accessible name is exactly "Powered by Fancy" in the embed and in each of the three styles.
- Each of the three styles the docs page demos (badge, mark, beacon) renders in its own placed slot with a non-zero box and its own markers: the badge with its glyph and text, the mark with its glyph and no text, the beacon with its dot and pulse ring and no text, each linking to https://ui.particle.academy.
- fancy-pixel:shown fires exactly once for each of the five pixels, with its style, mode and site key.
- The liveness beacon is POSTed as JSON to the collector's /pixel for the embed: a mount beacon not yet visible, then one confirmed visible, each carrying exactly siteKey, style, mode, visible, path and ts.
- With consent granted, the bundled collector sends schema-2 batches for the site to /collect, with a ui.view and a ui.activate naming the button the visitor clicked.
- With no consent given, the liveness beacon still arrives, and nothing at all reaches /collect, though the visitor clicked and left the page.
- A pixel with no endpoint (the three style demos) sends nothing.
- HeuristicsPixelDetector accepts "Powered by Fancy" and the wordmark exactly as the browser rendered it.
- HeuristicsPixelDetector still accepts the legacy "Powered by Fancy UI".
- HeuristicsPixelDetector rejects another Fancy brand ("Powered by Fancy Feast"), a longer word ("Fancypants"), a hyphenated name and plain text, and accepts the embed page's own HTML.
TXT;

$semantic = 'A scripted embed in a headless browser: no semantic verdict applies. The structural checks are the whole judgement.';

return [
    [
        'slug' => 'pixel-badge-v1',
        'title' => 'fancy-pixel: embed the badge and beacon on a host page, check the wordmark, every style and the events, and verify it with fancy-heuristics',
        'brief' => 'A consumer adds the Fancy verification badge to their site with fancy-pixel\'s one-line <script> embed, pointed at their fancy-heuristics ingestion host, with analytics consent granted. Another page leaves consent out. A third shows the three styles the docs page demos (badge, mark, beacon), placed and badge-only. A visitor views each page and clicks a button. Check the badge says exactly "Powered by Fancy" visibly and to assistive technology, every style renders, the shown event fires once per pixel, the liveness beacon and the analytics batches reach the collector only when they should, and fancy-heuristics\' detector recognises the badge under the current and the legacy wordmark without mistaking other Fancy brands for it.',
        'structural' => $structural,
        'semantic' => $semantic,
    ],
];
