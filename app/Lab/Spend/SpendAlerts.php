<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Alert levels on spend: per budget (a percent of its cap, or an amount), or on
 * the lab's total spend (an amount, over a period of its own).
 *
 * An alert FIRES once per period, the first time settled spend reaches its
 * level, and the firing is recorded. "Once" is the database's promise, not this
 * class's: a firing is unique on (alert, period), so two calls settling at the
 * same moment cannot both fire it. An unacknowledged firing is shown in the
 * "Needs you?" banner (SpendAttention) until someone acknowledges it.
 *
 * Alerts read settled cost, not reservations: a reservation is money that may
 * never be spent, and an alert that fires on a worst case nobody paid would be
 * the alarm that teaches people to ignore it. The budget's refusal is what acts
 * on reservations, before the call.
 */
final class SpendAlerts
{
    public const MODES = ['percent', 'amount'];

    public function __construct(private readonly LabBudgets $budgets = new LabBudgets) {}

    public function add(?int $budgetId, string $mode, float $threshold, string $by, string $via, ?string $period = null, ?string $note = null): int
    {
        if (! in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('An alert is a percent of a budget or an amount in USD.');
        }
        if (! is_finite($threshold) || $threshold <= 0 || $threshold >= 1_000_000) {
            throw new InvalidArgumentException('An alert level is above 0.');
        }
        if ($budgetId === null) {
            if ($mode === 'percent') {
                throw new InvalidArgumentException('A total-spend alert has no cap to take a percent of: give an amount (--amount=50), or name a budget.');
            }
            $period = Period::assert($period ?? 'monthly');
        } else {
            $budget = $this->budgets->find($budgetId) ?? throw new InvalidArgumentException("No budget {$budgetId}.");
            if ($budget['archived_at'] !== null) {
                throw new InvalidArgumentException("Budget \"{$budget['name']}\" is archived.");
            }
            if ($period !== null && $period !== $budget['period']) {
                throw new InvalidArgumentException("A budget alert uses its budget's period ({$budget['period']}).");
            }
            $period = null;
            if ($mode === 'percent' && $threshold > 1000) {
                throw new InvalidArgumentException('A percent alert is at most 1000%.');
            }
        }

        $id = (int) DB::table('lab_spend_alerts')->insertGetId([
            'budget_id' => $budgetId, 'period' => $period, 'mode' => $mode, 'threshold' => round($threshold, 6),
            'note' => $note === null ? null : mb_substr($note, 0, 500),
            'created_by' => LabBudgets::actor($by), 'created_via' => LabBudgets::via($via), 'created_at' => now(),
        ]);
        // Added below spend already made: it has been crossed, so say so now.
        $this->evaluate();

        return $id;
    }

    public function remove(int $id, string $by, string $via): void
    {
        $n = DB::table('lab_spend_alerts')->where('id', $id)->whereNull('removed_at')
            ->update(['removed_at' => now(), 'removed_by' => LabBudgets::actor($by), 'removed_via' => LabBudgets::via($via)]);
        if ($n === 0) {
            throw new InvalidArgumentException("No active alert {$id}.");
        }
    }

    public function acknowledge(int $firingId, string $by): void
    {
        $n = DB::table('lab_spend_alert_firings')->where('id', $firingId)->whereNull('acknowledged_at')
            ->update(['acknowledged_at' => now(), 'acknowledged_by' => LabBudgets::actor($by)]);
        if ($n === 0) {
            throw new InvalidArgumentException("No unacknowledged alert firing {$firingId}.");
        }
    }

    /**
     * Fire every active alert whose level settled spend has reached in its
     * current period, and has not fired in that period yet.
     *
     * @return list<int> the firings recorded by THIS call
     */
    public function evaluate(?CarbonImmutable $now = null): array
    {
        if (! Schema::hasTable('lab_spend_alerts')) {
            return [];
        }
        $now ??= CarbonImmutable::now();
        $fired = [];
        foreach ($this->levels($now) as $a) {
            if ($a['limit_usd'] === null || $a['limit_usd'] > $a['spent_usd'] + 1e-9) {
                continue;
            }
            $key = Period::key($a['period'], $now);
            $inserted = DB::table('lab_spend_alert_firings')->insertOrIgnore([
                'alert_id' => $a['id'], 'period_key' => $key, 'spent_usd' => round($a['spent_usd'], 6),
                'limit_usd' => round($a['limit_usd'], 6), 'fired_at' => now(),
            ]);
            if ($inserted > 0) {
                $fired[] = (int) DB::table('lab_spend_alert_firings')->where(['alert_id' => $a['id'], 'period_key' => $key])->value('id');
            }
        }

        return $fired;
    }

    /**
     * Every alert with its level in USD and what has been spent against it.
     *
     * @return list<array<string, mixed>>
     */
    public function levels(?CarbonImmutable $now = null, bool $withRemoved = false): array
    {
        $now ??= CarbonImmutable::now();
        $budgets = [];
        $q = DB::table('lab_spend_alerts')->orderBy('id');
        if (! $withRemoved) {
            $q->whereNull('removed_at');
        }

        return $q->get()->map(function (object $a) use (&$budgets, $now): array {
            $budget = null;
            if ($a->budget_id !== null) {
                $budget = $budgets[$a->budget_id] ??= $this->budgets->find((int) $a->budget_id);
            }
            $period = $budget['period'] ?? $a->period ?? 'monthly';
            if ($a->budget_id !== null && ($budget === null || $budget['archived_at'] !== null)) {
                $spent = $budget === null ? 0.0 : $this->budgets->spent($budget, $now);
                $limit = null;
            } elseif ($budget !== null) {
                $spent = $this->budgets->spent($budget, $now);
                $limit = $a->mode === 'percent' ? $budget['cap_usd'] * (float) $a->threshold / 100 : (float) $a->threshold;
            } else {
                $start = Period::start($period, $a->created_at, $now);
                $spent = round((float) DB::table('spend_ledger')->when($start !== null, fn ($q) => $q->where('created_at', '>=', $start))->sum('cost_usd'), 6);
                $limit = (float) $a->threshold;
            }
            $key = Period::key($period, $now);
            $firing = DB::table('lab_spend_alert_firings')->where(['alert_id' => $a->id, 'period_key' => $key])->first();

            return ['id' => (int) $a->id, 'budget_id' => $a->budget_id === null ? null : (int) $a->budget_id, 'budget' => $budget['name'] ?? null,
                'period' => $period, 'period_label' => Period::label($period), 'mode' => $a->mode, 'threshold' => (float) $a->threshold,
                'limit_usd' => $limit === null ? null : round($limit, 6), 'spent_usd' => $spent, 'note' => $a->note,
                'created_by' => $a->created_by, 'created_via' => $a->created_via, 'created_at' => (string) $a->created_at,
                'removed_at' => $a->removed_at === null ? null : (string) $a->removed_at, 'removed_by' => $a->removed_by,
                'fired_this_period' => $firing !== null, 'fired_at' => $firing?->fired_at === null ? null : (string) $firing->fired_at];
        })->all();
    }

    /** @return list<array<string, mixed>> firings, newest first */
    public function firings(int $limit = 100, bool $unacknowledgedOnly = false): array
    {
        if (! Schema::hasTable('lab_spend_alert_firings')) {
            return [];
        }

        return DB::table('lab_spend_alert_firings as f')->join('lab_spend_alerts as a', 'a.id', '=', 'f.alert_id')
            ->leftJoin('lab_budgets as b', 'b.id', '=', 'a.budget_id')
            ->when($unacknowledgedOnly, fn ($q) => $q->whereNull('f.acknowledged_at'))
            ->orderByDesc('f.id')->limit($limit)
            ->get(['f.*', 'a.mode', 'a.threshold', 'a.budget_id', 'a.period as alert_period', 'b.name as budget', 'b.cap_usd', 'b.period as budget_period'])
            ->map(static fn (object $f): array => ['id' => (int) $f->id, 'alert_id' => (int) $f->alert_id, 'budget' => $f->budget,
                'budget_id' => $f->budget_id === null ? null : (int) $f->budget_id, 'mode' => $f->mode, 'threshold' => (float) $f->threshold,
                'period' => $f->budget_period ?? $f->alert_period ?? 'monthly', 'period_key' => $f->period_key,
                'spent_usd' => (float) $f->spent_usd, 'limit_usd' => (float) $f->limit_usd, 'cap_usd' => $f->cap_usd === null ? null : (float) $f->cap_usd,
                'fired_at' => (string) $f->fired_at, 'acknowledged_at' => $f->acknowledged_at === null ? null : (string) $f->acknowledged_at,
                'acknowledged_by' => $f->acknowledged_by])->all();
    }

    /** "the 80% alert on budget "Charlotte quality"" */
    public static function describe(array $firing): string
    {
        $level = $firing['mode'] === 'percent' ? rtrim(rtrim(number_format($firing['threshold'], 2), '0'), '.').'%' : '$'.number_format($firing['threshold'], 2);

        return $firing['budget'] === null
            ? "the {$level} alert on total lab spend"
            : "the {$level} alert on budget \"{$firing['budget']}\"";
    }
}
