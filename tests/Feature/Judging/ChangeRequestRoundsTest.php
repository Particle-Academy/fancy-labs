<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rounds\RoundScorer;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use App\Lab\Lanes\LabRuns;
use App\Lab\Tests\LabTests;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class ChangeRequestRoundsTest extends TestCase
{
    use RefreshDatabase;

    private const BRIEF = 'saas-landing-kit-v1';

    private const REQUEST = "Please add a line under the pricing tabs: \"Annual billing saves 2 months.\"\nAnd make the copy on the signup page warmer.";

    protected function setUp(): void
    {
        parent::setUp();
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

    private function lane(): int
    {
        Queue::fake();
        $row = (new LabTests)->findBySlug(self::BRIEF);

        return (new LabRuns)->adhoc($row['id'], [['runtime' => 'php', 'builder' => 'reference', 'reference' => 'kit-v1']], reviewPolicy: 'checks')['lanes'][0]['id'];
    }

    private function collect(int $laneId, int $round, ?FakeSiteCollector $collector = null): array
    {
        return (new ScoringPoints($collector ?? new FakeSiteCollector))->create(self::BRIEF, KitReferenceSites::site(KitBriefs::find(self::BRIEF)), ['kind' => 'lane', 'lane_id' => $laneId, 'round' => $round]);
    }

    private function items(): array
    {
        return [
            ['text' => 'The pricing page says "Annual billing saves 2 months."', 'targets' => ['C6'], 'predicate' => ['type' => 'text_present', 'route' => '/pricing', 'text' => 'Annual billing saves 2 months.']],
            ['text' => 'The signup copy is warmer.', 'targets' => ['C6', 'C7']],
        ];
    }

    private function panel(): Panel
    {
        return Panel::resolve(['a1', 'o1', 'g1'], builderModel: null);
    }

    public function test_a_request_is_stored_verbatim_with_its_items_and_cannot_be_edited(): void
    {
        $lane = $this->lane();
        $this->collect($lane, 0);
        $cr = (new ChangeRequests)->submit($lane, 1, 'agent', 'tester-agent', self::REQUEST, $this->items());

        $this->assertSame(self::REQUEST, $cr['text']);
        $this->assertSame(hash('sha256', self::REQUEST), $cr['text_sha256']);
        $this->assertSame(['cr1:1', 'cr1:2'], array_column($cr['items'], 'id'));
        $this->assertSame(['executable', 'judged'], array_column($cr['items'], 'kind'));

        $this->expectException(QueryException::class);
        DB::table('judging_change_requests')->where('lane_id', $lane)->update(['text' => 'rewritten']);
    }

    public function test_at_most_two_rounds_in_order_each_from_a_done_point(): void
    {
        $lane = $this->lane();
        $crs = new ChangeRequests;
        try {
            $crs->submit($lane, 1, 'human', 'owner', 'x', $this->items());
            $this->fail('Round 1 needs a round-0 point.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('no scoring point', $e->getMessage());
        }
        $this->collect($lane, 0);
        try {
            $crs->submit($lane, 2, 'human', 'owner', 'x', $this->items());
            $this->fail('Round 2 cannot come before round 1.');
        } catch (RuntimeException) {
        }
        $crs->submit($lane, 1, 'human', 'owner', 'x', $this->items());
        try {
            $crs->submit($lane, 1, 'human', 'owner', 'again', $this->items());
            $this->fail('A round is submitted once.');
        } catch (RuntimeException) {
        }
        $this->expectException(InvalidArgumentException::class);
        $crs->submit($lane, 3, 'human', 'owner', 'x', $this->items());
    }

    public function test_a_request_on_a_site_that_is_not_done_is_refused(): void
    {
        $lane = $this->lane();
        $this->collect($lane, 0, new FakeSiteCollector(function (array &$e): void {
            $e['measures']['routes'][1]['landmarks']['footer'] = '<footer></footer>';
        }));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not DONE');
        (new ChangeRequests)->submit($lane, 1, 'human', 'owner', 'x', $this->items());
    }

    public function test_a_satisfied_request_with_no_side_effect_moves_toward_the_target(): void
    {
        $lane = $this->lane();
        $this->collect($lane, 0);
        (new ChangeRequests)->submit($lane, 1, 'agent', 'tester-agent', self::REQUEST, $this->items());
        // The builder continued: the line is now on the site.
        $this->collect($lane, 1, new FakeSiteCollector(null, 'Annual billing saves 2 months.'));

        // Judges see the warmer copy on the new site only: the judged item passes there.
        $judge = new FakeJudgeGateway(fn ($call) => $call->itemized ? (str_contains($call->prompt, 'Annual billing saves 2 months') ? 'pass' : 'fail') : 0.75);
        $result = (new RoundScorer)->score($lane, 1, ['panel' => $this->panel(), 'gateway' => $judge, 'repeats' => 2]);

        $this->assertSame(1.0, $result['sat']);
        $this->assertSame([], $result['regressions']['gates']);
        $this->assertSame(0, $result['regressions']['total']);
        $this->assertGreaterThan(0, $result['m']);
        $this->assertSame('TOWARD', $result['verdict']);
        $this->assertSame(0.0, $result['eps_m'], 'identical repeats: no movement noise');
        $this->assertArrayHasKey(0, $result['trajectory']);
        $this->assertArrayHasKey(1, $result['trajectory']);
        $this->assertDatabaseHas('judging_round_results', ['lane_id' => $lane, 'round' => 1, 'verdict' => 'TOWARD']);
        $stored = json_decode(DB::table('judging_round_results')->where('lane_id', $lane)->value('params'), true);
        $this->assertSame(0.5, $stored['mu']);
        $this->assertSame(1.0, $stored['lambda']);
        $this->assertSame(hash('sha256', self::REQUEST), $stored['change_request_sha256']);
    }

    public function test_a_fix_that_breaks_a_gate_moves_away(): void
    {
        $lane = $this->lane();
        $this->collect($lane, 0);
        (new ChangeRequests)->submit($lane, 1, 'human', 'owner', self::REQUEST, $this->items());
        $this->collect($lane, 1, new FakeSiteCollector(function (array &$e): void {
            $e['inspection']['pages'][0]['checks']['console']['errors'][] = 'Uncaught Error: broke while adding the line';
        }, 'Annual billing saves 2 months.'));

        $result = (new RoundScorer)->score($lane, 1, ['panel' => $this->panel(), 'gateway' => new FakeJudgeGateway(fn ($c) => $c->itemized ? 'pass' : 0.75), 'repeats' => 2]);
        $this->assertSame(['G6'], $result['regressions']['gates']);
        $this->assertSame('AWAY', $result['verdict']);
    }

    public function test_a_round_needs_repeats_for_its_noise_floor(): void
    {
        $lane = $this->lane();
        $this->collect($lane, 0);
        (new ChangeRequests)->submit($lane, 1, 'human', 'owner', self::REQUEST, $this->items());
        $this->collect($lane, 1);
        $this->expectException(PanelRefused::class);
        (new RoundScorer)->score($lane, 1, ['panel' => $this->panel(), 'gateway' => new FakeJudgeGateway, 'repeats' => 1]);
    }
}
