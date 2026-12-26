<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What the lab has spent, read once for the Spend page and `lab:spend`.
 *
 * Committed money is settled cost plus what is still reserved for calls in
 * flight; the two are never both counted for one call (see LabBudgets).
 */
final class SpendTracker
{
    public function __construct(private readonly LabBudgets $budgets = new LabBudgets, private readonly SpendAlerts $alerts = new SpendAlerts) {}

    /** @return array{all: float, month: float, today: float, reserved: float, unpriced: int, calls: int, unlinked: int, backfilled: int} */
    public function totals(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $sum = static fn (?CarbonImmutable $from): float => round((float) DB::table('spend_ledger')->when($from, fn ($q) => $q->where('created_at', '>=', $from))->sum('cost_usd'), 6);

        return [
            'all' => $sum(null), 'month' => $sum($now->startOfMonth()), 'today' => $sum($now->startOfDay()),
            'reserved' => (float) (int) DB::table('site_budget_calls')->whereNull('actual_micros')->sum('reserved_micros') / 1_000_000,
            'unpriced' => DB::table('spend_ledger')->whereNull('cost_usd')->count(),
            'calls' => DB::table('spend_ledger')->count(),
            // Neither an approval nor a budget: a paid call nothing on record authorised.
            'unlinked' => DB::table('spend_ledger')->whereNull('approval')->whereNull('budget_id')->count(),
            'backfilled' => DB::table('spend_ledger')->where('source', 'backfill')->count(),
        ];
    }

    /**
     * Daily settled spend for the last `days` days, by kind and by model.
     *
     * @return array{days: list<string>, by_kind: array<string, list<float>>, by_model: array<string, list<float>>}
     */
    public function series(int $days, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $from = $now->startOfDay()->subDays(max(1, $days) - 1);
        $labels = [];
        for ($d = $from; $d <= $now; $d = $d->addDay()) {
            $labels[] = $d->format('Y-m-d');
        }
        $index = array_flip($labels);
        $byKind = [];
        $byModel = [];
        DB::table('spend_ledger')->where('created_at', '>=', $from)->orderBy('id')->select(['created_at', 'kind', 'model', 'cost_usd'])
            ->chunk(2000, function ($rows) use (&$byKind, &$byModel, $index, $labels): void {
                foreach ($rows as $r) {
                    $i = $index[substr((string) $r->created_at, 0, 10)] ?? null;
                    if ($i === null) {
                        continue;
                    }
                    $kind = $r->kind ?? 'unattributed';
                    $byKind[$kind] ??= array_fill(0, count($labels), 0.0);
                    $byModel[$r->model] ??= array_fill(0, count($labels), 0.0);
                    $byKind[$kind][$i] += (float) $r->cost_usd;
                    $byModel[$r->model][$i] += (float) $r->cost_usd;
                }
            });
        $round = static fn (array $s): array => array_map(static fn (array $v): array => array_map(static fn (float $x): float => round($x, 4), $v), $s);
        ksort($byKind);
        ksort($byModel);

        return ['days' => $labels, 'by_kind' => $round($byKind), 'by_model' => $round($byModel)];
    }

    /** @return list<array<string, mixed>> */
    public function recent(int $limit): array
    {
        $names = DB::table('lab_budgets')->pluck('name', 'id');

        // By when the call happened: a backfilled row is new by id but old by date.
        return DB::table('spend_ledger')->orderByDesc('created_at')->orderByDesc('id')->limit(max(1, min($limit, 1000)))->get()->map(static fn (object $r): array => [
            'id' => (int) $r->id, 'at' => (string) $r->created_at, 'lab' => $r->lab, 'kind' => $r->kind, 'purpose' => $r->purpose,
            'model' => $r->model, 'provider' => $r->provider, 'session' => $r->session, 'subject' => $r->subject,
            'test_id' => $r->test_id === null ? null : (int) $r->test_id, 'run_id' => $r->run_id === null ? null : (int) $r->run_id,
            'lane_id' => $r->lane_id === null ? null : (int) $r->lane_id,
            'cost_usd' => $r->cost_usd === null ? null : (float) $r->cost_usd,
            'reserved_usd' => $r->reserved_usd === null ? null : (float) $r->reserved_usd,
            'approval' => $r->approval, 'budget' => $r->budget_id === null ? null : ($names[$r->budget_id] ?? '#'.$r->budget_id),
            'source' => $r->source,
        ])->all();
    }

    /** @return array<string, mixed> */
    public function present(): array
    {
        $this->alerts->evaluate();

        return [
            'totals' => $this->totals(),
            'series' => $this->series((int) config('spend.chart_days', 30)),
            'recent' => $this->recent((int) config('spend.recent_calls', 100)),
            'budgets' => $this->budgets->present(),
            'alerts' => $this->alerts->levels(withRemoved: true),
            'firings' => $this->alerts->firings(),
            'backfill' => SpendBackfill::last(),
            'options' => ['periods' => Period::ALL, 'labs' => SpendAttribution::LABS, 'kinds' => SpendAttribution::KINDS,
                'models' => array_keys((array) config('lab.prices.models'))],
        ];
    }
}
