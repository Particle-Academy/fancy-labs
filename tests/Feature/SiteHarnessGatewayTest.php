<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\HarnessSiteImprover;
use App\Lab\Sites\HarnessSiteModels;
use App\Lab\Sites\ReferencePages;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteReservationCharges;
use App\Lab\Sites\SiteReviewEvidence;
use App\Lab\Sites\SiteSessions;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Sites\SiteVerdict;
use App\Lab\Tests\LabTest;
use App\Lab\Tests\LabTests;
use App\Models\User;
use Charlotte\Laravel\RunTurn;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Tools\ToolRegistry;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\Support\ReadyPageOps;
use Tests\Support\SiteCaptureFixtures;
use Tests\TestCase;

final class SiteHarnessGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake()->except([RunTurn::class]);
        Http::preventStrayRequests();
    }

    private function lane(): array
    {
        $row = (new LabTests)->findBySlug('saas-landing-site');
        $run = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'model', 'model' => 'claude-sonnet-5-5']]);
        $id = $run['lanes'][0]['id'];
        (new SiteSessions)->initialize($id);

        return [$id, LabTest::fromRow($row)];
    }

    public function test_site_calls_use_direct_anthropic_even_when_the_workspace_default_is_openrouter(): void
    {
        [$id, $test] = $this->lane();
        config(['prism-harness.agent.provider' => 'openrouter']);
        $fake = Prism::fake([TextResponseFake::make()->withText('direct fixture')->withUsage(new Usage(1, 1, cost: 0.001))]);
        (new HarnessSiteModels)->build($id, $test, 'claude-sonnet-5-5', new SiteSpendBudget('direct-root', 'lane-'.$id, 'claude-sonnet-5-5'));
        $fake->assertCallCount(1);
        $fake->assertRequest(function (array $requests): void {
            $this->assertSame('anthropic', $requests[0]->provider());
        });
    }

    public function test_incomplete_stream_without_usage_fails_after_sdk_settles_the_reservation(): void
    {
        [$id, $test] = $this->lane();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        // These are real handler inputs, not a fake Usage invented by the host.
        foreach (['', "event: message_start\ndata: {\"type\":\"message_start\",\"message\":{\"id\":\"missing-usage\",\"model\":\"claude-sonnet-5-5\"}}\n\n"] as $i => $body) {
            [$id, $test] = $this->lane();
            Http::fake(['api.anthropic.test/*' => Http::response($body, 200, ['Content-Type' => 'text/event-stream'])]);
            try {
                (new HarnessSiteModels)->build($id, $test, 'claude-sonnet-5-5', new SiteSpendBudget('gateway-root-'.$i, 'lane-'.$id, 'claude-sonnet-5-5'));
                $this->fail('An incomplete provider stream must fail the build.');
            } catch (RuntimeException $error) {
                $this->assertSame('The site builder stream failed.', $error->getMessage());
            }
            $call = DB::table('site_budget_calls')->where('session', 'gateway-root-'.$i)->first();
            $this->assertGreaterThan(0, $call->reserved_micros);
            $this->assertSame($call->reserved_micros, $call->actual_micros);
            $usage = json_decode(DB::table('spend_ledger')->where('session', 'gateway-root-'.$i)->value('usage'), true);
            $this->assertSame('failed', $usage['outcome'], 'Provider errors must finish SDK settlement before the host propagates failure.');
            $this->assertEqualsWithDelta($call->actual_micros / 1_000_000, SiteReservationCharges::forSession('gateway-root-'.$i)['provider_error_usd'], 0.000001);
        }
        $this->assertDatabaseCount('spend_ledger', 2);
        foreach (DB::table('spend_ledger')->get() as $bill) {
            $usage = json_decode($bill->usage, true);
            $this->assertGreaterThan(0, $bill->cost_usd);
            $this->assertFalse($usage['usage_known']);
            $this->assertSame('interrupted_stream_reserved_maximum', $usage['settlement']);
            $this->assertTrue($usage['cost_estimated']);
        }
    }

    public function test_real_anthropic_handler_executes_cms_and_sdk_continuations_with_http_stubbed(): void
    {
        [$id, $test] = $this->lane();
        [$other] = $this->lane();
        config(['prism.providers.anthropic.api_key' => 'offline-fixture', 'prism.providers.anthropic.url' => 'https://api.anthropic.test/v1']);
        $calls = 0;
        Http::fake(function ($request) use (&$calls, $id) {
            $this->assertSame('https://api.anthropic.test/v1/messages', $request->url());
            $this->assertSame(1, DB::table('site_budget_calls')->whereNull('actual_micros')->count(), 'Durable admission precedes every HTTP crossing.');
            $calls++;
            $revision = (new SiteSessions)->get($id)['revision'];
            [$tool, $arguments] = match ($calls) {
                1 => ['cms_get', (object) []],
                // Charlotte 0.4.0 refuses cms_finish on a bare page (not_ready), so
                // the handler builds a page that clears every finish gate.
                2 => ['cms_apply', ['ops' => ReadyPageOps::ops('Native handler page'), 'basedOn' => $revision]],
                3 => ['cms_finish', ['basedOn' => $revision]],
                4 => [null, null],
                default => throw new RuntimeException('Unexpected provider retry.'),
            };
            $block = $tool === null ? ['type' => 'text', 'text' => ''] : ['type' => 'tool_use', 'id' => 'tool-'.$calls, 'name' => $tool, 'input' => (object) []];
            $delta = $tool === null ? ['type' => 'text_delta', 'text' => 'Finished.'] : ['type' => 'input_json_delta', 'partial_json' => json_encode($arguments, JSON_THROW_ON_ERROR)];
            $events = [
                ['type' => 'message_start', 'message' => ['id' => 'msg-'.$calls, 'model' => 'claude-sonnet-5-5', 'usage' => ['input_tokens' => 10, 'output_tokens' => 0]]],
                ['type' => 'content_block_start', 'index' => 0, 'content_block' => $block],
                ['type' => 'content_block_delta', 'index' => 0, 'delta' => $delta],
                ['type' => 'content_block_stop', 'index' => 0],
                ['type' => 'message_delta', 'delta' => ['stop_reason' => $tool === null ? 'end_turn' : 'tool_use'], 'usage' => ['output_tokens' => 2]],
                ['type' => 'message_stop'],
            ];
            $sse = implode('', array_map(static fn (array $event): string => 'event: '.$event['type']."\ndata: ".json_encode($event, JSON_THROW_ON_ERROR)."\n\n", $events));

            return Http::response($sse, 200, ['Content-Type' => 'text/event-stream']);
        });
        $log = RunLog::start('native-gateway');
        (new HarnessSiteModels)->build($id, $test, 'claude-sonnet-5-5', new SiteSpendBudget('gateway-root', 'lane-'.$id, 'claude-sonnet-5-5'), log: $log);
        $this->assertSame(4, $calls);
        Http::assertSentCount(4);
        $this->assertSame('Native handler page', (new SiteSessions)->get($id)['doc']['meta']['title']);
        $this->assertTrue((new SiteSessions)->finished($id));
        $this->assertSame('Untitled', (new SiteSessions)->get($other)['doc']['meta']['title']);
        $this->assertFalse((new SiteSessions)->finished($other));
        $this->assertDatabaseCount('site_budget_calls', 4);
        $this->assertDatabaseCount('spend_ledger', 4);
        $this->assertSame(0, DB::table('site_budget_calls')->whereNull('actual_micros')->count());
        $this->assertSame(['cms_get', 'cms_apply', 'cms_finish'], array_column(array_values(array_filter($log->entries(), static fn ($entry): bool => $entry['type'] === 'tool_call')), 'tool'));
    }

    public function test_production_builder_uses_sdk_stream_and_only_its_own_native_cms_tools(): void
    {
        [$id, $test] = $this->lane();
        [$other] = $this->lane();
        $fake = Prism::fake([TextResponseFake::make()->withText('builder-only transcript')->withUsage(new Usage(10, 20, cost: 0.001))]);
        $log = RunLog::start('gateway');
        $usage = (new HarnessSiteModels)->build($id, $test, 'claude-sonnet-5-5',
            new SiteSpendBudget('gateway-root', 'lane-'.$id, 'claude-sonnet-5-5'), 'Keep the human headline.', $log);
        $this->assertTrue(HarnessSiteModels::ready());
        $this->assertSame(20, $usage['completion_tokens']);
        $fake->assertCallCount(1);
        $fake->assertRequest(function (array $requests) use ($id, $other): void {
            $request = $requests[0];
            $tools = [];
            foreach ($request->tools() as $tool) {
                $tools[$tool->name()] = $tool;
            }
            $names = array_keys($tools);
            sort($names);
            $this->assertSame(['charlotte_brief', 'cms_apply', 'cms_assets', 'cms_changes_since', 'cms_check', 'cms_describe', 'cms_finish', 'cms_get', 'cms_icons', 'cms_island_schema'], $names);
            $this->assertSame('anthropic', $request->provider());
            $this->assertSame('claude-sonnet-5-5', $request->model());
            $this->assertSame(4096, $request->maxTokens());
            $this->assertStringContainsString('Keep the human headline.', $request->messages()[0]->text());
            // This fake returned text without running tools. The native-handler
            // contract test exercises writes while the host turn scope is active.
            $this->assertSame('Untitled', (new SiteSessions)->get($id)['doc']['meta']['title']);
            $this->assertSame('Untitled', (new SiteSessions)->get($other)['doc']['meta']['title']);
            $this->assertFalse((new SiteSessions)->finished($id));
            $this->assertFalse((new SiteSessions)->finished($other));
        });
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertSame('site_build', DB::table('spend_ledger')->value('purpose'));
        $this->assertContains('thought', array_column($log->entries(), 'type'));
    }

    public function test_review_is_fresh_structured_three_image_run_without_builder_history_or_tools(): void
    {
        [$id, $test] = $this->lane();
        $answer = ['scores' => array_fill_keys(array_keys(SiteVerdict::WEIGHTS), 90),
            'gates' => array_fill_keys(SiteVerdict::GATES, false), 'defects' => [], 'summary' => 'Fixture review.'];
        $fake = Prism::fake([
            TextResponseFake::make()->withText('BUILDER_PRIVATE_TRANSCRIPT')->withUsage(new Usage(1, 1, cost: 0.001)),
            StructuredResponseFake::make()->withStructured($answer)->withText(json_encode($answer))->withUsage(new Usage(10, 20, cost: 0.002)),
        ]);
        $gateway = new HarnessSiteModels;
        $gateway->build($id, $test, 'claude-sonnet-5-5', new SiteSpendBudget('gateway-root', 'lane-'.$id, 'claude-sonnet-5-5'));
        $evidence = new SiteReviewEvidence(ReferencePages::premium(), SiteCaptureFixtures::pages());
        $verdict = $gateway->review($id, $test, $evidence, 'claude-sonnet-5-5',
            new SiteSpendBudget('gateway-root', 'lane-'.$id, 'claude-sonnet-5-5', 'site_review'));
        $this->assertSame(90.0, $verdict->score());
        $fake->assertCallCount(2);
        $fake->assertRequest(function (array $requests): void {
            $review = $requests[1];
            $this->assertNull($review->providerOptions('effort'));
            $this->assertSame([], $review->tools());
            $this->assertCount(1, $review->messages());
            $this->assertCount(3, $review->messages()[0]->images());
            $this->assertStringNotContainsString('BUILDER_PRIVATE_TRANSCRIPT', $review->messages()[0]->text());
        });
        $this->assertDatabaseCount('spend_ledger', 2);
        $this->assertEqualsWithDelta(0.003, DB::table('spend_ledger')->sum('cost_usd'), 0.000001);
        $this->assertSame(['site_build', 'site_review'], DB::table('spend_ledger')->orderBy('id')->pluck('purpose')->all());
    }

    public function test_improver_uses_one_structured_tool_free_call_with_supplied_development_only(): void
    {
        $answer = ['kind' => 'capability_gap', 'evidence_lane_ids' => [123], 'rationale' => 'Development defect.',
            'source_quote' => '', 'replacement' => '', 'capability_gap' => 'One missing capability.'];
        $fake = Prism::fake([StructuredResponseFake::make()->withStructured($answer)->withText(json_encode($answer))->withUsage(new Usage(10, 20, cost: 0.001))]);
        $result = (new HarnessSiteImprover)->propose('Published guide.', ['operations' => []], [['lane_id' => 123, 'defects' => ['Development only.']]],
            'claude-sonnet-5-5', new SiteSpendBudget('gateway-root', 'rsi-improve:1:1', 'claude-sonnet-5-5', 'site_improve'));
        $this->assertSame($answer, $result);
        $fake->assertCallCount(1);
        $fake->assertRequest(function (array $requests): void {
            $this->assertSame([], $requests[0]->tools());
            $this->assertCount(1, $requests[0]->messages());
            $this->assertStringContainsString('Development only.', $requests[0]->messages()[0]->text());
            $this->assertStringContainsString('Published guide.', $requests[0]->messages()[0]->text());
        });
        $this->assertDatabaseCount('spend_ledger', 1);
        $this->assertSame('site_improve', DB::table('spend_ledger')->value('purpose'));
    }

    public function test_gateway_refuses_a_model_or_page_account_mismatch_before_provider(): void
    {
        [$id, $test] = $this->lane();
        $fake = Prism::fake();
        try {
            (new HarnessSiteModels)->build($id, $test, 'claude-sonnet-5-5',
                new SiteSpendBudget('gateway-root', 'lane-other', 'claude-sonnet-5-5', 'site_review'));
            $this->fail('Mismatched account should refuse.');
        } catch (SiteBudgetRefused $error) {
            $this->assertSame('budget_account_mismatch', $error->code());
        }
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('site_budget_calls', 0);
    }

    public function test_cms_tools_are_not_resolved_for_other_modes_scopes_or_participants(): void
    {
        $user = User::factory()->create();
        $session = PrismHarness::session($user, 'sites-lab-build:1:'.str_repeat('a', 24))->usingMode('site_builder');
        $this->assertSame([], app(ToolRegistry::class)->resolve(['cms_get'], $session));
        $owner = User::factory()->create(['email' => 'lab@flabs.local']);
        $wrongScope = PrismHarness::session($owner, 'other')->usingMode('site_builder');
        $wrongMode = PrismHarness::session($owner, 'sites-lab-build:1:'.str_repeat('b', 24))->usingMode('site_reviewer');
        $this->assertSame([], app(ToolRegistry::class)->resolve(['cms_get'], $wrongScope));
        $this->assertSame([], app(ToolRegistry::class)->resolve(['cms_get'], $wrongMode));
    }
}
