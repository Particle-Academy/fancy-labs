<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ImageReferencePagesV3;
use App\Lab\Sites\PageChecks;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\RefinedReferencePages;
use App\Lab\Sites\SiteAssets;
use App\Lab\Sites\SiteBriefImages;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteReviewerProof;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\CalibratedSiteModelFixture;
use Tests\Support\IsolatedSiteStorage;
use Tests\Support\SiteCaptureFixtures;
use Tests\Support\SiteFontFixtures;
use Tests\TestCase;

final class SiteImageReferenceV3Test extends TestCase
{
    use RefreshDatabase;

    public function test_v3_declares_real_bundled_body_and_imported_serif_quote_faces(): void
    {
        $doc = ImageReferencePagesV3::premium();
        $this->assertSame(['family' => 'Inter', 'source' => 'bundled', 'weights' => [400, 600, 700], 'styles' => ['normal']], $doc['theme']['font']['body']);
        $this->assertSame(['family' => 'Source Serif 4', 'source' => 'google', 'weights' => [400], 'styles' => ['normal']], $doc['theme']['font']['quote']);
        $this->assertSame('var(--cms-font-quote)', $doc['nodes']['quote']['style']['base']['fontFamily']);
        $this->assertSame(400, $doc['nodes']['quote']['style']['base']['fontWeight']);
        $this->assertSame(['value' => 42, 'unit' => 'px'], $doc['nodes']['title']['style']['lg']['fontSize']);
        $this->assertSame('Georgia, serif', RefinedReferencePages::premium()['nodes']['quote']['style']['base']['fontFamily']);
    }

    public function test_font_and_cta_alignment_changes_preserve_other_v3_bytes_and_both_earlier_factories(): void
    {
        $doc = ImageReferencePagesV3::premium();
        $doc['theme']['font']['body'] = 'Inter, system-ui, sans-serif';
        unset($doc['theme']['font']['quote']);
        $doc['nodes']['quote']['style']['base']['fontFamily'] = 'Georgia, serif';
        unset($doc['nodes']['ctas']['style']['md']['align']);
        $this->assertSame('a35ba58ab1ec78258f498b8e886845ed39c396d68402436261edff70bb9c8553', hash('sha256', PageJson::encodeDocument($doc)));
        $plain = ImageReferencePagesV3::plain();
        $plain['theme']['font']['body'] = 'Inter, system-ui, sans-serif';
        // Re-pinned 2026-11-13 (was 475de893...): plain-v3 fixed for link_spacing and
        // responsive_layout after run 573, layout only (ReferenceStructuralChecksTest).
        $this->assertSame('77036a946116ac4fe0411dfb15e8a1106cb23c112cc7648bdfc725969505221a', hash('sha256', PageJson::encodeDocument($plain)));
        $this->assertSame('d5583017714464ca43a2b7715185b8fb5a94442f5a9deb08da80bf90909f1349', hash('sha256', PageJson::encodeDocument(ReferencePages::premium(true))));
        $this->assertSame('fb87247231fb97dfb542ec75efa99899be1755caf3a12d69e504b4d9e40de101', hash('sha256', PageJson::encodeDocument(RefinedReferencePages::premium())));
    }

    public function test_v3_uses_all_approved_handles_exact_facts_and_no_implied_chart_data(): void
    {
        $old = RefinedReferencePages::premium();
        $doc = ImageReferencePagesV3::premium();
        $this->assertSame($old, RefinedReferencePages::premium());
        $this->assertNotSame($old['id'], $doc['id']);
        $this->assertSame([], PageChecks::failures(PageChecks::check($doc)));
        $images = array_filter($doc['nodes'], fn ($node) => $node['type'] === 'image');
        $this->assertSame(['hero', 'invoice', 'receipt', 'tax'], array_values(array_column(array_column($images, 'props'), 'asset')));
        $this->assertArrayNotHasKey('tax-chart', $doc['nodes']);
        foreach (['title', 'f1-h', 'f1-p', 'f2-h', 'f2-p', 'f3-h', 'f3-p', 'solo-price', 'solo-list',
            'studio-price', 'studio-list', 'quote', 'quote-byline', 'cta'] as $id) {
            $this->assertSame($old['nodes'][$id]['props'], $doc['nodes'][$id]['props'], $id);
        }
        $this->assertSame('12,000 freelancers', $doc['nodes']['proof-count']['props']['content']);
        $this->assertSame('Start your free trial with Solo', $doc['nodes']['solo-cta']['props']['label']);
        $this->assertSame('Start your free trial with Studio', $doc['nodes']['studio-cta']['props']['label']);
        foreach (['footer-features' => '#features', 'footer-pricing' => '#pricing'] as $id => $href) {
            $this->assertSame($href, $doc['nodes'][$id]['props']['href']);
        }
    }

    public function test_v3_specimens_remain_single_mutations_of_the_same_premium(): void
    {
        $doc = ImageReferencePagesV3::premium();
        $specimens = ImageReferencePagesV3::specimens();
        $this->assertSame(array_keys(ReferencePages::specimens(true)), array_keys($specimens));
        $expected = $doc;
        $expected['nodes']['hero-visual']['props']['alt'] = '';
        $this->assertSame($expected, $specimens['missing-alt']['doc']);
        $expected = $doc;
        $expected['nodes']['features-h']['props']['level'] = 1;
        $expected['nodes']['f1-h']['props']['level'] = 4;
        $this->assertSame($expected, $specimens['broken-hierarchy']['doc']);
    }

    public function test_default_proof_queues_v3_and_retains_v2_rows_and_inspection(): void
    {
        Queue::fake();
        IsolatedSiteStorage::fake($this->beforeApplicationDestroyed(...));
        SiteFontFixtures::approved();
        Http::preventStrayRequests();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        (new SiteAssets)->import(SiteBriefImages::manifest(ReferencePages::IMAGE_BRIEF), SiteBriefImages::directory(ReferencePages::IMAGE_BRIEF));
        $this->app->instance(SiteModelGateway::class, new CalibratedSiteModelFixture);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                $name = DB::table('lab_lanes')->where('id', $laneId)->value('reference');

                return SiteCaptureFixtures::pages(str_starts_with($name, 'mobile-overflow'), $laneId);
            }
        });
        $v2 = (new SiteReviewerProof)->queue(referenceVersion: 2);
        foreach ($v2['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $before = (new LabRuns)->find($v2['id']);
        $oldProof = (new SiteReviewerProof)->inspect($v2['id']);
        $this->assertSame('passed', $oldProof['state']);
        $run = (new SiteReviewerProof)->queue();
        $this->assertSame(['premium-v3', 'premium-v3', 'premium-v3', 'plain-v3', 'mobile-overflow-v3',
            'low-contrast-v3', 'invented-fact-v3', 'missing-fact-v3', 'broken-hierarchy-v3', 'missing-alt-v3'], array_column($run['lanes'], 'reference'));
        foreach ($run['lanes'] as $lane) {
            (new RunLaneJob($lane['id']))->handle();
        }
        $this->assertSame('passed', (new SiteReviewerProof)->inspect($run['id'])['state']);
        $this->assertSame($before, (new LabRuns)->find($v2['id']));
        $this->assertSame($oldProof, (new SiteReviewerProof)->inspect($v2['id']));
        DB::table('lab_lanes')->where('id', $run['lanes'][0]['id'])->update(['reference' => 'premium-v2']);
        $this->assertSame('failed', (new SiteReviewerProof)->inspect($run['id'])['state']);
    }
}
