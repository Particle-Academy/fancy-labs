<?php

declare(strict_types=1);

use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;

/*
| Four one-page briefs (bakery, nonprofit, app-launch, studio-portfolio) named
| `/images/*` files that no run was given: the one-page lanes have no asset set,
| and cms_assets() refuses raw source URLs. Their rubric still required the
| images, so the reviewer gated pages for leaving them out -- runs 424, 428 and
| 430 (tests 28, 32, 34) scored 0. A defect in the instrument, not the builder.
|
| The lab already supplies images through the `-images-v1` copies. These
| originals are amended so the rubric requires only what was supplied: nothing.
| The current words are database/data/site_briefs.php; site_briefs_original.php
| keeps the original words that past runs and the images-v1 corpus derive from.
|
| Each is an AUDITED amendment (LabTests::amend, lab_test_amendments), then
| approved, with the lab acting as the owner, as for the Map removal. Idempotent:
| a brief already holding the amended words is left alone, so a fresh database
| (seeded with the current words) amends nothing.
*/
return new class extends Migration
{
    private const SLUGS = ['bakery-local-site', 'nonprofit-donation-site', 'app-launch-site', 'studio-portfolio-site'];

    private const REASON = 'Unsupplied images removed: the brief named /images/* files but the one-page lanes have no asset set, '
        .'while the rubric required them, so the reviewer gated pages for images they could not place (runs 424, 428, 430 scored 0). '
        .'Images are tested by the -images-v1 copies, which supply them through cms_assets(). The rubric now requires only supplied images; '
        .'nothing else in the brief changed.';

    public function up(): void
    {
        $tests = new LabTests;
        $amended = array_column(require database_path('data/site_briefs.php'), null, 'slug');

        foreach (self::SLUGS as $slug) {
            $current = $tests->findBySlug($slug);
            if ($current === null) {
                continue;
            }

            $b = $amended[$slug];
            $spec = new TestSpec(lab: TestSpec::LAB_SITES, title: $b['title'], brief: $b['brief'], structural: $b['structural'], semantic: $b['semantic'], kind: 'page');
            if ($current['digest'] === $spec->digest() && $current['brief'] === $b['brief'] && $current['semantic'] === $b['semantic']) {
                continue;
            }

            $new = $tests->amend((int) $current['id'], $spec, self::REASON);
            $tests->requestApproval((int) $new['id']);
            $tests->approve((int) $new['id']);
        }
    }

    public function down(): void
    {
        // The superseded revisions keep the old words; an amendment is not undone silently.
    }
};
