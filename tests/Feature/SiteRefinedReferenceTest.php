<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\RefinedReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewerProof;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteRefinedReferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_refinement_uses_native_panels_and_retains_exact_facts_and_one_approved_image(): void
    {
        $before = ReferencePages::premium(true);
        $doc = RefinedReferencePages::premium();
        $this->assertSame($before, ReferencePages::premium(true));
        $this->assertNotSame($before['id'], $doc['id']);
        $this->assertSame([], PageChecks::failures(PageChecks::check($doc)));
        $this->assertSame(['hero'], array_values(array_map(fn ($node) => $node['props']['asset'],
            array_filter($doc['nodes'], fn ($node) => $node['type'] === 'image'))));
        foreach (['f1-marker', 'f2-marker', 'f3-marker'] as $id) {
            $this->assertSame('card', $doc['nodes'][$id]['type']);
        }
        foreach (['title', 'f1-h', 'f1-p', 'f2-h', 'f2-p', 'f3-h', 'f3-p', 'solo-h', 'solo-price',
            'solo-list', 'studio-h', 'studio-price', 'studio-list', 'quote', 'quote-byline', 'cta', 'cta2'] as $id) {
            $this->assertSame($before['nodes'][$id]['props'], $doc['nodes'][$id]['props'], $id);
        }
        $this->assertSame('12,000 freelancers', $doc['nodes']['proof-count']['props']['content']);
        $this->assertSame(1, $doc['nodes']['features-g']['style']['md']['columns']);
        $this->assertSame(3, $doc['nodes']['features-g']['style']['lg']['columns']);
    }

    public function test_every_refined_specimen_is_only_its_declared_mutation_of_the_same_premium(): void
    {
        $premium = RefinedReferencePages::premium();
        $specimens = RefinedReferencePages::specimens();
        $this->assertSame(array_keys(ReferencePages::specimens(true)), array_keys($specimens));
        $expected = $premium;
        $expected['nodes']['hero-visual']['props']['alt'] = '';
        $this->assertSame($expected, $specimens['missing-alt']['doc']);
        $expected = $premium;
        $expected['nodes']['features-h']['props']['level'] = 1;
        $expected['nodes']['f1-h']['props']['level'] = 4;
        $this->assertSame($expected, $specimens['broken-hierarchy']['doc']);
        foreach ($specimens as $entry) {
            $this->assertSame($premium['nodes']['hero-visual']['props']['asset'], $entry['doc']['nodes']['hero-visual']['props']['asset']);
        }
    }

    public function test_v2_queue_is_versioned_and_old_run_inspection_is_unchanged(): void
    {
        Queue::fake();
        Storage::fake('local');
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
        $this->app->instance(SiteModelGateway::class, new CalibratedSiteModelFixture);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                $name = DB::table('lab_lanes')->where('id', $laneId)->value('reference');

                return SiteCaptureFixtures::pages(in_array($name, ['mobile-overflow', 'mobile-overflow-v2'], true), $laneId);
            }
        });
        $old = (new SiteReviewerProof)->queue(refined: false);
        foreach ($old['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $before = (new LabRuns)->find($old['id']);
        $oldProof = (new SiteReviewerProof)->inspect($old['id']);
        $this->assertSame('passed', $oldProof['state']);
        $new = (new SiteReviewerProof)->queue(referenceVersion: 2);
        $this->assertSame(['premium-v2', 'premium-v2', 'premium-v2', 'plain-v2', 'mobile-overflow-v2',
            'low-contrast-v2', 'invented-fact-v2', 'missing-fact-v2', 'broken-hierarchy-v2', 'missing-alt-v2'], array_column($new['lanes'], 'reference'));
        foreach ($new['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $this->assertSame('passed', (new SiteReviewerProof)->inspect($new['id'])['state']);
        $this->assertSame($before, (new LabRuns)->find($old['id']));
        $this->assertSame($oldProof, (new SiteReviewerProof)->inspect($old['id']));
        DB::table('lab_lanes')->where('id', $new['lanes'][0]['id'])->update(['reference' => 'premium']);
        $this->assertSame('failed', (new SiteReviewerProof)->inspect($new['id'])['state'], 'Mixed control versions must not pass');
    }
}
