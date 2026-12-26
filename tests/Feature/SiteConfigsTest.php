<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteConfigs;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use Charlotte\Laravel\RunTurn;
use FancyCms\Document\PageJson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeSiteModels;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

/*
 * Every website build in the lab saves its final site configuration -- every
 * page document, regions, the image set and font pins it renders with -- to
 * lab_site_configs, keyed to its run and lane (owner, 2026-11-13). /sites/saved
 * lists them and /sites/saved/{lane} renders one as a visitor sees it: the PHP
 * PageRenderer for the first byte, fancy-cms-ui on the client, with
 * navigation between the site's pages.
 */
final class SiteConfigsTest extends TestCase
{
    use RefreshDatabase;

    private FakeSiteModels $models;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake()->except([RunTurn::class]);
        Storage::fake('local');
        Http::preventStrayRequests();
        $this->withoutVite();
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $this->models = new FakeSiteModels;
        $this->app->instance(SiteModelGateway::class, $this->models);
        $this->app->instance(SitePageCapture::class, new class implements SitePageCapture
        {
            public function capture(int $laneId): array
            {
                return SiteCaptureFixtures::pages(false);
            }
        });
    }

    /** @return array{0:int, 1:LabTest, 2:int} */
    private function lane(bool $control = false): array
    {
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $config = $control
            ? ['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']
            : ['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5'];
        $run = (new LabRuns)->adhoc($row['id'], [$config]);

        return [$run['lanes'][0]['id'], LabTest::fromRow($row), $run['id']];
    }

    public function test_a_finished_build_saves_its_site_configuration_keyed_to_run_and_lane(): void
    {
        [$id, , $runId] = $this->lane();
        (new RunLaneJob($id))->handle();

        $row = DB::table('lab_site_configs')->where('lane_id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame($runId, (int) $row->run_id);
        $this->assertSame('finished', $row->state);
        $this->assertSame('model', $row->builder);
        $this->assertSame('claude-sonnet-5-5', $row->model);
        $this->assertNull($row->backfilled_at);
        $config = json_decode($row->config_json, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $config['v']);
        $this->assertCount(1, $config['pages']);
        $this->assertSame('/', $config['pages'][0]['route']);
        $finished = (new SiteSessions)->reviewSnapshot($id);
        $this->assertSame($finished['revision'], $row->revision);
        $saved = app(SiteConfigs::class)->find($id)['pages'][0]['doc'];
        $this->assertEquals($finished['doc'], $saved);
        $this->assertSame(PageJson::encodeDocument($finished['doc']), PageJson::encodeDocument($saved));
        $this->assertSame(hash('sha256', $row->config_json), $row->config_sha256);
    }

    public function test_a_build_that_never_finished_saves_its_last_draft_as_a_draft(): void
    {
        [$id, $test] = $this->lane();
        $this->models->finish = false;
        $this->app->make(SiteLabRunner::class)->run($id, $test);

        $row = DB::table('lab_site_configs')->where('lane_id', $id)->first();
        $this->assertSame('draft', $row->state);
        $this->assertSame((new SiteSessions)->get($id)['revision'], $row->revision);
    }

    public function test_the_saved_site_is_rendered_by_page_renderer_and_mounted_by_fancy_cms_ui(): void
    {
        [$id] = $this->lane(true);
        (new RunLaneJob($id))->handle();

        $html = $this->get('/sites/saved/'.$id.'/view')->assertOk()->getContent();
        $doc = ReferencePages::premium();
        // PHP PageRenderer's first byte: the page's own copy and its stylesheet in the head.
        $this->assertStringContainsString('data-cms-styles=', $html);
        $this->assertStringContainsString('data-cms="', $html);
        $this->assertStringContainsString('<title>'.e($doc['meta']['title']).'</title>', $html);
        // fancy-cms-ui takes over on the client, from the same configuration.
        $this->assertStringContainsString('id="saved-site-data"', $html);
        $blade = (string) file_get_contents(resource_path('views/site-viewer.blade.php'));
        $this->assertStringContainsString("@vite('resources/js/site-viewer.tsx')", $blade);
        $this->assertStringContainsString("'resources/js/site-viewer.tsx'", (string) file_get_contents(base_path('vite.config.js')));
        $client = (string) file_get_contents(resource_path('js/site-viewer.tsx'));
        $this->assertStringContainsString("from '@particle-academy/fancy-cms-ui/react'", $client);
        $this->assertStringContainsString('<CmsPage', $client);
        $this->assertStringNotContainsString('lab-header', $html, 'A visitor does not see the lab around the site.');

        $this->get('/sites/saved/'.$id.'/view/no-such-page')->assertNotFound();
        $this->get('/sites/saved/999999/view')->assertNotFound();
    }

    public function test_the_viewer_navigates_between_the_pages_of_a_multi_page_site(): void
    {
        [$id] = $this->lane(true);
        (new RunLaneJob($id))->handle();
        $row = DB::table('lab_site_configs')->where('lane_id', $id)->first();
        // Objects, so the documents' empty maps stay maps.
        $config = json_decode($row->config_json, false);
        $about = json_decode(json_encode($config->pages[0]->doc), false);
        $about->meta->title = 'About the studio';
        $about->meta->slug = '/about';
        $config->pages[] = (object) ['id' => 'about', 'route' => '/about', 'title' => 'About the studio', 'doc' => $about];
        $json = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        DB::table('lab_site_configs')->where('id', $row->id)->update(['config_json' => $json, 'config_sha256' => hash('sha256', $json), 'page_count' => 2]);

        $html = $this->get('/sites/saved/'.$id.'/view/about')->assertOk()->getContent();
        $this->assertStringContainsString('<title>About the studio</title>', $html);
        $this->assertStringContainsString('"route":"\/about"', $html);
        $this->assertStringContainsString('"base":"\/sites\/saved\/'.$id.'\/view"', $html);

        $page = $this->get('/sites/saved/'.$id)->assertOk();
        $page->assertInertia(fn ($p) => $p->component('SiteViewer')
            ->where('config.lane_id', $id)
            ->where('config.run_id', (int) $row->run_id)
            ->has('config.pages', 2)
            ->where('config.view_url', '/sites/saved/'.$id.'/view'));
    }

    public function test_the_index_lists_every_saved_site_and_the_menu_links_it(): void
    {
        [$id] = $this->lane(true);
        (new RunLaneJob($id))->handle();

        $this->get('/sites/saved')->assertOk()->assertInertia(fn ($p) => $p->component('SitesSaved')
            ->has('sites', 1)
            ->where('sites.0.lane_id', $id)
            ->where('sites.0.url', '/sites/saved/'.$id)
            ->where('labMenu.sections.2.href', '/sites/saved')
            ->where('labMenu.sections.2.active', true));
    }

    public function test_the_backfill_recovers_finished_and_draft_pages_and_reports_what_it_could_not(): void
    {
        [$finished] = $this->lane(true);
        $sessions = new SiteSessions;
        $state = $sessions->initialize($finished, ReferencePages::premium());
        $sessions->finish($finished, $state['revision']);
        [$draft] = $this->lane(true);
        $sessions->initialize($draft, ReferencePages::premium());
        [$nothing] = $this->lane();

        $this->artisan('lab:site-config-backfill', ['--dry-run' => true])->assertExitCode(0);
        $this->assertSame(0, DB::table('lab_site_configs')->count());

        $this->artisan('lab:site-config-backfill')
            ->expectsOutputToContain('Saved 2')
            ->expectsOutputToContain('1 lane')
            ->assertExitCode(0);

        $this->assertSame('finished', DB::table('lab_site_configs')->where('lane_id', $finished)->value('state'));
        $this->assertSame('draft', DB::table('lab_site_configs')->where('lane_id', $draft)->value('state'));
        $this->assertNotNull(DB::table('lab_site_configs')->where('lane_id', $finished)->value('backfilled_at'));
        $this->assertFalse(DB::table('lab_site_configs')->where('lane_id', $nothing)->exists());

        // Idempotent: a second pass saves nothing new.
        $this->artisan('lab:site-config-backfill')->expectsOutputToContain('Saved 0')->assertExitCode(0);
    }

    public function test_a_missing_table_never_fails_or_refuses_a_run(): void
    {
        // The live lab runs from the working tree, so code can land before its
        // migration (2026-11-13: 15 kit lanes refused on "relation does not exist").
        Schema::drop('lab_site_configs');
        SiteConfigs::forgetAvailability();
        try {
            [$id, , $runId] = $this->lane(true);
            (new RunLaneJob($id))->handle();

            $lane = DB::table('lab_lanes')->find($id);
            $this->assertSame('clean', $lane->status, (string) $lane->error);
            $this->assertTrue(DB::table('lab_lane_activities')->where('lane_id', $id)->where('kind', 'site.config_not_saved')->exists());
            $this->getJson('/lab/runs/'.$runId.'/lanes')->assertOk()->assertJsonPath('run.lanes.0.saved_site_url', null);
            $this->get('/runs/'.$runId)->assertOk();
        } finally {
            SiteConfigs::forgetAvailability();
        }
    }

    public function test_capture_keeps_the_finished_page_after_a_later_human_edit(): void
    {
        [$id] = $this->lane(true);
        (new RunLaneJob($id))->handle();
        $sessions = new SiteSessions;
        $live = $sessions->get($id);
        $sessions->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Later human title']]], 'human', $live['revision']);
        app(SiteConfigs::class)->capture($id);

        $config = json_decode(DB::table('lab_site_configs')->where('lane_id', $id)->value('config_json'), true);
        $this->assertNotSame('Later human title', $config['pages'][0]['doc']['meta']['title']);
    }
}
