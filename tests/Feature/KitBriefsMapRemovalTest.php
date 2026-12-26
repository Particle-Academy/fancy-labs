<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Tests\LabTests;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Owner's ruling, 2026-11-12: Leaflet is being replaced by the kit's own map
 * engine, so until it exists the Map island leaves the four briefs that used it
 * (bakery, conference, restaurant, fitness), as an audited amendment. Nothing
 * else in those briefs changes.
 */
final class KitBriefsMapRemovalTest extends TestCase
{
    use RefreshDatabase;

    private const SLUGS = ['bakery-local-kit-v1', 'conference-event-kit-v1', 'restaurant-menu-kit-v1', 'fitness-studio-kit-v1'];

    public function test_no_kit_brief_asks_for_or_carries_a_map(): void
    {
        foreach (KitBriefs::all() as $brief) {
            // The word, not `sitemap.xml` (docs-site asks for one).
            $this->assertDoesNotMatchRegularExpression('/\bmaps?\b/i', $brief['brief'], $brief['slug']);
            foreach (KitBriefs::acceptance($brief) as $item) {
                $this->assertNotSame('kit:Map', $item['island'] ?? null, $brief['slug']);
            }
            foreach (KitReferenceSites::site($brief)['pages'] as $page) {
                $this->assertNotContains('kit:Map', KitReferenceSites::islands($page['doc']), $brief['slug']);
            }
        }
    }

    public function test_the_migration_amends_a_brief_still_holding_the_old_words_and_approves_it(): void
    {
        $tests = new LabTests;
        $old = $tests->findBySlug('bakery-local-kit-v1');
        // The live lab's state before the ruling: the old words, approved.
        DB::table('lab_tests')->where('id', $old['id'])->update(['brief' => 'Old words: must use a map.']);
        $digestBefore = $tests->find($old['id'])['digest'];

        $migration = require database_path('migrations/2026_11_12_000200_remove_map_from_kit_briefs.php');
        $migration->up();

        $new = $tests->findBySlug('bakery-local-kit-v1');
        $this->assertNotSame($old['id'], $new['id']);
        $this->assertSame('approved', $new['status']);
        $this->assertSame(KitBriefs::find('bakery-local-kit-v1')['brief'], $new['brief']);
        $this->assertSame('superseded', $tests->find($old['id'])['status']);
        $this->assertContains($new['id'], (new Benchmarks)->find('charlotte-full-kit')['tests']);

        $audit = DB::table('lab_test_amendments')->where('from_test_id', $old['id'])->first();
        $this->assertSame($digestBefore, $audit->from_digest);
        $this->assertStringContainsString('K16', $audit->reason);
        $this->assertStringContainsString('own map engine', $audit->reason);

        // Idempotent: run again, nothing more is amended.
        $migration->up();
        $this->assertSame(1, DB::table('lab_test_amendments')->count());
    }

    public function test_briefs_already_holding_the_new_words_are_left_alone(): void
    {
        $migration = require database_path('migrations/2026_11_12_000200_remove_map_from_kit_briefs.php');
        $migration->up();

        $this->assertSame(0, DB::table('lab_test_amendments')->count());
        foreach (self::SLUGS as $slug) {
            $this->assertSame('approved', (new LabTests)->findBySlug($slug)['status']);
        }
    }
}
