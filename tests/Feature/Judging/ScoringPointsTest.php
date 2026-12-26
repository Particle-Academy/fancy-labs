<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class ScoringPointsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['judging.artifacts_root' => sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4))]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) config('judging.artifacts_root'));
        parent::tearDown();
    }

    public function test_a_reference_point_has_its_gates_items_and_artifact_hashes(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1'));
        $point = (new ScoringPoints(new FakeSiteCollector))->create('saas-landing-kit-v1', $site, ['kind' => 'reference']);

        $this->assertTrue(GateEvaluator::allPass($point['gates']), json_encode(array_filter($point['gates'], fn ($g) => $g['status'] !== 'pass')));
        $this->assertCount(count(KitBriefs::acceptance(KitBriefs::find('saas-landing-kit-v1'))), $point['items']);
        $this->assertSame([1.0], array_values(array_unique(array_column($point['items'], 'p'))));
        $this->assertArrayHasKey('capture//pricing/375', $point['hashes']);
        $this->assertArrayHasKey('gates.json', $point['hashes']);
        $this->assertSame(64, strlen($point['hashes']['html//']));
        $this->assertDatabaseHas('judging_checklists', ['brief_slug' => 'saas-landing-kit-v1']);
    }

    public function test_a_failing_acceptance_result_and_a_missing_one_are_both_fails(): void
    {
        $site = KitReferenceSites::site(KitBriefs::find('saas-landing-kit-v1'));
        $collector = new FakeSiteCollector(function (array &$e): void {
            $e['inspection']['acceptance'][0]['pass'] = false;
            array_pop($e['inspection']['acceptance']);
        });
        $items = array_column((new ScoringPoints($collector))->create('saas-landing-kit-v1', $site, ['kind' => 'reference'])['items'], null, 'id');

        $first = KitBriefs::acceptance(KitBriefs::find('saas-landing-kit-v1'));
        $this->assertSame(0.0, $items[$first[0]['id']]['p']);
        $last = end($first);
        $this->assertSame(0.0, $items[$last['id']]['p']);
        $this->assertTrue($items[$last['id']]['unmeasured']);
    }
}
