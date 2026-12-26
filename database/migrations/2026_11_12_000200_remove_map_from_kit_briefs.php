<?php

declare(strict_types=1);

use App\Lab\KitSite\KitBriefs;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Database\Migrations\Migration;

/*
| Owner's ruling, 2026-11-12: Leaflet is being replaced by the kit's own map
| engine (designed separately). Until it exists, the Map island leaves the four
| kit briefs that used it -- bakery, conference, restaurant, fitness -- and
| nothing else in them changes (database/data/site_kit_briefs.php).
|
| Each is an AUDITED amendment (LabTests::amend, lab_test_amendments), then
| approved, with the lab acting as the owner. Idempotent: a brief whose words
| already match the data file is left alone, so a fresh database (seeded with the
| new words) amends nothing.
*/
return new class extends Migration
{
    private const SLUGS = ['bakery-local-kit-v1', 'conference-event-kit-v1', 'restaurant-menu-kit-v1', 'fitness-studio-kit-v1'];

    private const REASON = 'Map island removed (owner, 2026-11-12): finding K16 superseded, Leaflet is being replaced by the kit\'s own map engine, which does not exist yet. Nothing else in the brief changed.';

    public function up(): void
    {
        $tests = new LabTests;

        foreach (self::SLUGS as $slug) {
            $current = $tests->findBySlug($slug);
            if ($current === null) {
                continue;
            }

            $b = KitBriefs::find($slug);
            $spec = new TestSpec(lab: TestSpec::LAB_SITES, title: $b['title'], brief: $b['brief'], structural: $b['structural'], semantic: $b['semantic'], kind: 'site');
            if ($current['digest'] === $spec->digest() && $current['brief'] === $b['brief']) {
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
