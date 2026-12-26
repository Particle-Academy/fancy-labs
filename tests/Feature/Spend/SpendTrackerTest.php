<?php

declare(strict_types=1);

namespace Tests\Feature\Spend;

use App\Lab\Docs\SpendLedger;
use App\Lab\Docs\TokenCost;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use App\Lab\Spend\LabBudgets;
use App\Lab\Spend\SpendAlerts;
use App\Lab\Spend\SpendAttention;
use App\Lab\Spend\SpendBackfill;
use App\Lab\Spend\SpendTracker;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The lab's one spend tracker, its budgets and its alert levels. No test here
 * calls a provider: phpunit.xml blanks every provider key and forces SQLite.
 */
final class SpendTrackerTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{run: int, lane: int, test: int} */
    private function lane(string $lab = 'sites', string $kind = 'page', string $model = 'claude-sonnet-5-5', array $report = []): array
    {
        $test = (int) DB::table('lab_tests')->insertGetId([
            'lab' => $lab, 'title' => 'A '.$kind, 'kind' => $kind, 'brief' => 'b', 'structural' => 's', 'semantic' => 's',
            'status' => 'approved', 'revision' => 1, 'digest' => bin2hex(random_bytes(8)), 'slug' => 'spend-'.bin2hex(random_bytes(4)),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $run = (int) DB::table('lab_runs')->insertGetId([
            'test_id' => $test, 'lab' => $lab, 'mode' => 'queue', 'digest' => 'd', 'lane_order' => '[]', 'state' => 'done',
            'review_policy' => 'model', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $lane = (int) DB::table('lab_lanes')->insertGetId([
            'run_id' => $run, 'position' => 1, 'runtime' => 'php', 'builder' => 'model', 'model' => $model, 'status' => 'clean',
            'report' => json_encode($report), 'semantic_outcome' => $report === [] ? null : 'pass',
            'finished_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return ['run' => $run, 'lane' => $lane, 'test' => $test];
    }

    private function refusedWith(string $code, callable $call): void
    {
        try {
            $call();
            $this->fail('Expected the budget to refuse with '.$code);
        } catch (SiteBudgetRefused $e) {
            $this->assertSame($code, $e->code());
        }
    }

    public function test_real_cost_is_computed_from_reported_usage_including_cache_and_the_long_context_tier(): void
    {
        // Sonnet 5.5: $2 in, $10 out, $2.50 cache write, $0.10 cache read, per million.
        $usage = ['prompt_tokens' => 1000, 'completion_tokens' => 2000, 'cache_write_input_tokens' => 4000, 'cache_read_input_tokens' => 10000, 'thought_tokens' => 1500];
        $expected = (1000 * 2.00 + 2000 * 10.00 + 4000 * 2.50 + 10000 * 0.10) / 1_000_000;
        $this->assertSame(round($expected, 6), TokenCost::of('claude-sonnet-5-5', $usage));

        // Haiku 5.5 below and above its 100K input tier: the whole input counts.
        $below = ['prompt_tokens' => 50_000, 'completion_tokens' => 1000, 'cache_read_input_tokens' => 50_000];
        $this->assertSame(round((50_000 * 0.10 + 1000 * 0.50 + 50_000 * 0.01) / 1_000_000, 6), TokenCost::of('claude-haiku-5-5', $below));
        $above = ['prompt_tokens' => 50_000, 'completion_tokens' => 1000, 'cache_read_input_tokens' => 50_001];
        $this->assertSame(round((50_000 * 0.50 + 1000 * 2.50 + 50_001 * 0.05) / 1_000_000, 6), TokenCost::of('claude-haiku-5-5', $above));

        // An unpriced model is unpriced, never free.
        $this->assertNull(TokenCost::of('claude-unknown-9', $usage));

        // Booked, it carries what it was for.
        $l = $this->lane('documents', 'deck');
        (new SpendLedger)->record('documents-run:'.$l['run'], 'doc_build', 'claude-sonnet-5-5', $usage, 'lane-'.$l['lane'], 1.0);
        $row = DB::table('spend_ledger')->first();
        $this->assertSame(round($expected, 6), (float) $row->cost_usd);
        $this->assertSame(['anthropic', 'documents', 'deck', $l['test'], $l['run'], $l['lane'], 1.0, 'live'],
            [$row->provider, $row->lab, $row->kind, (int) $row->test_id, (int) $row->run_id, (int) $row->lane_id, (float) $row->reserved_usd, $row->source]);
    }

    public function test_a_call_that_would_exceed_its_budget_is_refused_before_it_is_admitted(): void
    {
        $l = $this->lane();
        $budgets = new LabBudgets;
        $budgets->add('Charlotte quality', 0.50, 'monthly', ['kinds' => ['charlotte']], 'owner', 'cli');
        $budgets->add('judge calibration', 0.01, 'one_off', ['kinds' => ['calibration']], 'owner', 'cli');
        $budget = new SiteSpendBudget('sites-run:'.$l['run'], 'lane-'.$l['lane'], 'claude-sonnet-5-5');

        $budget->admit(0.40);
        $budget->record(0.30);
        // 0.30 spent + 0.25 worst case > 0.50: refused, and nothing was reserved.
        $calls = DB::table('site_budget_calls')->count();
        $this->refusedWith('lab_budget_exceeded', fn () => $budget->admit(0.25));
        $this->assertSame($calls, DB::table('site_budget_calls')->count());
        // A call that fits is admitted; the calibration budget does not match a Charlotte call.
        $budget->admit(0.20);
        $budget->record(0.20);
        $this->assertSame(0.5, $budgets->spent($budgets->find('Charlotte quality')));

        // The same guard holds on the ledger path documents and side commands use.
        $budgets->add('documents', 0.10, 'daily', ['labs' => ['documents']], 'claude', 'cli');
        $d = $this->lane('documents', 'workbook');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Budget "documents" refused the call');
        (new SpendLedger)->assertRoomFor('documents-run:'.$d['run'], 0.25, ['purpose' => 'doc_build', 'model' => 'claude-sonnet-5-5', 'subject' => 'lane-'.$d['lane']]);
    }

    public function test_a_reservation_and_its_settled_cost_are_never_counted_together(): void
    {
        $l = $this->lane();
        $budgets = new LabBudgets;
        $id = $budgets->add('lab total', 1.00, 'monthly', [], 'owner', 'ui');
        $budget = new SiteSpendBudget('sites-run:'.$l['run'], 'lane-'.$l['lane'], 'claude-sonnet-5-5');

        $budget->admit(0.60);
        $b = $budgets->find($id);
        $this->assertSame([0.0, 0.6], [$budgets->spent($b), $budgets->pending($b)]);
        $this->assertSame(0.6, (new SpendTracker)->totals()['reserved']);

        $budget->record(0.25);
        $this->assertSame([0.25, 0.0], [$budgets->spent($b), $budgets->pending($b)]);
        $row = DB::table('spend_ledger')->first();
        $this->assertSame([0.25, 0.6, $id], [(float) $row->cost_usd, (float) $row->reserved_usd, (int) $row->budget_id]);
        $totals = (new SpendTracker)->totals();
        $this->assertSame([0.25, 0.0], [$totals['all'], $totals['reserved']]);

        // The room freed by settling is real: 0.25 + 0.75 fits a $1 cap exactly.
        $budget->admit(0.75);
        $this->refusedWith('lab_budget_exceeded', fn () => (new SiteSpendBudget('sites-run:'.$l['run'], 'lane-'.$l['lane'], 'claude-sonnet-5-5', 'site_review'))->admit(0.01));
    }

    public function test_alerts_fire_exactly_once_per_period_when_crossed(): void
    {
        $now = CarbonImmutable::parse('2026-11-15 12:00:00');
        CarbonImmutable::setTestNow($now);
        $this->travelTo($now);
        $budgets = new LabBudgets;
        $alerts = new SpendAlerts;
        $id = $budgets->add('Charlotte quality', 10.00, 'monthly', ['kinds' => ['charlotte']], 'owner', 'cli');
        $half = $alerts->add($id, 'percent', 50, 'owner', 'cli');
        $eighty = $alerts->add($id, 'percent', 80, 'claude', 'ui');
        $amount = $alerts->add($id, 'amount', 9.50, 'owner', 'cli');
        $total = $alerts->add(null, 'amount', 6.00, 'owner', 'cli', 'daily');
        $l = $this->lane();
        $book = fn (float $usd) => (new SpendLedger)->recordCost('sites-run:'.$l['run'], 'site_build', 'claude-sonnet-5-5', $usd, [], 'lane-'.$l['lane']);

        $book(4.00);
        $this->assertSame(0, DB::table('lab_spend_alert_firings')->count());
        $book(1.50);
        $this->assertSame([$half], DB::table('lab_spend_alert_firings')->pluck('alert_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame([], $alerts->evaluate(), 'evaluated again, a fired alert does not fire twice');

        $book(3.00);
        $this->assertEqualsCanonicalizing([$half, $eighty, $total], DB::table('lab_spend_alert_firings')->pluck('alert_id')->map(fn ($v) => (int) $v)->all());
        $book(2.00);
        $this->assertSame(4, DB::table('lab_spend_alert_firings')->count());
        $this->assertSame(1, DB::table('lab_spend_alert_firings')->where('alert_id', $amount)->count());
        $firing = DB::table('lab_spend_alert_firings')->where('alert_id', $half)->first();
        $this->assertSame(['2026-11', 5.5, 5.0], [$firing->period_key, (float) $firing->spent_usd, (float) $firing->limit_usd]);

        // Each one waits in the "Needs you?" banner until it is acknowledged.
        $items = (new SpendAttention)->items();
        $this->assertCount(4, $items);
        $this->assertSame('spend', $items[0]['kind']);
        $this->assertStringContainsString('/spend#alert-firing-', $items[0]['href']);
        $alerts->acknowledge((int) $firing->id, 'owner');
        $this->assertCount(3, (new SpendAttention)->items());

        // A new month is a new period: the same alert fires again, once.
        $next = $now->addMonth();
        CarbonImmutable::setTestNow($next);
        $this->travelTo($next);
        $book(6.00);
        $this->assertSame(1, DB::table('lab_spend_alert_firings')->where('alert_id', $half)->where('period_key', '2026-12')->count());
        $this->assertSame(0, DB::table('lab_spend_alert_firings')->where('alert_id', $eighty)->where('period_key', '2026-12')->count());

        // A removed alert never fires, and the removal is audited.
        $alerts->remove($eighty, 'owner', 'ui');
        $book(3.00);
        $this->assertSame(0, DB::table('lab_spend_alert_firings')->where('alert_id', $eighty)->where('period_key', '2026-12')->count());
        $this->assertSame(['owner', 'ui'], [DB::table('lab_spend_alerts')->where('id', $eighty)->value('removed_by'), DB::table('lab_spend_alerts')->where('id', $eighty)->value('removed_via')]);
        CarbonImmutable::setTestNow();
    }

    public function test_an_alert_added_below_spend_already_made_fires_at_once(): void
    {
        $l = $this->lane();
        $id = (new LabBudgets)->add('lab total', 10.00, 'one_off', [], 'owner', 'cli');
        (new SpendLedger)->recordCost('sites-run:'.$l['run'], 'site_build', 'claude-sonnet-5-5', 6.0, [], 'lane-'.$l['lane']);
        (new SpendAlerts)->add($id, 'percent', 50, 'owner', 'cli');
        $this->assertSame(1, DB::table('lab_spend_alert_firings')->count());
    }

    public function test_backfill_recovers_document_runs_once_and_counts_what_it_cannot(): void
    {
        $usage = ['prompt_tokens' => 6, 'completion_tokens' => 20772, 'cache_write_input_tokens' => 37439, 'cache_read_input_tokens' => 24765];
        $review = ['prompt_tokens' => 15457, 'completion_tokens' => 2651];
        $reviewCost = TokenCost::of('claude-opus-5-5', $review);
        $with = $this->lane('documents', 'workbook', 'claude-sonnet-5-5', ['artifact' => 'w.xlsx', 'rubric' => [
            'build_model' => 'claude-sonnet-5-5', 'build_usage' => $usage, 'build_cost' => TokenCost::of('claude-sonnet-5-5', $usage),
            'reviewer_usage' => $review, 'review_cost' => $reviewCost,
        ]]);
        $this->lane('documents', 'deck', 'claude-sonnet-5-5', ['artifact' => 'd.pptx']);
        $this->lane('flow', 'flow');

        // A row booked before attribution existed.
        DB::table('spend_ledger')->insert(['session' => 'prove-reviewer', 'purpose' => 'review', 'model' => 'claude-sonnet-5', 'usage' => '{}', 'cost_usd' => 0.01, 'created_at' => now()]);

        $report = (new SpendBackfill)->run();
        $this->assertSame(1, $report['attributed']);
        $this->assertSame(['model_lanes' => 2, 'builds_recovered' => 1, 'rubric_reviews_recovered' => 1, 'builds_unrecoverable' => 1, 'semantic_reviews_unrecoverable' => 2, 'reviewer_model_inferred' => 1],
            array_intersect_key($report['documents'], array_flip(['model_lanes', 'builds_recovered', 'rubric_reviews_recovered', 'builds_unrecoverable', 'semantic_reviews_unrecoverable', 'reviewer_model_inferred'])));
        $this->assertSame(1, $report['unbooked_model_lanes']['flow']);
        $rows = DB::table('spend_ledger')->where('source', 'backfill')->orderBy('id')->get();
        $this->assertSame(['doc_build', 'doc_rubric'], $rows->pluck('purpose')->all());
        $this->assertSame(['claude-sonnet-5-5', 'claude-opus-5-5'], $rows->pluck('model')->all());
        $this->assertSame(['workbook', 'workbook'], $rows->pluck('kind')->all());
        $this->assertSame($with['lane'], (int) $rows[0]->lane_id);
        $this->assertSame('tools', DB::table('spend_ledger')->where('session', 'prove-reviewer')->value('lab'));

        $again = (new SpendBackfill)->run();
        $this->assertSame([0, 0, 1], [$again['documents']['builds_recovered'], $again['attributed'], $again['documents']['already_backfilled']]);
        $this->assertSame(2, DB::table('spend_ledger')->where('source', 'backfill')->count());
    }

    public function test_calibration_spend_carries_the_approval_it_ran_under_even_when_resumed(): void
    {
        $first = DB::table('judging_calibrations')->insertGetId(['judges' => '[]', 'reference_panel' => '[]', 'variants' => '{}', 'repeats' => 1, 'point_ids' => '[]', 'thresholds' => '{}',
            'gateway' => 'harness', 'approval_question' => 'q_cff09788', 'approval_answer' => 'msg_abcd', 'cap_usd' => 5, 'state' => 'stopped', 'created_at' => now(), 'ledger_session' => 'judging-cal-1']);
        DB::table('judging_calibrations')->insert(['judges' => '[]', 'reference_panel' => '[]', 'variants' => '{}', 'repeats' => 1, 'point_ids' => '[]', 'thresholds' => '{}',
            'gateway' => 'harness', 'cap_usd' => 5, 'state' => 'running', 'created_at' => now(), 'ledger_session' => 'judging-cal-2', 'resumes_id' => $first]);

        (new SpendLedger)->recordCost('judging-cal-2', 'site_judge', 'claude-haiku-5-5', 0.002, [], 'point-4');
        $row = DB::table('spend_ledger')->first();
        $this->assertSame(['judging', 'calibration', 'q_cff09788'], [$row->lab, $row->kind, $row->approval]);
    }
}
