<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LaneCatalog;
use App\Lab\Lanes\TestLanes;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The website-builder briefs are approved, runnable tests in a `sites` lab.
 *
 * A brief that lands as a draft, without a slug or without a lane is one nobody
 * can run, and it reads as missing coverage only to someone who goes looking.
 * The held-out split is checked here too: an improvement loop that can read its
 * held-out briefs is tuning on them, and the held-out score stops meaning
 * anything without any error.
 */
final class SiteBriefsTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_site_brief_is_an_approved_runnable_sites_test(): void
    {
        $briefs = require database_path('data/site_briefs.php');
        $this->assertCount(12, $briefs);

        foreach ($briefs as $b) {
            $test = (new LabTests)->findBySlug($b['slug']);

            $this->assertNotNull($test, $b['slug']);
            $this->assertSame(TestSpec::LAB_SITES, $test['lab']);
            $this->assertSame('page', $test['kind']);
            $this->assertSame('approved', $test['status']);
            $this->assertSame($b['brief'], $test['brief']);

            $lanes = (new TestLanes)->forTest($test['id']);
            $this->assertNotSame([], $lanes, "{$b['slug']} has no lane");
            $this->assertSame('php', $lanes[0]['runtime'], "{$b['slug']}: a page is held by the PHP reducer");
        }
    }

    public function test_nine_dev_briefs_and_three_held_out(): void
    {
        $briefs = require database_path('data/site_briefs.php');
        $counts = array_count_values(array_column($briefs, 'set'));
        ksort($counts);

        $this->assertSame(['dev' => 9, 'heldout' => 3], $counts);
    }

    public function test_every_url_in_a_brief_uses_a_reserved_example_host(): void
    {
        foreach (require database_path('data/site_briefs.php') as $b) {
            preg_match_all('~https?://([a-z0-9.-]+)~i', $b['brief'].' '.$b['semantic'], $m);

            foreach ($m[1] as $host) {
                $this->assertMatchesRegularExpression(
                    '~(^|\.)example\.(com|org|net)$~',
                    $host,
                    "{$b['slug']} names {$host}, which is not an RFC 2606 reserved host",
                );
            }
        }
    }

    public function test_a_sites_lane_is_php_only_and_offers_page_controls(): void
    {
        $test = ['lab' => TestSpec::LAB_SITES];

        $this->assertSame([], LaneCatalog::errors(['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-haiku-5-5'], $test));
        $this->assertNotSame([], LaneCatalog::errors(['runtime' => 'node', 'builder' => 'model', 'model' => 'claude-haiku-5-5'], $test));
        $this->assertSame([], LaneCatalog::errors(['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium'], $test));
        $this->assertSame([], LaneCatalog::errors(['runtime' => 'php', 'builder' => 'reference', 'reference' => 'plain'], $test));
    }

    public function test_a_sites_spec_must_name_the_page_kind(): void
    {
        $spec = fn (?string $kind) => new TestSpec(lab: TestSpec::LAB_SITES, title: 't', brief: 'b', structural: 's', semantic: 'm', kind: $kind);

        $this->assertSame([], $spec('page')->errors());
        $this->assertNotSame([], $spec('workbook')->errors());
        $this->assertNotSame([], $spec(null)->errors());
    }
}
