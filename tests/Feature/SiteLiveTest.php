<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\Sites\SiteLiveEvents;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTests;
use App\Models\User;
use FancyLive\HttpResponse;
use FancyLive\Laravel\LiveBroadcaster;
use FancyLive\SignedRequest;
use FancyLive\Transport;
use Illuminate\Broadcasting\Broadcasters\Broadcaster;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia;
use RuntimeException;
use Tests\TestCase;

final class SiteLiveTest extends TestCase
{
    private RecordingSiteBroadcaster $transport;

    protected function setUp(): void
    {
        parent::setUp();
        // These tests must really commit to exercise afterCommit. Historical
        // lab migrations intentionally cannot roll back; isolate in memory.
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
        $this->artisan('migrate:fresh');
        $this->app[Kernel::class]->setArtisan(null);
        Queue::fake();
        $this->transport = new RecordingSiteBroadcaster;
        $transport = $this->transport;
        Broadcast::extend('site-live-test', static fn () => $transport);
        config(['council.owners' => ['owner@example.test'], 'site-live.enabled' => false, 'broadcasting.connections.fancy-live' => ['driver' => 'site-live-test']]);
    }

    private function lane(): int
    {
        $test = (new LabTests)->findBySlug('saas-landing-site');

        return (new LabRuns)->adhoc($test['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'premium']])['lanes'][0]['id'];
    }

    private function login(): void
    {
        $this->actingAs(User::factory()->create(['email' => 'owner@example.test']));
    }

    private function edit(int $id, string $revision, string $title = 'Human title'): array
    {
        return ['basedOn' => $revision, 'ops' => [['t' => 'set_meta', 'patch' => ['title' => $title]]]];
    }

    /** The lab has no sign-in (owner, 2026-11-07): a request with no session is the owner. */
    public function test_a_request_with_no_session_is_never_asked_to_sign_in(): void
    {
        $id = $this->lane();
        foreach ([$this->getJson('/lab/sites/'.$id.'/live'), $this->postJson('/lab/sites/'.$id.'/live/ops', []), $this->postJson('/lab/sites/'.$id.'/live/auth', [])] as $response) {
            $this->assertNotSame(401, $response->status());
            $this->assertFalse($response->isRedirect());
        }
        $this->get('/sites/'.$id.'/live')->assertOk();
    }

    public function test_live_editor_page_opens_without_initializing_a_page(): void
    {
        $id = $this->lane();
        config(['site-live.enabled' => true, 'site-live.socket_url' => 'wss://socket.example/app/public-fixture', 'fancy-live.secret' => 'server-only-fixture']);
        $this->get('/sites/'.$id.'/live')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertInertia(fn (AssertableInertia $page) => $page->component('SiteLive')->where('laneId', $id)
                ->where('initial.page', null)->where('socketUrl', 'wss://socket.example/app/public-fixture'))
            ->assertDontSee('server-only-fixture');
        $this->assertDatabaseCount('site_pages', 0);
        $this->assertDatabaseCount('site_page_events', 0);
    }

    public function test_live_page_omits_disabled_or_invalid_socket_endpoints(): void
    {
        $this->login();
        $id = $this->lane();
        foreach (['https://wrong.example', 'wss://user:secret@socket.example/app/key', 'invalid'] as $url) {
            config(['site-live.enabled' => true, 'site-live.socket_url' => $url]);
            $this->get('/sites/'.$id.'/live')->assertOk()
                ->assertInertia(fn (AssertableInertia $page) => $page->where('socketUrl', null));
        }
        config(['council.owners' => ['owner@example.test'], 'site-live.enabled' => false, 'site-live.socket_url' => 'wss://socket.example/app/key']);
        $this->get('/sites/'.$id.'/live')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('socketUrl', null));
    }

    public function test_published_live_driver_authorizes_and_publishes_through_the_host_routes(): void
    {
        $this->login();
        $id = $this->lane();
        $transport = new class implements Transport
        {
            public array $requests = [];

            public function send(SignedRequest $request): HttpResponse
            {
                $this->requests[] = $request;

                return new HttpResponse(200);
            }
        };
        $this->app->instance(Transport::class, $transport);
        config(['site-live.enabled' => true, 'broadcasting.connections.fancy-live' => ['driver' => 'fancy-live'],
            'fancy-live.endpoint' => 'https://socket.example', 'fancy-live.app_id' => 'host-fixture',
            'fancy-live.key' => 'public-fixture', 'fancy-live.secret' => 'test-only-secret']);
        Broadcast::purge('fancy-live');
        $this->assertInstanceOf(LiveBroadcaster::class, Broadcast::connection('fancy-live'));
        $this->postJson('/lab/sites/'.$id.'/live/auth', ['socket_id' => '123.456', 'channel_name' => 'private-sites.'.$id])
            ->assertOk()->assertJsonPath('auth', 'public-fixture:'.hash_hmac('sha256', '123.456:private-sites.'.$id, 'test-only-secret'));
        (new SiteSessions)->initialize($id);
        $this->assertCount(1, $transport->requests);
        $request = $transport->requests[0];
        $this->assertSame('/apps/host-fixture/events', parse_url($request->url, PHP_URL_PATH));
        $body = json_decode($request->body, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(['private-sites.'.$id], $body['channels']);
        $this->assertSame('site.changed', $body['name']);
        $this->assertSame('initialized', json_decode($body['data'], true, flags: JSON_THROW_ON_ERROR)['kind']);
        $this->assertStringNotContainsString('test-only-secret', $request->body);
    }

    public function test_reading_a_queued_site_is_read_only_and_unknown_or_other_lab_lanes_are_missing(): void
    {
        $this->login();
        $id = $this->lane();
        $this->getJson('/lab/sites/'.$id.'/live')->assertOk()->assertJsonPath('page', null)->assertJsonPath('events', []);
        $this->assertDatabaseCount('site_pages', 0);
        $this->assertDatabaseCount('site_page_events', 0);
        $this->getJson('/lab/sites/999999/live')->assertNotFound();
        DB::table('lab_runs')->where('id', DB::table('lab_lanes')->where('id', $id)->value('run_id'))->update(['lab' => 'flow']);
        $this->getJson('/lab/sites/'.$id.'/live')->assertNotFound();
    }

    public function test_snapshot_preserves_wire_maps_and_human_writes_cannot_forge_actor_or_lane(): void
    {
        $this->login();
        $id = $this->lane();
        $store = new SiteSessions;
        $read = $store->initialize($id);
        $wire = json_decode($this->getJson('/lab/sites/'.$id.'/live')->assertOk()->getContent());
        $this->assertInstanceOf(\stdClass::class, $wire->page->doc->nodes);
        $this->assertInstanceOf(\stdClass::class, $wire->page->doc->theme);
        $body = $this->edit($id, $read['revision']);
        $this->postJson('/lab/sites/'.$id.'/live/ops', [...$body, 'actor' => 'agent'])->assertUnprocessable();
        $this->postJson('/lab/sites/'.$id.'/live/ops', [...$body, 'laneId' => $id + 1])->assertUnprocessable();
        $this->postJson('/lab/sites/'.$id.'/live/ops', $body)->assertOk()->assertJsonPath('page.doc.meta.title', 'Human title');
        $this->assertSame('human', $store->changesSince($id, $read['revision'])['changes'][0]['actor']);
        $this->assertDatabaseCount('site_page_events', 2);
        $event = DB::table('site_page_events')->orderByDesc('id')->first();
        $this->assertSame('human', $event->actor);
        $this->assertSame(1, $event->op_count);
        $this->assertSame('disabled', $event->delivery);
        $this->assertSame([], $this->transport->sent);
    }

    public function test_stale_human_revision_is_refused_with_current_snapshot_and_no_duplicate_fact(): void
    {
        $this->login();
        $id = $this->lane();
        $store = new SiteSessions;
        $read = $store->initialize($id);
        $accepted = $this->postJson('/lab/sites/'.$id.'/live/ops', $this->edit($id, $read['revision']))->assertOk()->json();
        $this->postJson('/lab/sites/'.$id.'/live/ops', $this->edit($id, $read['revision'], 'Stale overwrite'))
            ->assertConflict()->assertJsonPath('error.code', 'surface_changed_under_you')
            ->assertJsonPath('page.revision', $accepted['page']['revision'])->assertJsonPath('page.doc.meta.title', 'Human title');
        $this->assertDatabaseCount('site_page_events', 2);
    }

    public function test_human_payload_is_bounded_and_invalid_batches_do_not_write_or_emit(): void
    {
        $this->login();
        $id = $this->lane();
        $read = (new SiteSessions)->initialize($id);
        $this->postJson('/lab/sites/'.$id.'/live/ops', $this->edit($id, $read['revision'], str_repeat('x', 262145)))->assertStatus(413);
        $this->postJson('/lab/sites/'.$id.'/live/ops', ['basedOn' => $read['revision'], 'ops' => [['t' => 'remove_node', 'id' => 'missing']]])
            ->assertUnprocessable()->assertJsonPath('error.code', 'invalid_operation');
        $this->postJson('/lab/sites/'.$id.'/live/ops', ['basedOn' => $read['revision'], 'ops' => [[], []]])->assertUnprocessable();
        $this->assertDatabaseCount('site_page_events', 1);
        $this->assertSame($read, (new SiteSessions)->get($id));
    }

    public function test_agent_changes_and_finish_are_observable_but_later_human_edits_do_not_change_the_review_snapshot(): void
    {
        $this->login();
        $id = $this->lane();
        $store = new SiteSessions;
        $read = $store->initialize($id);
        $store->initialize($id);
        $changed = $store->apply($id, $this->edit($id, $read['revision'], 'Agent title')['ops'], 'agent', $read['revision']);
        $store->apply($id, [], 'agent', $changed['revision']);
        $store->finish($id, $changed['revision']);
        $this->postJson('/lab/sites/'.$id.'/live/ops', $this->edit($id, $changed['revision']))->assertOk()->assertJsonPath('page.finished', true);
        $this->assertSame('Agent title', $store->reviewSnapshot($id)['doc']['meta']['title']);
        $this->getJson('/lab/sites/'.$id.'/live')->assertOk()->assertJsonPath('events.0.kind', 'initialized')
            ->assertJsonPath('events.1.actor', 'agent')->assertJsonPath('events.2.kind', 'finished')->assertJsonPath('events.3.actor', 'human');
        $this->assertDatabaseCount('site_page_events', 4);
    }

    public function test_change_fact_and_broadcast_happen_only_after_the_outer_transaction_commits(): void
    {
        config(['site-live.enabled' => true]);
        $id = $this->lane();
        DB::beginTransaction();
        (new SiteSessions)->initialize($id);
        $this->assertSame([], $this->transport->sent);
        DB::rollBack();
        $this->assertDatabaseCount('site_page_events', 0);
        $this->assertSame([], $this->transport->sent);
        DB::beginTransaction();
        $read = (new SiteSessions)->initialize($id);
        $this->assertSame([], $this->transport->sent);
        DB::commit();
        $this->assertCount(1, $this->transport->sent);
        [$channels, $name, $payload] = $this->transport->sent[0];
        $this->assertSame('private-sites.'.$id, (string) $channels[0]);
        $this->assertSame('site.changed', $name);
        $this->assertSame($read['revision'], $payload['revision']);
        $this->assertArrayNotHasKey('doc', $payload);
        $this->assertArrayNotHasKey('ops', $payload);
        $this->assertLessThan(1024, strlen(json_encode($payload)));
        $this->assertSame('delivered', DB::table('site_page_events')->value('delivery'));
    }

    public function test_transport_failure_does_not_fail_an_accepted_human_edit_and_explicit_retry_is_idempotent(): void
    {
        $this->login();
        $id = $this->lane();
        $read = (new SiteSessions)->initialize($id);
        config(['site-live.enabled' => true]);
        $this->transport->fail = true;
        $response = $this->postJson('/lab/sites/'.$id.'/live/ops', $this->edit($id, $read['revision']))->assertOk();
        $response->assertJsonPath('events.1.delivery', 'failed')->assertJsonPath('events.1.failure_code', 'transport_unavailable');
        $this->assertStringNotContainsString('sensitive-provider-secret', $response->getContent());
        $eventId = $response->json('events.1.id');
        $this->transport->fail = false;
        app(SiteLiveEvents::class)->deliver($eventId);
        app(SiteLiveEvents::class)->deliver($eventId);
        $this->assertCount(1, $this->transport->sent);
        $this->assertSame(2, DB::table('site_page_events')->where('id', $eventId)->value('attempts'));
        $this->assertDatabaseCount('site_page_events', 2);
    }

    public function test_socket_auth_is_host_scoped_to_one_existing_site_lane(): void
    {
        $this->login();
        $id = $this->lane();
        config(['site-live.enabled' => true]);
        $url = '/lab/sites/'.$id.'/live/auth';
        $this->postJson($url, ['socket_id' => '123.456', 'channel_name' => 'private-sites.'.($id + 1)])->assertForbidden();
        $this->postJson($url, ['socket_id' => 'invalid', 'channel_name' => 'private-sites.'.$id])->assertUnprocessable();
        $this->postJson($url, ['socket_id' => '123.456', 'channel_name' => 'private-sites.'.$id])->assertOk()->assertJsonPath('auth', 'test-only');
        config(['site-live.enabled' => false]);
        $this->postJson($url, ['socket_id' => '123.456', 'channel_name' => 'private-sites.'.$id])->assertStatus(503);
    }

    public function test_delivery_bookkeeping_failure_after_commit_never_turns_an_accepted_edit_into_an_error(): void
    {
        config(['site-live.enabled' => true]);
        $id = $this->lane();
        $armed = true;
        DB::listen(static function (QueryExecuted $query) use (&$armed): void {
            if ($armed && str_contains($query->sql, 'select * from "site_page_events" where "id"')) {
                $armed = false;
                throw new RuntimeException('sensitive-after-commit-failure');
            }
        });
        $read = (new SiteSessions)->initialize($id);
        $this->assertFalse($armed, 'The failure must actually occur inside delivery bookkeeping.');
        $this->assertSame($read, (new SiteSessions)->get($id));
        $this->assertSame('pending', DB::table('site_page_events')->value('delivery'));
        $this->assertSame([], $this->transport->sent);
    }

    public function test_explicit_delivery_command_bounds_retries_and_never_replays_unknown_inflight_delivery(): void
    {
        $id = $this->lane();
        config(['site-live.enabled' => true]);
        $this->transport->fail = true;
        $read = (new SiteSessions)->initialize($id);
        $this->artisan('sites:live-deliver', ['--limit' => '101'])->assertExitCode(2);
        $this->artisan('sites:live-deliver', ['--limit' => '1'])->assertExitCode(1);
        $this->artisan('sites:live-deliver', ['--limit' => '1'])->assertExitCode(1);
        $this->assertSame(3, DB::table('site_page_events')->value('attempts'));
        $this->transport->fail = false;
        $this->artisan('sites:live-deliver', ['--limit' => '1'])->assertExitCode(0);
        $this->assertSame([], $this->transport->sent);
        $changed = (new SiteSessions)->apply($id, $this->edit($id, $read['revision'])['ops'], 'human', $read['revision']);
        $this->assertCount(1, $this->transport->sent);
        DB::table('site_page_events')->where('revision', $changed['revision'])->update(['delivery' => 'delivering']);
        $this->artisan('sites:live-deliver', ['--limit' => '1'])->assertExitCode(0);
        $this->assertCount(1, $this->transport->sent);
        config(['site-live.enabled' => false]);
        $this->artisan('sites:live-deliver')->assertExitCode(2);
    }

    public function test_human_mutations_keep_real_request_forgery_protection(): void
    {
        $this->login();
        $id = $this->lane();
        $read = (new SiteSessions)->initialize($id);
        $this->app->bind(PreventRequestForgery::class, EnforcedSiteLiveForgery::class);
        $url = '/lab/sites/'.$id.'/live/ops';
        $this->withSession(['_token' => 'site-test-token'])->postJson($url, $this->edit($id, $read['revision']))->assertStatus(419);
        $this->assertDatabaseCount('site_page_events', 1);
        $this->withHeader('X-CSRF-TOKEN', 'site-test-token')->postJson($url, $this->edit($id, $read['revision']))->assertOk();
        $this->assertDatabaseCount('site_page_events', 2);
    }
}

final class EnforcedSiteLiveForgery extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }
}

final class RecordingSiteBroadcaster extends Broadcaster
{
    public bool $fail = false;

    public array $sent = [];

    public function auth($request): array
    {
        return ['auth' => 'test-only'];
    }

    public function validAuthenticationResponse($request, $result): array
    {
        return $result;
    }

    public function broadcast(array $channels, $event, array $payload = []): void
    {
        if ($this->fail) {
            throw new RuntimeException('sensitive-provider-secret');
        }
        $this->sent[] = [$channels, $event, $payload];
    }
}
