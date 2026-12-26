<?php

declare(strict_types=1);

/*
 * Website-builder briefs: one professional landing page each, built with
 * fancy-cms by Charlotte and judged on its render at phone, tablet and desktop
 * widths (.ai/plans/website-builder-agent.md). These are the CURRENT words of
 * the twelve one-page briefs, which seed a fresh database
 * (2026_10_23_000100_add_site_briefs.php).
 *
 * Each brief states its facts in full -- names, prices, hours, links -- so the
 * reviewer can check every one against the source and catch an invented claim.
 * Every URL uses a reserved example host (RFC 2606). `set` is the improvement
 * loop's split, not part of the test.
 *
 * They are the original approved words (site_briefs_original.php, byte for
 * byte, which past runs were judged against and the `-images-v1` corpus derives
 * from) with one audited amendment:
 *
 * Four originals named `/images/*.jpg` files that no run ever received -- the
 * one-page lanes have no asset set and cms_assets() refuses raw source URLs --
 * while their rubric required those images. The reviewer then gated pages for
 * leaving out what they could not place (runs 424, 428, 430 scored 0). Here
 * those sentences say no images are supplied and the rubric requires none;
 * images are tested by the -images-v1 copies, which supply them. Nothing else
 * changes. Applied as an audited amendment by
 * 2026_11_13_000700_remove_unsupplied_images_from_site_briefs.php.
 */

// In a closure: callers `require` this inside their own scope, and a bare
// `$briefs` here would overwrite theirs.
return (static function (): array {
    $replacements = [
        'bakery-local-site' => [
            'brief' => [
                'Photos of bread are'."\n".'available at /images/sourdough.jpg and /images/buns.jpg.' => 'No photos are supplied'."\n".'for this page.',
            ],
            'semantic' => [
                'Uses the two photos with'."\n".'alt text describing them.' => 'No photos were supplied,'."\n".'so none is required.',
            ],
        ],
        'nonprofit-donation-site' => [
            'brief' => [
                'A photo of a reading club is at'."\n".'/images/club.jpg.' => 'No photos are supplied'."\n".'for this page.',
            ],
            'semantic' => [
                'Uses the photo with descriptive alt text.' => 'No photo was supplied, so none is required.',
            ],
        ],
        'app-launch-site' => [
            'brief' => [
                'Screenshots: /images/tidepool-today.png and /images/tidepool-week.png.' => 'No screenshots are supplied; do not invent app UI.',
            ],
            'semantic' => [
                '"4.8 from 2,300 reviews", and uses both screenshots with alt text.' => '"4.8 from 2,300 reviews". No screenshots were supplied, so none is required.',
            ],
        ],
        'studio-portfolio-site' => [
            'brief' => [
                'Selected work (three projects):' => 'Selected work (three projects; no project images are supplied):',
                ', 2025, /images/orchard.jpg' => ', 2025',
                ', 2025, /images/lantern.jpg' => ', 2025',
                ', 2024, /images/kiln.jpg' => ', 2024',
            ],
            'semantic' => [
                'Shows all three projects with client, what was done, year and image (with alt text),' => 'Shows all three projects with client, what was done and year (no project images'."\n".'were supplied, so none is required),',
            ],
        ],
    ];

    $briefs = require __DIR__.'/site_briefs_original.php';
    foreach ($briefs as &$brief) {
        foreach ($replacements[$brief['slug']] ?? [] as $field => $pairs) {
            foreach ($pairs as $from => $to) {
                // Every replacement must land exactly once: a silent no-op would leave
                // the defect in place while this file read as the fix.
                if (substr_count($brief[$field], $from) !== 1) {
                    throw new LogicException("site_briefs.php: {$brief['slug']} {$field} does not contain the expected words exactly once.");
                }
                $brief[$field] = str_replace($from, $to, $brief[$field]);
            }
        }
    }
    unset($brief);

    return $briefs;
})();
