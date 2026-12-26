<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\Fonts\FontImportRefused;
use App\Lab\Sites\Fonts\SiteBundledFonts;
use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Sites\Fonts\SiteFontStore;
use App\Lab\Sites\SiteLabRunner;
use App\Lab\Sites\SiteLiveState;
use App\Lab\Sites\SiteModelGateway;
use App\Lab\Sites\SitePageCapture;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteTools;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Models\User;
use FancyCms\Document\PageJson;
use FancyCms\Exceptions\FontResolutionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\Support\FakeSiteModels;
use Tests\Support\SiteFontFixtures as F;
use Tests\TestCase;

final class SiteFontBindingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Queue::fake();
        Http::preventStrayRequests();
    }

    private function lane(): int
    {
        $test = (new LabTests)->findBySlug('saas-landing-site');

        return (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']])['lanes'][0]['id'];
    }

    public function test_an_unadmitted_active_pointer_is_rejected_by_the_store_and_as_a_typed_page_failure(): void
    {
        $sha = app(SiteBundledFonts::class)->prepareInter();
        DB::table('site_font_families')->insert(['source' => 'bundled', 'family' => 'Inter', 'manifest_sha256' => $sha, 'updated_at' => now()]);
        try {
            (new SiteFontStore)->active('bundled', 'Inter');
            $this->fail('An unadmitted pointer resolved.');
        } catch (FontImportRefused $error) {
            $this->assertSame('font_storage_refused', $error->reason);
        }
        $this->expectException(FontResolutionException::class);
        $this->expectExceptionMessage('font-unavailable');
        (new SiteSessions)->initialize($this->lane(), F::document());
    }

    public function test_ordinary_reads_do_not_hash_font_bodies_but_capture_checks_exact_pinned_bytes_before_http(): void
    {
        $sha = F::inter();
        $id = $this->lane();
        $sessions = new SiteSessions;
        $state = $sessions->initialize($id, F::document());
        $sessions->finish($id, $state['revision']);
        $face = (new SiteFontStore)->manifest($sha)['faces'][0];
        $path = 'site-fonts/objects/woff2/'.$face['sha256'].'.woff2';
        $bytes = Storage::disk('local')->get($path);
        $bytes[strlen($bytes) - 1] = chr(ord($bytes[strlen($bytes) - 1]) ^ 1);
        Storage::disk('local')->put($path, $bytes);
        $live = (new SiteLiveState)->read($id);
        $this->assertNull($live['page']['font_error'], 'An ordinary poll does not decode or hash font bodies.');
        $this->assertSame($sha, $live['page']['fonts']['bundled:Inter']['manifestSha256']);
        $this->expectException(FontResolutionException::class);
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_unknown_structured_font_refuses_initialization_without_persisting_any_page_or_event(): void
    {
        $id = $this->lane();
        try {
            (new SiteSessions)->initialize($id, F::document());
            $this->fail('Unknown font initialized.');
        } catch (FontResolutionException) {
            $this->assertDatabaseCount('site_pages', 0);
            $this->assertDatabaseCount('site_page_events', 0);
        }
        Http::assertNothingSent();
    }

    public function test_active_refresh_cannot_change_existing_or_frozen_revision_even_after_a_human_edit(): void
    {
        $old = F::inter('First immutable version');
        $id = $this->lane();
        $sessions = new SiteSessions;
        $state = $sessions->initialize($id, F::document());
        $sessions->finish($id, $state['revision']);
        $new = F::inter('Refreshed immutable version');
        $this->assertNotSame($old, $new);
        $binding = app(SiteFontBindings::class);
        $before = $binding->resolve($id, $state['revision'], $state['doc']);
        $this->assertSame($old, $before['assets']['bundled:Inter']['manifestSha256']);
        $edited = $sessions->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Human edit']]], 'human', $state['revision']);
        $after = $binding->resolve($id, $edited['revision'], $edited['doc']);
        $this->assertSame($before, $after);
        $freshId = $this->lane();
        $fresh = $sessions->initialize($freshId, F::document());
        $this->assertSame($new, $binding->resolve($freshId, $fresh['revision'], $fresh['doc'])['assets']['bundled:Inter']['manifestSha256']);
        $path = URL::temporarySignedRoute('sites.render', now()->addMinutes(10), ['laneId' => $id], absolute: false);
        $response = $this->get($path)->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString('cms-font-'.$old, $html);
        $this->assertStringNotContainsString('cms-font-'.$new, $html);
        $this->assertStringContainsString('font-display: block;', $html);
        $this->assertStringNotContainsString("font-src 'self' data:", $response->headers->get('Content-Security-Policy'));
        $this->assertSame($old, (new SiteLiveState)->read($id)['page']['fonts']['bundled:Inter']['manifestSha256']);
        Http::assertNothingSent();
    }

    public function test_bad_font_edit_rolls_back_document_binding_and_event_atomically(): void
    {
        F::inter();
        $id = $this->lane();
        $sessions = new SiteSessions;
        $state = $sessions->initialize($id, F::document());
        $before = DB::table('site_pages')->where('lane_id', $id)->first();
        $events = DB::table('site_page_events')->count();
        $bindings = DB::table('site_font_bindings')->count();
        try {
            $sessions->apply($id, [['t' => 'set_theme', 'patch' => ['font' => ['body' => ['family' => 'Unknown', 'source' => 'google', 'weights' => [400]]]]]], 'human', $state['revision']);
            $this->fail('Unknown font edit persisted.');
        } catch (FontResolutionException) {
            $this->assertEquals($before, DB::table('site_pages')->where('lane_id', $id)->first());
        }
        $this->assertSame($events, DB::table('site_page_events')->count());
        $this->assertSame($bindings, DB::table('site_font_bindings')->count());
    }

    public function test_corrupt_pinned_object_yields_deliberate_live_error_and_refuses_capture_before_http(): void
    {
        $sha = F::inter();
        $id = $this->lane();
        $state = (new SiteSessions)->initialize($id, F::document());
        (new SiteSessions)->finish($id, $state['revision']);
        $face = (new SiteFontStore)->manifest($sha)['faces'][0];
        Storage::disk('local')->put('site-fonts/objects/woff2/'.$face['sha256'].'.woff2', 'corrupt');
        $this->actingAs(User::factory()->create());
        $this->getJson('/lab/sites/'.$id.'/live')->assertOk()->assertJsonPath('page.font_error.code', 'font_unavailable')->assertJsonPath('page.fonts', []);
        $path = URL::temporarySignedRoute('sites.render', now()->addMinutes(10), ['laneId' => $id], absolute: false);
        $this->get($path)->assertStatus(422)->assertSeeText('Required font unavailable.');
        try {
            $this->app->make(SitePageCapture::class)->capture($id);
            $this->fail('Corrupt font captured.');
        } catch (FontResolutionException) {
            $this->assertTrue(true);
        }
        Http::assertNothingSent();
    }

    public function test_deleted_bindings_are_never_repaired_by_reading_the_latest_active_family(): void
    {
        F::inter();
        $id = $this->lane();
        $state = (new SiteSessions)->initialize($id, F::document());
        DB::table('site_font_bindings')->where('lane_id', $id)->delete();
        $this->expectException(FontResolutionException::class);
        app(SiteFontBindings::class)->resolve($id, $state['revision'], $state['doc']);
    }

    public function test_unavailable_font_tool_writes_return_a_safe_typed_refusal(): void
    {
        F::inter();
        $id = $this->lane();
        $sessions = new SiteSessions;
        $state = $sessions->initialize($id, F::document());
        $answer = json_decode((new SiteTools($sessions, $id))->call('cms_apply', ['basedOn' => $state['revision'],
            'ops' => [['t' => 'set_theme', 'patch' => ['font' => ['body' => ['family' => 'Missing', 'source' => 'google', 'weights' => [400]]]]]]]), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($answer['isError']);
        $this->assertSame('font_unavailable', $answer['error']['code']);
        $this->assertSame($state['revision'], $answer['revision']);
        $this->assertSame(PageJson::encodeDocument($state['doc']), PageJson::encodeDocument($sessions->get($id)['doc']));
        $this->assertSame($state['revision'], $sessions->get($id)['revision']);
        Http::assertNothingSent();
    }

    public function test_live_font_write_refusal_returns_an_authoritative_snapshot_without_a_server_error(): void
    {
        F::inter();
        $id = $this->lane();
        $sessions = new SiteSessions;
        $state = $sessions->initialize($id, F::document());
        $this->actingAs(User::factory()->create());
        $this->postJson('/lab/sites/'.$id.'/live/ops', ['basedOn' => $state['revision'],
            'ops' => [['t' => 'set_theme', 'patch' => ['font' => ['body' => ['family' => 'Missing', 'source' => 'google', 'weights' => [400]]]]]]])
            ->assertStatus(422)->assertJsonPath('error.code', 'font_unavailable')->assertJsonPath('page.revision', $state['revision']);
        $this->assertSame(PageJson::encodeDocument($state['doc']), PageJson::encodeDocument($sessions->get($id)['doc']));
        $this->assertSame($state['revision'], $sessions->get($id)['revision']);
        Http::assertNothingSent();
    }

    public function test_font_failure_stays_unjudged_without_any_builder_reviewer_or_spend(): void
    {
        config(['lab.site_reviewer_model' => 'claude-sonnet-5-5']);
        $models = new FakeSiteModels;
        $this->app->instance(SiteModelGateway::class, $models);
        $sha = F::inter();
        $id = $this->lane();
        (new SiteSessions)->initialize($id, F::document());
        $face = (new SiteFontStore)->manifest($sha)['faces'][0];
        Storage::disk('local')->put('site-fonts/objects/woff2/'.$face['sha256'].'.woff2', 'corrupt');
        $test = LabTest::fromRow((new LabTests)->findBySlug('saas-landing-site'));
        $report = app(SiteLabRunner::class)->run($id, $test)->toArray();
        $this->assertFalse($report['site']['judged']);
        $this->assertSame('font_unavailable', $report['site']['capture_failure']['code']);
        $this->assertSame(0, $models->buildCalls);
        $this->assertSame(0, $models->reviewCalls);
        $this->assertDatabaseCount('spend_ledger', 0);
        Http::assertNothingSent();
    }
}
