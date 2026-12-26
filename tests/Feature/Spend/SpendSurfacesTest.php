<?php

declare(strict_types=1);

namespace Tests\Feature\Spend;

use App\Lab\Attention\OwnerAttention;
use App\Lab\Docs\SpendLedger;
use App\Lab\Spend\LabBudgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** The Spend page and the `lab:budget` / `lab:alert` / `lab:spend` commands do the same things, audited. */
final class SpendSurfacesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_spend_page_shows_totals_budgets_alerts_and_recent_calls(): void
    {
        (new LabBudgets)->add('lab total', 5, 'monthly', [], 'owner', 'cli');
        (new SpendLedger)->recordCost('judging-pass-1', 'site_judge', 'claude-haiku-5-5', 0.5, [], 'point-1');

        $this->get('/spend')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Spend')
            ->where('spend.totals.all', 0.5)
            ->where('spend.budgets.0.name', 'lab total')
            ->where('spend.budgets.0.spent_usd', 0.5)
            ->where('spend.recent.0.kind', 'judging')
            ->has('spend.series.days', 30)
            ->where('labMenu.items', fn ($items) => collect($items)->contains(fn ($i) => $i['key'] === 'spend' && $i['active'] === true)));
    }

    public function test_the_page_adds_and_archives_budgets_and_adds_removes_and_acknowledges_alerts_as_the_owner(): void
    {
        $this->post('/lab/spend/budgets', ['name' => 'Charlotte quality', 'cap_usd' => 1, 'period' => 'monthly', 'kinds' => ['charlotte']])->assertRedirect('/spend');
        $budget = DB::table('lab_budgets')->first();
        $this->assertSame(['ui', 'owner@example.test', '{"labs":[],"kinds":["charlotte"],"purposes":[],"models":[]}'], [$budget->created_via, $budget->created_by, $budget->match]);

        $this->post('/lab/spend/alerts', ['budget_id' => $budget->id, 'mode' => 'percent', 'threshold' => 50])->assertRedirect('/spend');
        $alert = DB::table('lab_spend_alerts')->first();
        $this->assertSame(['ui', 'owner@example.test'], [$alert->created_via, $alert->created_by]);

        (new SpendLedger)->recordCost('sites-run:9', 'site_build', 'claude-sonnet-5-5', 0.6, [], 'lane-9');
        $firing = DB::table('lab_spend_alert_firings')->first();
        $this->assertNotNull($firing);
        $this->assertTrue(collect((new OwnerAttention)->present()['items'])->contains(fn ($i) => $i['kind'] === 'spend'));

        $this->post("/lab/spend/firings/{$firing->id}/acknowledge")->assertRedirect('/spend');
        $this->assertSame('owner@example.test', DB::table('lab_spend_alert_firings')->value('acknowledged_by'));
        $this->assertFalse(collect((new OwnerAttention)->present()['items'])->contains(fn ($i) => $i['kind'] === 'spend'));

        $this->delete("/lab/spend/alerts/{$alert->id}")->assertRedirect('/spend');
        $this->assertSame('owner@example.test', DB::table('lab_spend_alerts')->value('removed_by'));
        $this->post("/lab/spend/budgets/{$budget->id}/cap", ['cap_usd' => 2])->assertRedirect('/spend');
        $this->assertSame(2.0, (float) DB::table('lab_budgets')->value('cap_usd'));
        $this->post("/lab/spend/budgets/{$budget->id}/archive")->assertRedirect('/spend');
        $this->assertStringStartsWith('owner@example.test', (string) DB::table('lab_budgets')->value('archived_by'));
    }

    public function test_a_bad_request_is_refused_in_words_and_changes_nothing(): void
    {
        $this->post('/lab/spend/alerts', ['mode' => 'percent', 'threshold' => 50])->assertSessionHasErrors('spend');
        $this->post('/lab/spend/budgets', ['name' => 'x', 'cap_usd' => 1, 'period' => 'weekly'])->assertSessionHasErrors('spend');
        $this->assertSame(0, DB::table('lab_spend_alerts')->count() + DB::table('lab_budgets')->count());
    }

    public function test_the_cli_adds_budgets_and_alerts_and_refuses_a_change_that_names_nobody(): void
    {
        $this->artisan('lab:budget', ['action' => 'add', 'budget' => 'judge calibration', '--cap' => '10', '--period' => 'one_off', '--kinds' => 'calibration'])
            ->assertFailed();
        $this->assertSame(0, DB::table('lab_budgets')->count());

        $this->artisan('lab:budget', ['action' => 'add', 'budget' => 'judge calibration', '--cap' => '10', '--period' => 'one_off', '--kinds' => 'calibration',
            '--approval' => 'q_cff09788', '--by' => 'claude'])->assertSuccessful();
        $this->assertSame(['claude', 'cli', 'q_cff09788'], [DB::table('lab_budgets')->value('created_by'), DB::table('lab_budgets')->value('created_via'), DB::table('lab_budgets')->value('approval')]);

        $this->artisan('lab:alert', ['action' => 'add', '--budget' => 'judge calibration', '--percent' => '80', '--by' => 'claude'])->assertSuccessful();
        $this->artisan('lab:alert', ['action' => 'add', '--total' => true, '--amount' => '100', '--period' => 'monthly', '--by' => 'owner'])->assertSuccessful();
        $this->artisan('lab:alert', ['action' => 'add', '--total' => true, '--percent' => '50', '--by' => 'owner'])->assertFailed();
        $this->assertSame([null, 'monthly'], DB::table('lab_spend_alerts')->orderBy('id')->pluck('period')->all());

        $this->artisan('lab:alert')->assertSuccessful()->expectsOutputToContain('judge calibration');
        $this->artisan('lab:alert', ['action' => 'remove', 'id' => 1, '--by' => 'owner'])->assertSuccessful();
        $this->artisan('lab:spend')->assertSuccessful();
        $this->artisan('lab:spend', ['action' => 'backfill', '--dry-run' => true])->assertSuccessful();
    }
}
