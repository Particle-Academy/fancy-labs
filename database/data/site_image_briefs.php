<?php

declare(strict_types=1);

// A new, explicitly versioned corpus. The original approved words/slugs remain
// in site_briefs_original.php and in their existing rows; past runs keep their digest.
// Derived from the ORIGINAL words, never the current site_briefs.php: four of
// those were amended (2026_11_13_000700), and this corpus must not move with them.
$briefs = require __DIR__.'/site_briefs_original.php';
foreach ($briefs as &$brief) {
    $brief['source_slug'] = $brief['slug'];
    $brief['slug'] .= '-images-v1';
    $brief['brief'] = str_replace([
        'Photos of bread are'."\n".'available at /images/sourdough.jpg and /images/buns.jpg.',
        'A photo of a reading club is at'."\n".'/images/club.jpg.',
        'Screenshots: /images/tidepool-today.png and /images/tidepool-week.png.',
        '/images/orchard.jpg', '/images/lantern.jpg', '/images/kiln.jpg',
    ], [
        'Supplied synthetic illustrations show sourdough and cardamom buns, not photographs of the actual bakery.',
        'A supplied synthetic illustration shows an empty reading space, not actual children or club premises.',
        'Supplied synthetic illustrations show household chores and blank phones; they are not screenshots. Do not invent app UI.',
        'synthetic concept study, not an actual client deliverable',
        'synthetic concept study, not an actual client deliverable',
        'synthetic concept study, not an actual client deliverable',
    ], $brief['brief']);
    $brief['semantic'] = str_replace([
        'Uses the two photos with'."\n".'alt text describing them.',
        'Uses the photo with descriptive alt text.',
        'uses both screenshots with alt text.',
        'year and image (with alt text)',
    ], [
        'Uses the supplied sourdough and bun illustrations with descriptive alt text.',
        'Uses the supplied reading illustration with descriptive alt text.',
        'uses the supplied synthetic illustrations with descriptive alt text, without claiming they are screenshots.',
        'year and an explicitly illustrative concept study (with alt text)',
    ], $brief['semantic']);
    $brief['brief'] .= "\n\nImage version: images-v1. Up to four supplied images are available through cms_assets(). "
        .'Use only its approved handles. Every image is a synthetic illustration, not evidence of actual people, premises, results or product interfaces. '
        .'Do not turn incidental objects, finishes or accessories into product claims. '
        .'Choose relevant images and supply descriptive alt text; no external image URLs.';
    $brief['semantic'] .= "\nSupplied images are synthetic illustrations, not documentary proof; no invented claims in captions or alt text.";
    if ($brief['source_slug'] === 'studio-portfolio-site') {
        $brief['brief'] .= ' The supplied images are unbranded concept studies, not real client work.';
    }
    if ($brief['source_slug'] === 'waitlist-site') {
        $brief['brief'] .= ' The tablet imagery is a generic concept only; do not assert an actual product design, finish or included accessory.';
    }
}
unset($brief);

return $briefs;
