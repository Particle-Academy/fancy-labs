<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RunLaneJob;
use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\Charlotte\SiteCharlotteObserver;
use App\Lab\Sites\Charlotte\SiteCharlotteScope;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Models\User;
use Charlotte\Charlotte;
use Charlotte\Checks\Checks;
use Charlotte\Laravel\QueueTurnDispatcher;
use Charlotte\Laravel\RunTurn;
use Charlotte\Policy\LinkPolicy;
use Charlotte\Runtime\Turn;
use Charlotte\Runtime\TurnContextFactory;
use Charlotte\Runtime\TurnDispatcher;
use FancyCms\Exceptions\PageSessionException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Prism\Harness\PrismHarness;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;
use Prism\Prism\Enums\TelemetryOperation;
use Prism\Prism\Events\Telemetry\GenerationCompleted;
use Prism\Prism\Telemetry\TelemetryContext;
use RuntimeException;
use Tests\Support\ReadyPageOps;
use Tests\TestCase;

final class CharlotteConsumerContractTest extends TestCase
{
    use RefreshDatabase;

    public function test_optional_charlotte_telemetry_cannot_break_another_lab_role_outside_a_builder_turn(): void
    {
        foreach ([false, true] as $enabled) {
            config(['prism.telemetry.enabled' => true, 'charlotte.telemetry.enabled' => $enabled]);
            event(new GenerationCompleted(new TelemetryContext(
                traceId: 'offline-doc-review', operation: TelemetryOperation::Text, provider: 'anthropic',
                model: 'claude-sonnet-5-5', startedAt: microtime(true), sessionId: 'documents-review-fixture',
            ), durationMs: 1));
        }
        $this->assertDatabaseCount('charlotte_events', 0);
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    public function test_unadmitted_charlotte_settlement_is_refused(): void
    {
        $observer = new SiteCharlotteObserver(new SiteSpendBudget('unadmitted', 'lane-1', 'claude-sonnet-5-5'));
        $this->expectException(SiteBudgetRefused::class);
        $observer->settled(new CallSettlement('never-reserved', 0, false, null, 'abandoned'),
            RunContext::root('sdk-root', new RunBudget(1, maxCostUsd: 1)));
    }

    public function test_published_charlotte_owns_the_turn_tools_events_and_draft_while_host_admits_each_call(): void
    {
        Queue::fake()->except([RunTurn::class]);
        Http::preventStrayRequests();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $this->assertInstanceOf(QueueTurnDispatcher::class, app(TurnDispatcher::class));
        $this->assertSame('sync', config('charlotte.queue.connection'));
        $factory = app(TurnContextFactory::class);
        $factoryCalls = 0;
        app(Charlotte::class)->contextUsing(function (Turn $turn) use ($factory, &$factoryCalls): RunContext {
            $factoryCalls++;
            $context = $factory->forTurn($turn);
            $this->assertSame(1.0, $context->budget->maxCostUsd);
            $this->assertSame(4096, $context->budget->maxOutputTokensPerCall);

            return $context;
        });
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        (new SiteSessions)->initialize($id);
        $calls = 0;
        $log = RunLog::start('charlotte-native');
        $efforts = [];
        $liveActivityBeforeNextCall = false;
        Http::fake(function ($request) use (&$calls, $id, $log, &$liveActivityBeforeNextCall, &$efforts) {
            $this->assertSame(4096, $request->data()['max_tokens']);
            $efforts[] = $request->data()['output_config']['effort'] ?? null;
            $names = array_column($request->data()['tools'], 'name');
            $this->assertContains('charlotte_brief', $names);
            $this->assertContains('cms_check', $names);
            $this->assertNotContains('publish', $names);
            $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
            $this->assertDatabaseCount('charlotte_sessions', 1);
            $calls++;
            if ($calls === 2) {
                $liveActivityBeforeNextCall = in_array('tool_call', array_column($log->entries(), 'type'), true);
            }
            $revision = (new SiteSessions)->get($id)['revision'];
            [$tool, $arguments] = match ($calls) {
                1 => ['charlotte_brief', (object) []],
                // Charlotte 0.4.0 refuses cms_finish on a bare page (not_ready), so
                // the draft is one that clears every finish gate.
                2 => ['cms_apply', ['ops' => ReadyPageOps::ops('Charlotte draft'), 'basedOn' => $revision]],
                3 => ['cms_finish', ['basedOn' => $revision]],
                4 => [null, null],
                default => throw new RuntimeException('Unexpected retry.'),
            };
            $events = [
                ['type' => 'message_start', 'message' => ['id' => 'msg-'.$calls, 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => $tool === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'tool-'.$calls, 'name' => $tool, 'input' => (object) []]],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => $tool === null ? ['type' => 'text_delta', 'text' => 'Draft ready.'] : ['type' => 'input_json_delta', 'partial_json' => json_encode($arguments, JSON_THROW_ON_ERROR)]],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => 2]],
                ['type' => 'message_stop'],
            ];

            return Http::response(implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
        });

        (new HarnessSiteModels)->build($id, LabTest::fromRow($row), 'claude-sonnet-5-5', new SiteSpendBudget('charlotte-fixture', 'lane-'.$id, 'claude-sonnet-5-5'), log: $log);
        $this->assertSame(4, $calls);
        $this->assertSame(['medium', 'medium', 'medium', 'medium'], $efforts);
        $this->assertSame(1, $factoryCalls, 'The published runner must ask the host for the turn context exactly once.');
        $this->assertTrue($liveActivityBeforeNextCall, 'The normal lane must show tool activity before the next provider call.');
        $this->assertTrue((new SiteSessions)->finished($id));
        $this->assertSame('Charlotte draft', (new SiteSessions)->get($id)['doc']['meta']['title']);
        $this->assertSame(ReadyPageOps::DESCRIPTION, (new SiteSessions)->get($id)['doc']['meta']['seo']['description']);
        $this->assertDatabaseCount('spend_ledger', 4);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $session = DB::table('charlotte_sessions')->sole();
        $this->assertSame('full', $session->autonomy);
        $this->assertSame('idle', $session->status);
        $this->assertSame(0, DB::table('charlotte_events')->where('type', 'page.published')->count());
        $this->assertTrue(DB::table('charlotte_events')->where('type', 'draft.ready')->exists());
        $before = (new SiteSessions)->reviewSnapshot($id);
        (new SiteSessions)->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Human after review']]], 'human', $before['revision']);
        // The finished draft now carries Length records ({value, unit}), which
        // storage retains as stdClass, so compare the wire form rather than PHP
        // object identity: byte-identical JSON, same keys, order and values.
        $this->assertSame(json_encode($before, JSON_THROW_ON_ERROR), json_encode((new SiteSessions)->reviewSnapshot($id), JSON_THROW_ON_ERROR));
    }

    public function test_the_page_link_policy_still_requires_an_explicit_lane_scope(): void
    {
        try {
            app(LinkPolicy::class);
            $this->fail('A page policy cannot be resolved outside its lane.');
        } catch (SiteRefused $error) {
            $this->assertSame('charlotte_scope_missing', $error->reason);
        }
    }

    public function test_repeated_output_limits_are_a_builder_completion_failure_with_no_quality_score(): void
    {
        Queue::fake()->except([RunTurn::class]);
        Http::preventStrayRequests();
        config(['charlotte.max_continuations' => 1, 'prism.providers.anthropic.api_key' => 'offline-fixture',
            'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        $calls = 0;
        $factoryCalls = 0;
        $factory = app(TurnContextFactory::class);
        app(Charlotte::class)->contextUsing(function (Turn $turn) use ($factory, &$factoryCalls): RunContext {
            $factoryCalls++;

            return $factory->forTurn($turn);
        });
        Http::fake(function ($request) use (&$calls): mixed {
            $calls++;
            $this->assertLessThanOrEqual(2, $calls);
            $this->assertSame(4096, $request->data()['max_tokens']);
            $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
            $events = [
                ['type' => 'message_start', 'message' => ['id' => 'limit-'.$calls, 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => ['type' => 'text', 'text' => '']],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => ['type' => 'text_delta', 'text' => 'Unfinished draft.']],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => 'max_tokens'], 'usage' => ['output_tokens' => 2]],
                ['type' => 'message_stop'],
            ];

            return Http::response(implode('', array_map(static fn (array $e): string => 'event: '.$e['type']."\ndata: ".json_encode($e, JSON_THROW_ON_ERROR)."\n\n", $events)), 200, ['Content-Type' => 'text/event-stream']);
        });
        (new RunLaneJob($id))->handle();
        $lane = (new LabRuns)->find($run['id'])['lanes'][0];
        $this->assertSame(2, $calls);
        $this->assertSame(1, $factoryCalls, 'Continuations must reuse the original host context.');
        $this->assertSame('unjudged', $lane['status']);
        $this->assertNull($lane['report']['site']['score']);
        $this->assertFalse($lane['report']['site']['judged']);
        $this->assertSame('Builder completion failed: output_limit.', $lane['report']['site']['not_judged_because']);
        $this->assertSame([], $lane['report']['captures']);
        $this->assertDatabaseCount('spend_ledger', 2);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertSame('output_limit', json_decode(DB::table('charlotte_events')->where('type', 'run.failed')->value('data_json'), true)['code']);
    }

    public function test_the_turn_factory_refuses_a_session_model_that_does_not_match_the_lane_account(): void
    {
        Queue::fake()->except([RunTurn::class]);
        Http::preventStrayRequests();
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        $document = (new SiteSessions)->initialize($id)['doc'];
        app(SiteCharlotteScope::class)->within($id, new SiteSpendBudget('factory-mismatch', 'lane-'.$id, 'claude-sonnet-5-5'), function () use ($row, $document, $id): void {
            $participant = User::factory()->create();
            $session = app(Charlotte::class)->for($participant)->tenant('flabs')->page('lane-'.$id)
                ->brief(['summary' => $row['brief']])->provider('anthropic')->model('claude-haiku-5-5')->initialDocument($document)->open();
            $harness = app(PrismHarness::class)->session($participant, $session->record()->scope())
                ->usingMode('charlotte_builder')->usingProvider('anthropic')->usingModel('claude-haiku-5-5');
            try {
                app(TurnContextFactory::class)->forTurn(new Turn($session->record(), $harness, 'Build the approved draft.'));
                $this->fail('A different model cannot inherit the lane account.');
            } catch (SiteBudgetRefused $error) {
                $this->assertSame('budget_account_mismatch', $error->code());
            }
        });
        Http::assertNothingSent();
        $this->assertDatabaseCount('site_budget_calls', 0);
    }

    public function test_cms_apply_names_invalid_ops_and_only_decodes_valid_json_without_repairing_it(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        $pages = new SiteSessions;
        $initial = $pages->initialize($id);
        app(SiteCharlotteScope::class)->within($id, new SiteSpendBudget('tool-diagnostics', 'lane-'.$id, 'claude-sonnet-5-5'), function () use ($row, $id, $initial, $pages): void {
            $session = app(Charlotte::class)->for(User::factory()->create())->tenant('flabs')->page('lane-'.$id)
                ->brief(['summary' => $row['brief']])->provider('anthropic')->model('claude-sonnet-5-5')->initialDocument($initial['doc'])->open();
            $invalid = json_decode($session->tools()->call('cms_apply', ['ops' => '[{', 'basedOn' => $initial['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($invalid['isError']);
            $this->assertSame('$.arguments.ops', $invalid['error']['errors'][0]['path']);
            $this->assertArrayHasKey('expected', $invalid['error']['errors'][0]);
            $this->assertArrayHasKey('got', $invalid['error']['errors'][0]);
            $this->assertSame($initial['revision'], $pages->get($id)['revision']);
            $valid = json_decode($session->tools()->call('cms_apply', [
                'ops' => json_encode([['t' => 'set_meta', 'patch' => ['title' => 'Decoded draft']]], JSON_THROW_ON_ERROR),
                'basedOn' => $initial['revision'],
            ]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($valid['isError'] ?? false);
            $this->assertSame('Decoded draft', $pages->get($id)['doc']['meta']['title']);
        });
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    /**
     * Charlotte 0.4.0 (BREAKING): cms_finish refuses a page that is not ready.
     * A bare page -- a title and nothing else, what this lab's fixtures used to
     * finish -- is refused `not_ready` with every defect located, the host's
     * draft is NOT marked finished, and the same lane finishes once the gates
     * pass.
     */
    public function test_a_bare_page_is_refused_not_ready_with_located_defects_and_the_lane_stays_unfinished(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        $pages = new SiteSessions;
        $initial = $pages->initialize($id);
        app(SiteCharlotteScope::class)->within($id, new SiteSpendBudget('not-ready', 'lane-'.$id, 'claude-sonnet-5-5'), function () use ($row, $id, $initial, $pages): void {
            $session = app(Charlotte::class)->for(User::factory()->create())->tenant('flabs')->page('lane-'.$id)
                ->brief(['summary' => $row['brief']])->provider('anthropic')->model('claude-sonnet-5-5')->initialDocument($initial['doc'])->open();
            $tools = $session->tools();
            $bare = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_meta', 'patch' => ['title' => 'Bare draft']]], 'basedOn' => $initial['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($bare['isError'] ?? false);

            $refused = json_decode($tools->call('cms_finish', ['basedOn' => $bare['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertTrue($refused['isError']);
            $this->assertSame('not_ready', $refused['error']['code']);
            $this->assertSame($bare['revision'], $refused['revision']);
            $defects = $refused['error']['defects'];
            $codes = array_values(array_unique(array_column($defects, 'code')));
            $this->assertContains('meta_description', $codes);
            $this->assertContains('responsive_layout', $codes);
            $this->assertSame([], array_values(array_diff($codes, Checks::FINISH_GATES)), 'Only finish gates hold cms_finish back.');
            foreach ($defects as $defect) {
                $this->assertIsString($defect['node'] ?? null, json_encode($defect));
                $this->assertNotSame('', $defect['node'], json_encode($defect));
                $this->assertNotEmpty($defect['rule'] ?? null, json_encode($defect));
                $this->assertNotEmpty($defect['message'] ?? null, json_encode($defect));
            }
            $this->assertSame('meta.seo.description', collect($defects)->firstWhere('code', 'meta_description')['field']);
            $this->assertNull($session->state()['readyRevision'], 'A refused finish marks nothing ready.');
            $this->assertFalse($pages->finished($id));
            $this->assertFalse(DB::table('charlotte_events')->where('type', 'draft.ready')->exists());

            $ready = json_decode($tools->call('cms_apply', ['ops' => ReadyPageOps::ops('Ready draft'), 'basedOn' => $refused['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($ready['isError'] ?? false, json_encode($ready));
            $finished = json_decode($tools->call('cms_finish', ['basedOn' => $ready['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($finished['isError'] ?? false, json_encode($finished));
            $this->assertTrue($finished['ready'] ?? false);
            // Charlotte records the ready revision; the host's builder turns that
            // into a finished lane after the turn (SiteCharlotteBuilder), which the
            // native-handler test above covers end to end.
            $this->assertSame($ready['revision'], $session->state()['readyRevision']);
            $this->assertTrue(DB::table('charlotte_events')->where('type', 'draft.ready')->exists());
        });
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    public function test_staged_approval_and_stale_writes_preserve_the_shared_draft_and_cannot_publish_or_cross_lanes(): void
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        $pages = new SiteSessions;
        $initial = $pages->initialize($id);
        $scope = app(SiteCharlotteScope::class);
        $scope->within($id, new SiteSpendBudget('staged-fixture', 'lane-'.$id, 'claude-sonnet-5-5'), function () use ($row, $pages, $initial, $id, $scope): void {
            $session = app(Charlotte::class)->for(User::factory()->create())->tenant('flabs')->page('lane-'.$id)
                ->brief(['summary' => $row['brief']])->autonomy('approve_on_save')->provider('anthropic')->model('claude-sonnet-5-5')
                ->initialDocument($initial['doc'])->open();
            $tools = $session->tools();
            $answer = json_decode($tools->call('cms_apply', ['ops' => [['t' => 'set_meta', 'patch' => ['title' => 'Staged title']]], 'basedOn' => $initial['revision']]), true, flags: JSON_THROW_ON_ERROR);
            $this->assertFalse($answer['isError'] ?? false);
            $this->assertSame('Untitled', $pages->get($id)['doc']['meta']['title']);
            $proposal = DB::table('charlotte_proposals')->sole();
            $this->assertSame('accepted', $session->approve($proposal->id, 'test-owner')['state']);
            $accepted = $pages->get($id);
            $this->assertSame('Staged title', $accepted['doc']['meta']['title']);
            $pages->apply($id, [['t' => 'set_meta', 'patch' => ['title' => 'Human title']]], 'human', $accepted['revision']);
            try {
                $session->applyHuman([['t' => 'set_meta', 'patch' => ['title' => 'Stale overwrite']]], $accepted['revision'], 'test-owner');
                $this->fail('A stale Charlotte edit must preserve the newer human title.');
            } catch (PageSessionException $error) {
                $this->assertSame('surface_changed_under_you', $error->getErrorCode());
            }
            $session->applyHuman([['t' => 'set_meta', 'patch' => ['slug' => '/human']]], $pages->get($id)['revision'], 'test-owner');
            $this->assertSame('Human title', $pages->get($id)['doc']['meta']['title']);
            $this->assertSame('human', DB::table('site_page_events')->where('lane_id', $id)->latest('id')->value('actor'));
            try {
                $session->publish($pages->get($id)['revision'], 'test-owner');
                $this->fail('The lab must refuse publication.');
            } catch (SiteRefused $error) {
                $this->assertSame('publishing_disabled', $error->reason);
            }
            try {
                $scope->page('flabs', 'lane-'.($id + 1));
                $this->fail('A turn may not read another lane.');
            } catch (SiteRefused $error) {
                $this->assertSame('charlotte_scope_invalid', $error->reason);
            }
        });
        $this->assertDatabaseCount('spend_ledger', 0);
        $this->assertDatabaseCount('site_budget_calls', 0);
        $this->expectException(SiteRefused::class);
        $scope->lane();
    }
}
