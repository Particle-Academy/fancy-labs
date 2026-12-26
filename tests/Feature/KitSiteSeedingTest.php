<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Certify\Benchmarks;
use App\Lab\KitSite\KitBriefs;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The `-kit-v1` briefs land as approved, runnable `site` tests with ONLY the
 * zero-paid reference lane (Phase 1 runs no model), bundled as the
 * `charlotte-full-kit` benchmark. The one-page briefs are left exactly as they
 * were: their SiteRsi identity must not move.
 */
final class KitSiteSeedingTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_kit_brief_is_an_approved_site_test_with_only_the_reference_lane(): void
    {
        $store = new LabTests;

        foreach (KitBriefs::all() as $b) {
            $test = $store->findBySlug($b['slug']);

            $this->assertNotNull($test, $b['slug']);
            $this->assertSame(TestSpec::LAB_SITES, $test['lab']);
            $this->assertSame('site', $test['kind']);
            $this->assertSame('approved', $test['status']);
            $this->assertSame($b['brief'], $test['brief']);

            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertCount(1, $lanes, "{$b['slug']}: one lane, and no paid one");
            $this->assertSame(['php', 'reference', null, 'kit-v1'], [$lanes[0]['runtime'], $lanes[0]['builder'], $lanes[0]['model'], $lanes[0]['reference']]);
        }
    }

    public function test_the_full_kit_benchmark_bundles_every_kit_brief_and_nothing_else(): void
    {
        $benchmark = (new Benchmarks)->find('charlotte-full-kit');
        $this->assertNotNull($benchmark);

        $slugs = [];
        foreach ($benchmark['tests'] as $id) {
            $slugs[] = (new LabTests)->find($id)['slug'];
        }
        sort($slugs);
        $expected = array_column(KitBriefs::all(), 'slug');
        sort($expected);

        $this->assertSame($expected, $slugs);
        // Coverage is derived from what the runs loaded, never declared.
        $this->assertSame([], $benchmark['packages']);
    }

    public function test_the_one_page_briefs_and_their_benchmark_are_untouched(): void
    {
        foreach (require database_path('data/site_briefs.php') as $b) {
            $this->assertSame('page', (new LabTests)->findBySlug($b['slug'])['kind']);
        }

        $website = (new Benchmarks)->find('charlotte-website');
        foreach ($website['tests'] as $id) {
            $this->assertSame('page', (new LabTests)->find($id)['kind'], 'charlotte-website did not gain kit tests');
        }
    }
}
