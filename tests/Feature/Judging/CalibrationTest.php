<?php

declare(strict_types=1);

namespace Tests\Feature\Judging;

use App\Lab\Docs\SpendLedger;
use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Judging\Calibration\DefectSites;
use App\Lab\Judging\Calibration\MatrixMetrics;
use App\Lab\Judging\Panel\HarnessJudgeGateway;
use App\Lab\Judging\Panel\JudgeAnswer;
use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\KitSite\KitBriefs;
use App\Lab\KitSite\KitReferenceSites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Prism\Prism\Facades\Prism;
use Tests\Support\FakeJudgeGateway;
use Tests\Support\FakeSiteCollector;
use Tests\TestCase;

final class CalibrationTest extends TestCase
{
    use RefreshDatabase;

    private const BRIEF = 'saas-landing-kit-v1';

    protected function setUp(): void
    {
        parent::setUp();
        config(['judging.artifacts_root' => sys_get_temp_dir().'/flabs-judging-test-'.bin2hex(random_bytes(4))]);
        config(['judging.judges' => [
            'small' => ['provider' => 'anthropic', 'model' => 'claude-haiku-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
            'big1' => ['provider' => 'anthropic', 'model' => 'claude-sonnet-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
            'big2' => ['provider' => 'anthropic', 'model' => 'claude-opus-5-5', 'family' => 'anthropic', 'temperature' => null, 'max_tokens' => 512],
        ]]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory((string) config('judging.artifacts_root'));
        parent::tearDown();
    }

    /** @return list<int> clean reference + a C6 defect + a C3 defect */
    private function runSet(): array
    {
        $points = new ScoringPoints(new FakeSiteCollector);
        $clean = $points->create(self::BRIEF, KitReferenceSites::site(KitBriefs::find(self::BRIEF)), ['kind' => 'reference']);
        $ids = [$clean['id']];
        foreach (['lorem-ipsum', 'crowded-hero'] as $defect) {
            $site = (new DefectSites)->create(self::BRIEF, $defect, 'mild', 'calibration-test', 'matrix fixture');
            $ids[] = $points->create(self::BRIEF, $site['site'], ['kind' => 'defect', 'defect_site_id' => $site['id']])['id'];
        }

        return $ids;
    }

    /**
     * Every judge sees lorem ipsum (C6). Nobody can see a crowded hero in a fixture
     * capture (C3). The small judge is erratic on C5. Costs differ by judge.
     */
    private function judges(): FakeJudgeGateway
    {
        return new FakeJudgeGateway(function (JudgeCall $call) {
            if ($call->itemized) {
                return 'pass';
            }
            if ($call->criterion === 'C6') {
                return str_contains($call->prompt, 'Lorem ipsum') ? 0.25 : 0.75;
            }
            if ($call->criterion === 'C5' && $call->judge->id === 'small') {
                return $call->repeat % 2 === 0 ? 0.25 : 1.0;
            }

            return 0.75;
        }, ['small' => 0.001, 'big1' => 0.02, 'big2' => 0.05]);
    }

    public function test_the_matrix_measures_agreement_noise_and_detection_and_selects_the_cheapest_judge_that_clears_everything(): void
    {
        $cal = (new CalibrationRunner)->run($this->runSet(), ['small'], ['big1', 'big2'], ['anchored', 'deduction'], 3, $this->judges());

        $this->assertSame('finished', $cal['state']);
        $small = $cal['metrics']['small'];
        $this->assertSame(1.0, $small['C6']['agreement']);
        $this->assertSame(0.0, $small['C6']['repeat_sd']);
        $this->assertSame(1.0, $small['C6']['detection'], 'the lorem page drops a full step on every repeat');
        $this->assertSame(0.0, $small['C6']['false_drop']);
        $this->assertGreaterThan(0.1, $small['C5']['repeat_sd']);
        $this->assertSame(0.0, $small['C3']['detection'], 'nobody saw the crowded hero');

        $this->assertSame('small', $cal['selection']['C6']['selected'], 'the cheapest judge clearing every threshold');
        $this->assertSame(0.0, $cal['selection']['C6']['noise_floor']);
        $this->assertNull($cal['selection']['C3']['selected'], 'no judge detects the seeded C3 defect: keep the reference panel');
        $this->assertNotContains('small', $cal['selection']['C5']['cleared']);
        // No seeded defect aimed at C9: detection is unmeasured and nobody is adopted.
        $this->assertNull($small['C9']['detection']);
        $this->assertNull($cal['selection']['C9']['selected']);
        $this->assertSame(['agreement' => 0.8, 'repeat_sd' => 0.1, 'detection' => 0.9, 'false_drop' => 0.1], $cal['thresholds']);
    }

    public function test_a_calibration_stores_the_panel_alpha_and_can_be_recomputed_from_its_scores_at_no_cost(): void
    {
        $cal = (new CalibrationRunner)->run($this->runSet(), ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C6']);
        $this->assertArrayHasKey('C6', $cal['metrics']['_panel']);
        $this->assertSame('Krippendorff alpha (ordinal), every judge', $cal['metrics']['_panel']['C6']['statistic']);
        $this->assertArrayHasKey('raw_exact', $cal['metrics']['small']['C6']);

        // Strip the stored metrics to the state an older calibration left them in.
        $old = $cal['metrics'];
        unset($old['_panel'], $old['small']['C6']['raw_exact']);
        DB::table('judging_calibrations')->where('id', $cal['id'])->update(['metrics' => json_encode($old, JSON_PRESERVE_ZERO_FRACTION)]);
        $fake = Prism::fake([]);

        $again = (new CalibrationRunner)->recompute($cal['id']);
        $fake->assertCallCount(0);
        $this->assertSame($cal['metrics']['_panel'], $again['metrics']['_panel']);
        $this->assertSame($cal['metrics']['small']['C6'], $again['metrics']['small']['C6']);
        $this->assertSame($cal['selection'], $again['selection']);
        $this->assertSame($cal['metrics']['_plan'], $again['metrics']['_plan'], 'the plan and spend are kept');
    }

    public function test_a_reference_judge_is_never_compared_with_itself(): void
    {
        $points = [1 => ['kind' => 'clean', 'brief' => 'b', 'target_kind' => null, 'target_id' => null]];
        $row = fn ($j, $score) => ['judge_id' => $j, 'criterion_id' => 'C3', 'rubric_variant' => 'anchored', 'unit' => '/', 'repeat_index' => 0, 'score' => $score, 'cost_usd' => 0.0, 'latency_ms' => 1, 'error' => null];
        $m = MatrixMetrics::compute($points, [1 => [$row('r1', 1.0), $row('r2', 0.0)]], ['r1'], ['r1', 'r2'], ['C3']);
        // Against itself it would agree perfectly; against the rest of the panel it does not.
        $this->assertSame(0.0, $m['r1']['C3']['agreement']);
    }

    public function test_a_paid_matrix_is_refused_without_approval_and_when_its_plan_exceeds_the_cap(): void
    {
        $set = $this->runSet();
        $fake = Prism::fake([]);
        try {
            (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 3, new HarnessJudgeGateway);
            $this->fail('Refused without approval.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('approval', $e->getMessage());
        }
        try {
            (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 3, new HarnessJudgeGateway, ['question' => 'q_1234abcd', 'answer' => 'msg_ok1234', 'cap' => 0.5]);
            $this->fail('Refused over the cap.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('over the approved cap', $e->getMessage());
        }
        $fake->assertCallCount(0);
        $this->assertDatabaseCount('judging_calibrations', 0);
        $this->assertDatabaseCount('judging_passes', 0);
    }

    /** A stopped, approved calibration, as the paid run left it on 2026-11-12. */
    private function stoppedApproved(array $set, float $spent): int
    {
        $id = DB::table('judging_calibrations')->insertGetId([
            'judges' => json_encode([['id' => 'small'], ['id' => 'big1'], ['id' => 'big2']]), 'reference_panel' => json_encode(['big1', 'big2']),
            'variants' => json_encode(['anchored' => (new RubricCatalog)->get('site-quality', 'anchored')->digest]), 'repeats' => 2, 'point_ids' => json_encode($set), 'gateway' => 'harness',
            'approval_question' => 'q_76b982e1-80f5-4948-8a3b-24910601f303', 'approval_answer' => 'msg_calibration_reply_fixture', 'cap_usd' => 1.00,
            'state' => 'stopped', 'thresholds' => json_encode([]), 'criteria' => json_encode(['C6']), 'created_at' => now(),
        ]);
        (new SpendLedger)->recordCost('judging-cal-'.$id, 'site_judge', 'claude-haiku-5-5', $spent, []);

        return $id;
    }

    public function test_a_stopped_approved_calibration_resumes_under_its_own_approval_with_one_cumulative_cap(): void
    {
        $set = $this->runSet();
        $original = $this->stoppedApproved($set, 0.98);
        $fake = Prism::fake([]);
        try {
            (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, new HarnessJudgeGateway, [], ['C6'], resumes: $original);
            $this->fail('$0.98 already spent of $1.00: the resumed plan must not fit.');
        } catch (PanelRefused $e) {
            $this->assertStringContainsString('already spent under this approval', $e->getMessage());
        }
        $fake->assertCallCount(0);

        // Free gateway: the resume records its link and shares the original's ledger session.
        $cal = (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C6'], resumes: $original);
        $row = DB::table('judging_calibrations')->find($cal['id']);
        $this->assertSame($original, (int) $row->resumes_id);
        $this->assertSame('judging-cal-'.$original, $row->ledger_session);
        $this->assertSame('q_76b982e1-80f5-4948-8a3b-24910601f303', $cal['approval_question'], 'shown with the approval it runs under');
    }

    /**
     * 2026-11-12: a resume of the paid calibration priced at $9.41 worst case on
     * top of $0.77 already spent, over the $9.73 cap, while its own 40 measured
     * calls averaged $0.019. --allow-partial lets a RESUME start when the spend so
     * far plus a projection from that configuration's measured per-model costs
     * fits; the per-call hard cap still applies, so it can stop early, never overspend.
     */
    public function test_a_resume_may_start_on_its_measured_costs_but_never_spends_past_the_cap(): void
    {
        $set = $this->runSet();
        $original = $this->stoppedApproved($set, 0.0);
        DB::table('judging_calibrations')->where('id', $original)->update(['cap_usd' => 0.50]);
        $ledger = new SpendLedger;
        foreach (['claude-haiku-5-5' => 0.001, 'claude-sonnet-5-5' => 0.002, 'claude-opus-5-5' => 0.003] as $model => $usd) {
            $ledger->recordCost('judging-cal-'.$original, 'site_judge', $model, $usd, ['settlement' => 'priced_usage']);
        }
        $spending = new class implements JudgeGateway
        {
            public int $calls = 0;

            public function name(): string
            {
                return 'harness';
            }

            public function spends(): bool
            {
                return true;
            }

            public function answer(JudgeCall $call, array $account): JudgeAnswer
            {
                $this->calls++;
                (new SpendLedger)->recordCost($account['ledger_session'], 'site_judge', $call->judge->model, 0.002, ['settlement' => 'priced_usage']);

                return new JudgeAnswer(['score' => '0.75', 'reason' => 'r', 'evidence' => [$call->images[0]]], 10, 5, 0.002, 1, $call->judge->model);
            }
        };
        try {
            (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $spending, [], ['C6'], resumes: $original);
            $this->fail('The worst case does not fit without --allow-partial.');
        } catch (PanelRefused) {
            $this->assertSame(0, $spending->calls);
        }

        $cal = (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $spending, [], ['C6'], resumes: $original, allowPartial: true);
        $spent = $ledger->total('judging-cal-'.$original);
        $this->assertLessThanOrEqual(0.50, $spent, 'never past the cap');
        $this->assertSame('finished', $cal['state']);
        $this->assertGreaterThan(0, $cal['metrics']['_plan']['projected_usd']);
        $this->assertTrue($cal['metrics']['_plan']['allow_partial']);
    }

    public function test_only_a_stopped_calibration_with_identical_settings_can_be_resumed(): void
    {
        $set = $this->runSet();
        $original = $this->stoppedApproved($set, 0.0);
        foreach ([
            fn () => (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 3, $this->judges(), [], ['C6'], resumes: $original),
            fn () => (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C3'], resumes: $original),
            fn () => (new CalibrationRunner)->run([$set[0], $set[1]], ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C6'], resumes: $original),
            fn () => (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C6'], resumes: $original, rubricVersion: 2),
        ] as $i => $attempt) {
            try {
                $attempt();
                $this->fail("attempt {$i} changed the approved settings and must be refused");
            } catch (PanelRefused $e) {
                $this->assertStringContainsString('same settings', $e->getMessage());
            }
        }
        DB::table('judging_calibrations')->where('id', $original)->update(['state' => 'finished']);
        $this->expectException(PanelRefused::class);
        (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $this->judges(), [], ['C6'], resumes: $original);
    }

    /**
     * Owner, 2026-11-12 (q_75340370-...): one approval for an A/B of two runs,
     * each with its own $10 cap, recorded on both. An approval covers several
     * calibrations ONLY as distinct declared arms; anything else is still one
     * approval, one run.
     */
    public function test_one_approval_covers_the_declared_arms_of_an_ab_and_nothing_else(): void
    {
        $set = $this->runSet();
        $spending = new class implements JudgeGateway
        {
            public function name(): string
            {
                return 'harness';
            }

            public function spends(): bool
            {
                return true;
            }

            public function answer(JudgeCall $call, array $account): JudgeAnswer
            {
                (new SpendLedger)->recordCost($account['ledger_session'], 'site_judge', $call->judge->model, 0.001, ['settlement' => 'priced_usage']);

                return new JudgeAnswer(['score' => '0.75', 'reason' => 'r', 'evidence' => [array_key_first($call->idMap)]], 10, 5, 0.001, 1, $call->judge->model);
            }
        };
        $ok = ['question' => 'q_75340370-1f8d-48b5-b3e2-39c1ed2e7fc1', 'answer' => 'msg_00000001-0000-4000-8000-000000000001', 'cap' => 10.0];
        $run = fn (array $approval, ?string $arm, ?int $version = null) => (new CalibrationRunner)->run($set, ['small'], ['big1', 'big2'], ['anchored'], 2, $spending, $approval, ['C6'], rubricVersion: $version, arm: $arm);

        $a = $run($ok, 'v1', 1);
        $b = $run($ok, 'v2', 2);
        $this->assertSame($ok['question'], $a['approval_question']);
        $this->assertSame($ok['question'], $b['approval_question']);
        $this->assertSame(['v1', 'v2'], [$a['arm'], $b['arm']]);
        $this->assertNotSame($a['ledger_session'], $b['ledger_session'], 'each arm has its own ledger session and cap');

        foreach ([[$ok, 'v1'], [$ok, null]] as [$approval, $arm]) {
            try {
                $run($approval, $arm);
                $this->fail('the same arm twice, or a non-arm run, must be refused under an A/B approval');
            } catch (PanelRefused $e) {
                $this->assertStringContainsString('already', $e->getMessage());
            }
        }
        // An approval first used by a plain run cannot become an A/B afterwards.
        $plain = ['question' => 'q_aaaabbbb', 'answer' => 'msg_plain1', 'cap' => 10.0];
        $run($plain, null);
        $this->expectException(PanelRefused::class);
        $run($plain, 'v1');
    }

    public function test_a_run_set_needs_clean_and_defect_points(): void
    {
        $set = $this->runSet();
        $this->expectException(PanelRefused::class);
        (new CalibrationRunner)->run([$set[0]], ['small'], ['big1', 'big2'], ['anchored'], 3, $this->judges());
    }
}
