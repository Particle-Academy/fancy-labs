<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Controllers\ArtifactController;
use App\Http\Controllers\LabController;
use App\Http\Controllers\LabRunController;
use App\Http\Controllers\LabTestController;
use App\Http\Controllers\OverseerController;
use App\Http\Controllers\SiteCaptureController;
use App\Http\Controllers\SiteLiveController;
use App\Http\Controllers\SiteRsiController;
use App\Http\Controllers\TestLaneController;
use App\Http\Middleware\ActAsTheLabOwner;
use App\Jobs\RunLaneJob;
use App\Lab\Lanes\TestLanes;
use App\Lab\Overseer\OverseerTools;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestSpec;
use App\Models\User;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Auth\Middleware\Authorize;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia;
use Laravel\Fortify\Features;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Tools\ToolRegistry;
use Tests\TestCase;

/**
 * The lab has no sign-in (owner, 2026-11-07): "this is local only. we don't
 * need user auth at all. assume all web interaction is the user (me)".
 *
 * Replaces the morning's lockdown. Every web request to the lab acts as the
 * owner -- the first email in `council.owners` (COUNCIL_OWNERS) -- so nothing
 * asks for a login, and an approval still records a real approver.
 *
 * What does NOT change is the agent rule: the Overseer holds no tool that
 * approves, runs or queues. The web-request rule was the owner's to drop; that
 * one is the lab's.
 */
final class LabNeedsNoSignInTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'owner@example.test';

    protected function setUp(): void
    {
        parent::setUp();

        config(['council.owners' => [self::OWNER, 'second@example.test']]);
    }

    public function test_a_request_with_no_session_can_request_approval_approve_run_and_queue(): void
    {
        Queue::fake();
        $this->assertGuest();
        $test = (new LabTests)->draft($this->spec(), 'operator');

        $this->postJson("/lab/tests/{$test['id']}/request-approval")->assertOk()
            ->assertJsonPath('test.status', LabTests::STATUS_AWAITING);
        $this->postJson("/lab/tests/{$test['id']}/approve")->assertOk()
            ->assertJsonPath('test.status', LabTests::STATUS_APPROVED);

        $lane = (new TestLanes)->forTest($test['id'])[0];
        $this->postJson("/lab/test-lanes/{$lane['id']}/run")->assertOk();
        $this->postJson("/lab/tests/{$test['id']}/queue")->assertOk();

        Queue::assertPushed(RunLaneJob::class, 2);
    }

    public function test_the_approver_is_recorded_as_the_owner_and_shown_on_the_page(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->setTime(12, 0));
        $owner = User::factory()->create(['email' => 'Owner@Example.test', 'name' => 'The Owner']);
        $test = $this->awaitingTest();

        $this->postJson("/lab/tests/{$test['id']}/approve")->assertOk();

        $row = DB::table('lab_tests')->find($test['id']);
        $this->assertSame($owner->id, (int) $row->approved_by);
        $this->assertNotNull($row->approved_at);

        $this->get($test['url'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('LabTest')
                ->where('approval.approvedBy.id', $owner->id)
                ->where('approval.approvedBy.name', 'The Owner')
                ->where('approval.recorded', true)
                ->whereNot('approval.approvedAt', null));
        $this->travelBack();
    }

    /** Another configured owner still records the canonical first owner. */
    public function test_a_session_for_another_configured_owner_still_records_the_first_owner(): void
    {
        $owner = User::factory()->create(['email' => self::OWNER]);
        $test = $this->awaitingTest();

        $this->actingAs(User::factory()->create(['email' => 'second@example.test']))
            ->postJson("/lab/tests/{$test['id']}/approve")->assertOk();

        $this->assertSame($owner->id, (int) DB::table('lab_tests')->where('id', $test['id'])->value('approved_by'));
    }

    public function test_a_removed_session_is_cleared_and_the_next_request_can_approve_as_owner(): void
    {
        $owner = User::factory()->create(['email' => self::OWNER]);
        $former = User::factory()->create(['email' => 'former-owner@example.test']);
        $test = $this->awaitingTest();
        config(['council.owners' => [self::OWNER, $former->email]]);
        $sessionKey = Auth::guard('web')->getName();
        $this->withSession([$sessionKey => $former->getAuthIdentifier()]);
        $this->assertAuthenticatedAs($former);
        config(['council.owners' => [self::OWNER, 'second@example.test']]);

        $this->postJson("/lab/tests/{$test['id']}/approve")->assertStatus(503)
            ->assertSessionMissing($sessionKey);
        $this->assertGuest();
        $this->assertSame(LabTests::STATUS_AWAITING, (new LabTests)->find($test['id'])['status']);
        $this->assertNull(DB::table('lab_tests')->where('id', $test['id'])->value('approved_by'));

        // The same client sends another request, with no sign-in or new session.
        $this->postJson("/lab/tests/{$test['id']}/approve")->assertOk()
            ->assertJsonPath('test.status', LabTests::STATUS_APPROVED);
        $this->assertSame($owner->id, (int) DB::table('lab_tests')->where('id', $test['id'])->value('approved_by'));
    }

    public function test_the_owner_login_is_created_on_first_use_when_it_does_not_exist(): void
    {
        $test = $this->awaitingTest();

        $this->postJson("/lab/tests/{$test['id']}/approve")->assertOk();

        $owner = User::query()->where('email', self::OWNER)->sole();
        $this->assertSame($owner->id, (int) DB::table('lab_tests')->where('id', $test['id'])->value('approved_by'));
    }

    /** @return array<string, array{list<string>}> */
    public static function noOwner(): array
    {
        return [
            'an empty owner list' => [[]],
            'the Overseer listed first' => [['overseer@flabs.local', self::OWNER]],
            'the lab runner listed first' => [['lab@flabs.local', self::OWNER]],
        ];
    }

    /**
     * Without an owner there is nobody to record, and an approval that records
     * nobody looks exactly like one from before approvers existed. Refuse it.
     *
     * @param  list<string>  $owners
     */
    #[DataProvider('noOwner')]
    public function test_with_no_resolvable_owner_approval_is_refused_not_recorded_as_nobody(array $owners): void
    {
        $test = $this->awaitingTest();
        config(['council.owners' => $owners]);

        $this->postJson("/lab/tests/{$test['id']}/approve")->assertStatus(503)
            ->assertJsonPath('error', 'No lab owner is configured: set COUNCIL_OWNERS to the owner\'s email.');

        $this->assertSame(LabTests::STATUS_AWAITING, (new LabTests)->find($test['id'])['status']);
    }

    /**
     * The guard on the next route as well as these: every lab route acts as
     * the owner, and none asks for a login or an ability.
     */
    public function test_every_lab_route_acts_as_the_owner_and_none_asks_for_sign_in(): void
    {
        $lab = [
            ArtifactController::class, LabController::class, LabRunController::class, LabTestController::class,
            OverseerController::class, SiteCaptureController::class, SiteLiveController::class,
            SiteRsiController::class, TestLaneController::class,
        ];
        // Build the HTTP kernel so the router knows its middleware groups;
        // before the first request `web` expands to nothing.
        app(HttpKernel::class);
        $seen = 0;
        $wrong = [];

        foreach (Route::getRoutes() as $route) {
            $controller = $route->getControllerClass();
            if ($controller === null || ! in_array($controller, $lab, true)) {
                continue;
            }
            $seen++;
            $declared = $route->gatherMiddleware();
            $resolved = Route::gatherRouteMiddleware($route);
            $name = implode('|', $route->methods()).' '.$route->uri();

            if (! in_array(ActAsTheLabOwner::class, $resolved, true)) {
                $wrong[] = "{$name}: does not act as the owner";
            }
            // No sign-in is not "no protection": another origin still cannot post here.
            if (! in_array(PreventRequestForgery::class, $resolved, true)) {
                $wrong[] = "{$name}: lost cross-site request protection";
            }
            foreach ($declared as $middleware) {
                if (is_string($middleware) && ($middleware === 'auth' || str_starts_with($middleware, 'auth:') || str_starts_with($middleware, 'can:'))) {
                    $wrong[] = "{$name}: asks for {$middleware}";
                }
            }
            foreach ($resolved as $middleware) {
                if (is_string($middleware) && (str_starts_with($middleware, Authenticate::class) || str_starts_with($middleware, Authorize::class))) {
                    $wrong[] = "{$name}: asks for {$middleware}";
                }
            }
        }

        // A self-check on the scan: if it visits nothing, "nothing wrong" is a broken search.
        $this->assertGreaterThan(30, $seen, 'the route scan found almost no lab routes, so the scan is broken');
        $this->assertSame([], $wrong);
    }

    /** @return array<string, array{string, string}> */
    public static function mutationRoutes(): array
    {
        $uuid = '7d1b3c2a-1f4e-4b6a-9c3d-2e5f6a7b8c9d';

        return [
            'request approval' => ['POST', '/lab/tests/999999/request-approval'],
            'approve' => ['POST', '/lab/tests/999999/approve'],
            'delete a test' => ['DELETE', '/lab/tests/999999'],
            'add a lane' => ['POST', '/lab/tests/999999/lanes'],
            'change a lane' => ['PATCH', '/lab/test-lanes/999999'],
            'remove a lane' => ['DELETE', '/lab/test-lanes/999999'],
            'move a lane' => ['POST', '/lab/test-lanes/999999/move'],
            'run a lane' => ['POST', '/lab/test-lanes/999999/run'],
            'queue a test' => ['POST', '/lab/tests/999999/queue'],
            'cancel a run' => ['POST', '/lab/runs/999999/cancel'],
            'report a lane' => ['POST', '/lab/lanes/999999/report'],
            'annotate a finding' => ['POST', '/lab/learnings/0L-9999/annotate'],
            'dismiss a finding' => ['POST', '/lab/learnings/0L-9999/dismiss'],
            'review a finding' => ['POST', '/lab/learnings/0L-9999/review'],
            'restore a finding' => ['POST', '/lab/learnings/0L-9999/restore'],
            'stop an RSI session' => ['POST', "/lab/sites/rsi/{$uuid}/stop"],
            'attach an image for the Overseer' => ['POST', '/lab/overseer/references'],
            'start a new Overseer conversation' => ['POST', '/lab/overseer/new-conversation'],
        ];
    }

    /** Whatever each answers about a missing id, it is never "sign in". */
    #[DataProvider('mutationRoutes')]
    public function test_no_mutation_answers_a_guest_with_a_sign_in_refusal(string $method, string $uri): void
    {
        Queue::fake();

        $response = $this->json($method, $uri);

        $this->assertNotContains($response->status(), [401, 403, 419], "{$method} {$uri} answered {$response->status()}");
        $this->assertFalse($response->isRedirect(), "{$method} {$uri} redirected");
        Queue::assertNothingPushed();
    }

    /**
     * The Overseer's chat is fancy-chat-php's routes, which refuse an unknown
     * actor with 401. With no session the lab still acts as the owner there,
     * and the owner is a HUMAN actor -- the only kind fancy-chat lets decide.
     */
    public function test_the_overseer_chat_takes_a_guest_as_the_owner(): void
    {
        Queue::fake();
        $this->assertGuest();
        $thread = $this->getJson('/lab/overseer/session')->assertOk()->json('threadId');

        $this->postJson("/lab/chat/threads/{$thread}/messages", ['parts' => [['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => 'hello']]])
            ->assertCreated()
            ->assertJsonPath('delivery', 'sent');

        $message = collect($this->getJson("/lab/chat/threads/{$thread}/events/poll?after=0&wait=0")->json('events'))->firstWhere('type', 'message.created');
        $this->assertSame('human', $message['actor']['kind']);
    }

    /**
     * The agent rule, which the owner's decision does not touch: the Overseer
     * cannot request approval, approve, run or queue -- not by a tool, and not
     * by a tool whose code reaches those paths under another name.
     * (OverseerTestsLandInTheirLabTest pins the exact closed list.)
     */
    public function test_the_overseer_holds_no_tool_that_approves_runs_or_queues(): void
    {
        $user = User::query()->create(['name' => 'Overseer', 'email' => 'overseer@flabs.local', 'password' => 'x']);
        $session = PrismHarness::session($user, 'overseer-no-gate-test')->usingMode('overseer');
        $resolved = array_keys(app(ToolRegistry::class)->resolve(app(ModeRegistry::class)->resolve('overseer')->tools, $session));
        $declared = array_map(static fn ($tool): string => $tool->name(), (new OverseerTools)->all());

        $this->assertNotEmpty($resolved, 'the harness resolved no Overseer tools, so this check would pass on nothing');

        foreach (array_unique([...$resolved, ...$declared]) as $name) {
            $this->assertDoesNotMatchRegularExpression('/approv|launch|queue|run_lane|run_test|^run$|start_run|dispatch/i', $name);
        }

        $source = (string) file_get_contents(app_path('Lab/Overseer/OverseerTools.php'));
        foreach (['->approve(', '->requestApproval(', 'RunLaneJob', 'LabRunController', 'LabTestController', '/approve', '/run', '/queue', 'Http::'] as $path) {
            $this->assertStringNotContainsString($path, $source, "OverseerTools reaches {$path}");
        }
    }

    public function test_registration_is_off(): void
    {
        $this->assertFalse(Features::enabled(Features::registration()));
        $this->assertFalse(Route::has('register'));
        $this->get('/register')->assertNotFound();
        $this->post('/register', ['name' => 'x', 'email' => 'x@example.test', 'password' => 'password123', 'password_confirmation' => 'password123'])
            ->assertNotFound();
        $this->assertDatabaseMissing('users', ['email' => 'x@example.test']);
    }

    public function test_an_approval_from_before_approvers_were_recorded_shows_not_recorded(): void
    {
        $test = $this->awaitingTest();
        (new LabTests)->approve($test['id']);

        $this->assertNull(DB::table('lab_tests')->where('id', $test['id'])->value('approved_by'));

        $this->get($test['url'])
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('approval.approvedBy', null)
                ->where('approval.recorded', false)
                ->whereNot('approval.approvedAt', null));
    }

    private function spec(): TestSpec
    {
        return new TestSpec(TestSpec::LAB_DOCUMENTS, 'No sign-in', 'b', 's', 'm', kind: 'workbook');
    }

    /** @return array<string,mixed> */
    private function awaitingTest(): array
    {
        $store = new LabTests;

        return $store->requestApproval($store->draft($this->spec(), 'operator')['id']);
    }
}
