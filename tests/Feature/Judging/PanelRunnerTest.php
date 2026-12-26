<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Checklist\ChecklistStore;
use App\Lab\Judging\Panel\HarnessJudgeGateway;
use App\Lab\Judging\Panel\JudgeAnswer;
use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\JudgePrompt;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Panel\RecordedJudgeGateway;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\Judging\Scoring\PanelRunner;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\StructuredResponseFake;
use Prism\Prism\ValueObjects\Usage;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class PanelRunnerTest extends TestCase
{
    use RefreshDatabase;

    private const BRIEF = 'saas-landing-kit-v1';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        config(['judging.artifacts_root' => sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4))]);
        config(['judging.judges' => [
            'a1' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
            'o1' => ['provider' => 'openai', 'model' => 'gpt-test-mini', 'family' => 'openai', 'temperature' => 0.0, 'max_tokens' => 512],
            'g1' => ['provider' => 'gemini', 'model' => 'gemini-test-flash', 'family' => 'google', 'temperature' => 0.0, 'max_tokens' => 512],
        ]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) config('judging.artifacts_root'));
        parent::tearDown();
    }

    private function laneWithAHistory(): int
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug(self::BRIEF);
        $laneId = (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks')['lanes'][0]['id'];
        // Everything a judge must never see: the builder's transcript and DONE message.
        DB::table('lab_lane_activities')->insert(['lane_id' => $laneId, 'kind' => 'turn', 'summary' => 'BUILDER_TRANSCRIPT_MARKER: I think the hero is great',
            'detail' => json_encode(['done' => 'DONE_MESSAGE_MARKER: all pages built, quality is excellent']), 'level' => 'info', 'created_at' => now()]);
        DB::table('lab_lanes')->where('id', $laneId)->update(['status' => 'clean', 'report' => json_encode(['transcript' => 'BUILDER_TRANSCRIPT_MARKER', 'done' => 'DONE_MESSAGE_MARKER'])]);

        return $laneId;
    }

    private function point(?int $laneId = null): array
    {
        $site = KitReferenceSites::site(KitBriefs::find(self::BRIEF));

        return (new ScoringPoints(new FakeSiteCollector))->create(self::BRIEF, $site, $laneId === null ? ['kind' => 'reference'] : ['kind' => 'lane', 'lane_id' => $laneId, 'round' => 0]);
    }

    private function panel(): Panel
    {
        return Panel::resolve(['a1', 'o1', 'g1'], builderModel: null);
    }

    public function test_every_judge_call_is_sanitary_and_a_second_pass_sees_exactly_what_the_first_saw(): void
    {
        $point = $this->point($this->laneWithAHistory());
        $first = new FakeJudgeGateway(fn ($call) => 0.75);
        (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => $first, 'repeats' => 1]);
        $second = new FakeJudgeGateway(fn ($call) => 0.25);
        (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => $second, 'repeats' => 1]);

        $this->assertNotEmpty($first->calls);
        foreach ([...$first->calls, ...$second->calls] as $call) {
            foreach (['BUILDER_TRANSCRIPT_MARKER', 'DONE_MESSAGE_MARKER', 'fixture reason', 'fixture items', 'gpt-test-mini', 'claude-haiku', 'gemini-test'] as $leak) {
                $this->assertStringNotContainsString($leak, $call->prompt, "a judge prompt leaked '{$leak}'");
            }
            $evidence = substr($call->prompt, strpos($call->prompt, 'GATE RESULTS'));
            $this->assertStringNotContainsString('score', strtolower($evidence), 'no score of any kind is in the evidence');
        }
        // Same input bytes, same prompt hash: nothing from the first pass (its scores,
        // its reasons) reached the second.
        $this->assertSame(array_map(fn ($c) => $c->promptHash, $first->calls), array_map(fn ($c) => $c->promptHash, $second->calls));
        // Two passes, independent results.
        $this->assertSame(2, DB::table('judging_results')->count());
    }

    public function test_one_criterion_per_call_and_every_unit_and_variant_is_covered(): void
    {
        $point = $this->point();
        $fake = new FakeJudgeGateway;
        $run = (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => $fake, 'repeats' => 2]);

        // 5 per-route criteria x 4 routes + 3 site criteria + C1 = 24 per judge, variant and repeat.
        $this->assertSame(24 * 3 * 2 * 2, $run['calls']);
        $this->assertSame(24 * 3 * 2 * 2, count($fake->calls));
        foreach ($fake->calls as $call) {
            $this->assertSame(1, substr_count($call->prompt, 'CRITERION '), 'one criterion per call');
            $this->assertSame([0, 1], array_values(array_unique(array_map(fn ($c) => $c->repeat, array_filter($fake->calls, fn ($c) => $c->criterion === $call->criterion && $c->unit === $call->unit && $c->judge->id === $call->judge->id && $c->variant === $call->variant)))));
        }
        $route = array_values(array_filter($fake->calls, fn ($c) => $c->criterion === 'C5' && $c->unit === '/pricing'))[0];
        $this->assertSame(['capture//pricing/375', 'capture//pricing/768', 'capture//pricing/1280'], $route->images);
        $c8 = array_values(array_filter($fake->calls, fn ($c) => $c->criterion === 'C8'))[0];
        $this->assertContains('interaction/'.$c8->unit.'/hover', $c8->images);
    }

    /**
     * Prism, 2026-11-12: provider caching works on an identical PREFIX, so the
     * rubric text and the constant instructions come first and byte-identical;
     * everything about the site comes after.
     */
    public function test_the_rubric_prefix_is_first_and_identical_across_pages_and_sites(): void
    {
        $fake = new FakeJudgeGateway;
        foreach ([$this->point(), $this->point()] as $point) {
            (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => $fake,
                'repeats' => 1, 'variants' => ['anchored'], 'criteria' => ['C6']]);
        }
        $prefixes = array_values(array_unique(array_map(fn ($c) => strstr($c->prompt, "\n\nUNIT:", true), $fake->calls)));
        $this->assertCount(1, $prefixes, 'one prefix for every page of both sites');
        $this->assertStringStartsWith('RUBRIC site-quality v1 (anchored), CRITERION C6', $prefixes[0]);
        $this->assertStringContainsString('Cite artifacts ONLY by the ids listed under VALID ARTIFACT IDS', $prefixes[0]);
        $this->assertStringNotContainsString('Ledgerline', $prefixes[0]);
    }

    public function test_each_score_is_logged_with_every_field_and_the_log_is_append_only(): void
    {
        $point = $this->point();
        $run = (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => new FakeJudgeGateway, 'repeats' => 1]);
        $row = DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('criterion_id', 'C3')->first();
        foreach (['judge_model_id', 'judge_provider', 'judge_family', 'rubric_id', 'rubric_version', 'rubric_variant', 'rubric_digest', 'prompt_template_id',
            'prompt_hash', 'input_artifact_hashes', 'repeat_index', 'input_tokens', 'output_tokens', 'cost_usd', 'latency_ms', 'checklist_digest', 'scale', 'rationale', 'evidence_refs'] as $field) {
            $this->assertNotNull($row->{$field}, $field);
        }
        $this->assertSame('site-quality', $row->rubric_id);
        // Both model ids (Prism, 2026-11-12): the requested id is the comparable
        // identity; the returned meta->model is kept as the provider said it.
        $this->assertSame('claude-haiku-5-5', DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('judge_id', 'a1')->value('judge_model_id'));
        $this->assertSame('claude-haiku-5-5-fake', DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('judge_id', 'a1')->value('judge_model_returned'));
        $this->assertSame(7, (int) $row->cache_read_tokens);
        $this->assertSame(3, (int) $row->cache_write_tokens);
        $this->assertSame('model_line', json_decode(DB::table('judging_passes')->where('id', $run['pass_id'])->value('family_rule'), true)['granularity']);
        $this->assertSame(64, strlen($row->prompt_hash));
        $hashes = json_decode($row->input_artifact_hashes, true);
        $this->assertArrayHasKey('gates.json', $hashes);
        $this->assertArrayHasKey('capture/'.$row->unit.'/375', $hashes);
        $this->assertArrayHasKey('rubric', $hashes);

        try {
            DB::table('judging_scores')->where('id', $row->id)->update(['score' => 1]);
            $this->fail('A score must not be editable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        try {
            DB::table('judging_scores')->where('id', $row->id)->delete();
            $this->fail('A score must not be deletable.');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
    }

    public function test_the_result_is_the_panel_median_with_alpha_and_q(): void
    {
        $point = $this->point();
        // a1 harsh, o1 and g1 agree: the median follows the majority.
        $policy = fn ($call) => $call->judge->id === 'a1' ? 0.25 : 0.75;
        $result = (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => new FakeJudgeGateway($policy), 'repeats' => 1])['result'];
        $this->assertSame(0.75, $result['criteria']['C3']['score']);
        $this->assertSame('DONE', $result['verdict']);
        $this->assertNotNull($result['q']);
        $this->assertArrayHasKey('alpha', $result['criteria']['C3']);
        $this->assertSame(1.0, $result['criteria']['C1']['score'], 'every executable item passed and every judged item was voted pass');
    }

    public function test_an_answer_outside_the_schema_or_without_evidence_is_logged_as_an_error_and_not_counted(): void
    {
        $point = $this->point();
        $gateway = new RecordedJudgeGateway([]);
        $run = (new PanelRunner)->run($point['id'], ['panel' => $this->panel(), 'gateway' => $gateway, 'repeats' => 1]);
        $this->assertSame(0, DB::table('judging_scores')->where('pass_id', $run['pass_id'])->whereNull('error')->count(), 'a replay never invents a score');
        $this->assertContains('C3', $run['result']['params']['excluded']);
    }

    public function test_a_paid_gateway_is_refused_without_an_owner_approval_before_anything_is_called(): void
    {
        $point = $this->point();
        $fake = Prism::fake([]);
        foreach ([[null, null, null], ['q_8f0358c6', null, 1.0], ['q_8f0358c6', 'msg_abc123', null], ['q_8f0358c6', 'msg_abc123', 50.0], ['not-an-id', 'msg_abc123', 1.0]] as [$q, $a, $cap]) {
            try {
                (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => new HarnessJudgeGateway,
                    'repeats' => 1, 'variants' => ['anchored'], 'approval' => $q, 'answer' => $a, 'cap' => $cap]);
                $this->fail('A paid pass without a full approval must be refused.');
            } catch (PanelRefused $e) {
                $this->assertStringContainsString('Refused', $e->getMessage());
            }
        }
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('judging_passes', 0);
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    public function test_a_pass_estimated_over_its_cap_is_refused_before_its_first_call(): void
    {
        $point = $this->point();
        $fake = Prism::fake([]);
        try {
            (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => new HarnessJudgeGateway,
                'repeats' => 3, 'approval' => 'q_00aa11bb', 'answer' => 'msg_xyz123', 'cap' => 0.01]);
            $this->fail('An over-cap pass must be refused.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('over the approved cap', $e->getMessage());
        }
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('spend_ledger', 0);
    }

    public function test_an_approved_paid_pass_runs_through_the_harness_and_the_spend_ledger_with_fresh_sessions(): void
    {
        $point = $this->point();
        // Call order: C1 (itemized), then C3 x4 routes, C4, C5 x4, C6 x4, C7, C8 x4, C9 x4, C11.
        $judged = array_values(array_filter((new ChecklistStore)->current(self::BRIEF)['items'], fn ($i) => $i['kind'] === 'judged'));
        $responses = [];
        $item = ['items' => array_map(fn ($i) => ['id' => $i['id'], 'verdict' => 'pass', 'reason' => 'seen on the home capture'], $judged), 'reason' => 'all present', 'evidence' => ['gates']];
        $responses[] = StructuredResponseFake::make()->withStructured($item)->withText(json_encode($item))->withUsage(new Usage(2000, 100));
        for ($i = 0; $i < 23; $i++) {
            $answer = ['score' => '0.75', 'reason' => 'clear hierarchy', 'evidence' => ['gates']];
            $responses[] = StructuredResponseFake::make()->withStructured($answer)->withText(json_encode($answer))->withUsage(new Usage(2000, 100, cacheWriteInputTokens: 0, cacheReadInputTokens: 11));
        }
        $fake = Prism::fake($responses);

        // A ForceTheQuestion id may be a UUID (q_cff09788-34c4-...): accepted.
        $run = (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => new HarnessJudgeGateway,
            'repeats' => 1, 'variants' => ['anchored'], 'approval' => 'q_8f0358c6-34c4-432a-ac39-d7c9944c0765', 'answer' => 'msg_00000002-0000-4000-8000-000000000002', 'cap' => 2.0]);

        $fake->assertCallCount(24);
        $this->assertSame(11, (int) DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('criterion_id', 'C3')->value('cache_read_tokens'));
        $fake->assertRequest(function (array $requests): void {
            foreach ($requests as $request) {
                $this->assertSame([], $request->tools());
                $this->assertCount(1, $request->messages(), 'a fresh context: one message, no history');
            }
        });
        $this->assertSame('finished', $run['state']);
        $this->assertSame(24, DB::table('spend_ledger')->where('session', 'judging-pass-'.$run['pass_id'])->where('purpose', 'site_judge')->count());
        $this->assertGreaterThan(0, $run['spent_usd']);
        $this->assertEqualsWithDelta($run['spent_usd'], (float) DB::table('judging_scores')->where('pass_id', $run['pass_id'])->sum('cost_usd'), 0.00001);
        $this->assertSame(0, DB::table('judging_scores')->where('pass_id', $run['pass_id'])->whereNotNull('error')->count());
        $this->assertDatabaseHas('judging_passes', ['id' => $run['pass_id'], 'approval_question' => 'q_8f0358c6-34c4-432a-ac39-d7c9944c0765', 'approval_answer' => 'msg_00000002-0000-4000-8000-000000000002']);

        // The same approval cannot authorise a second run.
        $this->expectException(PanelRefused::class);
        (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => new HarnessJudgeGateway,
            'repeats' => 1, 'variants' => ['anchored'], 'approval' => 'q_8f0358c6-34c4-432a-ac39-d7c9944c0765', 'answer' => 'msg_00000002-0000-4000-8000-000000000002', 'cap' => 2.0]);
    }

    public function test_a_calibration_pass_can_be_restricted_to_the_criteria_its_defects_exercise(): void
    {
        $point = $this->point();
        $fake = new FakeJudgeGateway;
        $run = (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => $fake,
            'repeats' => 1, 'variants' => ['anchored'], 'criteria' => ['C6', 'C7']]);
        // C6 per route (4) + C7 once for the site.
        $this->assertSame(5, $run['calls']);
        $this->assertSame(['C6', 'C7'], array_values(array_unique(array_map(fn ($c) => $c->criterion, $fake->calls))));

        $this->expectException(PanelRefused::class);
        (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => $fake, 'criteria' => ['C2']]);
    }

    /**
     * Found on the first paid run (2026-11-12): the provider answered 401 to
     * every call and the pass kept calling, each failure booked in the ledger at
     * its reserved maximum. An authentication failure stops the pass at once.
     */
    public function test_a_provider_authentication_failure_stops_the_pass_at_the_first_call(): void
    {
        $point = $this->point();
        $gateway = new class implements JudgeGateway
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'fake';
            }

            public function spends(): bool
            {
                return false;
            }

            public function answer(JudgeCall $call, array $account): JudgeAnswer
            {
                $this->calls++;
                throw new \RuntimeException('Anthropic Error [401]: authentication_error - invalid x-api-key');
            }
        };
        $run = (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => $gateway, 'repeats' => 2, 'criteria' => ['C6']]);
        $this->assertSame(1, $gateway->calls);
        $this->assertSame('stopped_auth', $run['state']);
        // Every state fits its varchar(16) column: Postgres enforces it, the SQLite tests do not.
        $this->assertLessThanOrEqual(16, strlen($run['state']));
        $this->assertDatabaseHas('judging_passes', ['id' => $run['pass_id'], 'state' => 'stopped_auth']);
    }

    /**
     * Measured on the paid calibration (2026-11-12): Haiku and Opus cited
     * "ARTIFACT html//signup", copying the label the prompt prints before a text
     * artifact. It names a given artifact unambiguously and is accepted, as the
     * bare name. Anything that is not a given artifact is still refused, and the
     * raw answer of every rejected call is kept.
     */
    public function test_a_citation_carrying_the_prompts_artifact_label_is_the_artifact(): void
    {
        // The "ARTIFACT <name>" label exists only in template v1, which calibrations 1 to 4 used.
        config(['judging.prompt_template' => 'site-judge/v1']);
        $point = $this->point();
        $gateway = new class implements JudgeGateway
        {
            public function name(): string
            {
                return 'fake';
            }

            public function spends(): bool
            {
                return false;
            }

            public function answer(JudgeCall $call, array $account): JudgeAnswer
            {
                $evidence = $call->repeat === 0 ? ['ARTIFACT html/'.$call->unit, $call->images[0]] : ['html/'.$call->unit.'/invented'];

                return new JudgeAnswer(['score' => '0.75', 'reason' => 'r', 'evidence' => $evidence], 10, 5, 0.0, 1, 'm');
            }
        };
        $run = (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'purpose' => 'calibrate', 'gateway' => $gateway,
            'repeats' => 2, 'variants' => ['anchored'], 'criteria' => ['C6']]);
        $ok = DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('repeat_index', 0)->get();
        $this->assertCount(4, $ok);
        $this->assertSame(0, $ok->whereNotNull('error')->count());
        $this->assertSame('html//', json_decode($ok->firstWhere('unit', '/')->evidence_refs, true)[0], 'stored as the bare artifact name');

        $bad = DB::table('judging_scores')->where('pass_id', $run['pass_id'])->where('repeat_index', 1)->first();
        $this->assertStringContainsString('cites an artifact it was not given', $bad->error);
        $this->assertSame(['html///invented'], json_decode($bad->raw_answer, true)['evidence'], 'a rejected answer is kept for audit');
    }

    /**
     * Found in calibration 4 (2026-11-12): a run killed mid-call left a reservation
     * that expired during the next call, and its settlement (at its reserved
     * maximum) was credited to that call, inflating Haiku's cost per call 3.5x.
     * A call's cost is its own priced settlement only.
     */
    public function test_an_expired_reservation_settled_during_a_call_is_not_that_calls_cost(): void
    {
        $point = $this->point();
        $session = 'judging-cal-test';
        DB::table('site_budget_sessions')->insertOrIgnore(['session' => $session, 'created_at' => now()]);
        DB::table('site_budget_calls')->insert(['id' => (string) Str::uuid(), 'session' => $session, 'subject' => 'point-'.$point['id'],
            'model' => 'claude-opus-5-5', 'purpose' => 'site_judge', 'reserved_micros' => 140000, 'created_at' => now()->subHour(), 'call_key' => 'stale']);
        $answer = ['score' => '0.75', 'reason' => 'r', 'evidence' => ['gates']];
        Prism::fake([StructuredResponseFake::make()->withStructured($answer)->withText(json_encode($answer))->withUsage(new Usage(2000, 100))]);
        $call = JudgePrompt::render(JudgeSpec::find('a1'), (new RubricCatalog)->get('site-quality', 'anchored'), 'C6', '/',
            (new ChangeRequests)->target(self::BRIEF, null, 0), (new ScoringPoints)->pack($point), (new ScoringPoints)->inspection($point), 0);

        $a = (new HarnessJudgeGateway)->answer($call, ['ledger_session' => $session, 'subject' => 'point-'.$point['id']]);

        $own = (float) DB::table('spend_ledger')->where('session', $session)->where('model', 'claude-haiku-5-5')->sum('cost_usd');
        $this->assertGreaterThan(0, $own);
        $this->assertEqualsWithDelta($own, $a->costUsd, 0.000001, 'only the call\'s own settlement');
        $this->assertEqualsWithDelta(0.14, (float) DB::table('spend_ledger')->where('session', $session)->where('model', 'claude-opus-5-5')->sum('cost_usd'), 0.000001, 'the stale reservation is still billed, to itself');
    }

    public function test_a_scoring_pass_needs_a_valid_panel(): void
    {
        $point = $this->point();
        $this->expectException(PanelRefused::class);
        (new PanelRunner)->run($point['id'], ['judges' => [JudgeSpec::find('a1')], 'gateway' => new FakeJudgeGateway]);
    }
}
