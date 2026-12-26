<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;

/**
 * Named budgets: a cap in USD over a period, over the paid calls it MATCHES.
 *
 * A budget matches by lab, kind, purpose and model; a list left empty matches
 * anything, so a budget with no match at all is a lab total. A call counts
 * toward EVERY budget it matches -- "Charlotte quality" and "monthly lab total"
 * both see a Charlotte build -- and is linked, on its ledger row, to the most
 * specific one.
 *
 * What a budget has used is the settled REAL cost of its calls in the period,
 * plus whatever is still RESERVED for calls in flight. Those never overlap: a
 * reservation is open until its call settles, and the call's ledger row is
 * written in the same transaction that closes it (SiteSpendBudget::settle), so
 * at any instant a call is counted once, at its reservation or at its cost.
 *
 * `assertRoomFor` refuses a call BEFORE it runs when its worst case would take
 * any matching budget past its cap. That generalises the per-run guards (the
 * sites session cap, the page cap, a judging approval's cap), which all still
 * hold: a call has to fit every one of them.
 */
final class LabBudgets
{
    public const MATCH_KEYS = ['labs', 'kinds', 'purposes', 'models'];

    public const VIA = ['cli', 'ui'];

    /** @param array<string, list<string>> $match */
    public function add(string $name, float $capUsd, string $period, array $match, string $by, string $via, ?string $approval = null, ?string $note = null): int
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 96) {
            throw new InvalidArgumentException('A budget needs a name of at most 96 characters.');
        }
        if (DB::table('lab_budgets')->where('name', $name)->exists()) {
            throw new InvalidArgumentException("A budget named \"{$name}\" already exists.");
        }

        return (int) DB::table('lab_budgets')->insertGetId([
            'name' => $name, 'cap_usd' => self::cap($capUsd), 'period' => Period::assert($period),
            'match' => json_encode(self::match($match), JSON_THROW_ON_ERROR),
            'approval' => self::approval($approval), 'note' => $note === null ? null : mb_substr($note, 0, 500),
            'created_by' => self::actor($by), 'created_via' => self::via($via), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function setCap(int|string $budget, float $capUsd, string $by, string $via): void
    {
        $row = $this->find($budget) ?? throw new InvalidArgumentException("No budget \"{$budget}\".");
        DB::table('lab_budgets')->where('id', $row['id'])->update(['cap_usd' => self::cap($capUsd), 'updated_at' => now(),
            'note' => mb_substr(trim(($row['note'] ?? '')."\n".sprintf('Cap changed from $%.2f to $%.2f by %s (%s), %s.', $row['cap_usd'], $capUsd, self::actor($by), self::via($via), now()->toDateTimeString())), 0, 500)]);
    }

    public function archive(int|string $budget, string $by, string $via): void
    {
        $row = $this->find($budget) ?? throw new InvalidArgumentException("No budget \"{$budget}\".");
        DB::table('lab_budgets')->where('id', $row['id'])->whereNull('archived_at')
            ->update(['archived_at' => now(), 'archived_by' => self::actor($by).' ('.self::via($via).')', 'updated_at' => now()]);
    }

    /** @return ?array<string, mixed> */
    public function find(int|string $budget): ?array
    {
        $row = is_int($budget) || ctype_digit((string) $budget)
            ? DB::table('lab_budgets')->where('id', (int) $budget)->first()
            : DB::table('lab_budgets')->where('name', (string) $budget)->first();

        return $row === null ? null : self::decode($row);
    }

    /** @return list<array<string, mixed>> */
    public function active(): array
    {
        if (! Schema::hasTable('lab_budgets')) {
            return [];
        }

        return DB::table('lab_budgets')->whereNull('archived_at')->orderBy('id')->get()->map(self::decode(...))->all();
    }

    /** @return list<array<string, mixed>> every budget, archived included, with what it has used */
    public function present(?CarbonImmutable $now = null): array
    {
        return DB::table('lab_budgets')->orderByRaw('archived_at is not null')->orderBy('id')->get()->map(function (object $row) use ($now): array {
            $b = self::decode($row);
            $spent = $this->spent($b, $now);
            $pending = $b['archived_at'] === null ? $this->pending($b) : 0.0;

            return $b + ['spent_usd' => $spent, 'pending_usd' => $pending,
                'used_percent' => $b['cap_usd'] > 0 ? round(($spent + $pending) / $b['cap_usd'] * 100, 2) : null,
                'period_label' => Period::label($b['period']), 'period_start' => Period::start($b['period'], $b['created_at'], $now)?->toIso8601String()];
        })->all();
    }

    /**
     * Refuse a call that would take a matching budget past its cap. Call it
     * BEFORE the provider is called, with the call's worst case.
     *
     * @param  array{lab?: ?string, kind?: ?string, purpose?: ?string, model?: ?string}  $call
     */
    public function assertRoomFor(array $call, float $estimateUsd): void
    {
        foreach ($this->active() as $b) {
            if (! self::matches($b, $call)) {
                continue;
            }
            $spent = $this->spent($b);
            $pending = $this->pending($b);
            if ($spent + $pending + $estimateUsd > $b['cap_usd'] + 1e-9) {
                throw new LabBudgetRefused($b['id'], $b['name'], $spent, $pending, $estimateUsd, $b['cap_usd']);
            }
        }
    }

    /**
     * Serialise admissions across sessions while any budget is active, so two
     * runs cannot each see the last dollar free. Inside the caller's transaction.
     */
    public function lock(): void
    {
        if ($this->active() === []) {
            return;
        }
        DB::table('site_budget_sessions')->insertOrIgnore(['session' => 'lab-budgets', 'created_at' => now()]);
        DB::table('site_budget_sessions')->where('session', 'lab-budgets')->lockForUpdate()->first();
    }

    /** The most specific active budget a call matches: the one its ledger row is linked to. */
    public function linkFor(array $call): ?int
    {
        $best = null;
        $score = -1;
        foreach ($this->active() as $b) {
            if (self::matches($b, $call)) {
                $specific = count(array_filter($b['match']));
                if ($specific > $score) {
                    [$best, $score] = [$b['id'], $specific];
                }
            }
        }

        return $best;
    }

    /** Settled real cost in the budget's current period. */
    public function spent(array $budget, ?CarbonImmutable $now = null): float
    {
        $q = DB::table('spend_ledger');
        $start = Period::start($budget['period'], $budget['created_at'], $now);
        if ($start !== null) {
            $q->where('created_at', '>=', $start);
        }
        $q->where(function (Builder $w) use ($budget): void {
            $w->where(fn (Builder $f) => self::filter($f, $budget['match']))->orWhere('budget_id', $budget['id']);
        });

        return round((float) $q->sum('cost_usd'), 6);
    }

    /** Reserved for calls still in flight that this budget matches. */
    public function pending(array $budget): float
    {
        $micros = 0;
        foreach (DB::table('site_budget_calls')->whereNull('actual_micros')->limit(5000)->get(['session', 'subject', 'purpose', 'model', 'reserved_micros']) as $r) {
            $a = SpendAttribution::derive((string) $r->session, $r->subject, (string) $r->purpose, (string) $r->model);
            if (self::matches($budget, [...$a, 'purpose' => $r->purpose, 'model' => $r->model])) {
                $micros += (int) $r->reserved_micros;
            }
        }

        return $micros / 1_000_000;
    }

    public static function matches(array $budget, array $call): bool
    {
        $m = $budget['match'];
        foreach (['labs' => 'lab', 'kinds' => 'kind', 'purposes' => 'purpose'] as $key => $field) {
            if (($m[$key] ?? []) !== [] && ! in_array($call[$field] ?? null, $m[$key], true)) {
                return false;
            }
        }
        if (($m['models'] ?? []) !== []) {
            $model = (string) ($call['model'] ?? '');
            $hit = false;
            foreach ($m['models'] as $want) {
                $hit = $hit || ($model !== '' && str_contains($model, $want));
            }
            if (! $hit) {
                return false;
            }
        }

        return true;
    }

    private static function filter(Builder $q, array $match): void
    {
        foreach (['labs' => 'lab', 'kinds' => 'kind', 'purposes' => 'purpose'] as $key => $column) {
            if (($match[$key] ?? []) !== []) {
                $q->whereIn($column, $match[$key]);
            }
        }
        if (($match['models'] ?? []) !== []) {
            $q->where(function (Builder $w) use ($match): void {
                foreach ($match['models'] as $model) {
                    $w->orWhere('model', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $model).'%');
                }
            });
        }
    }

    /** @return array<string, mixed> */
    private static function decode(object $row): array
    {
        return ['id' => (int) $row->id, 'name' => $row->name, 'cap_usd' => (float) $row->cap_usd, 'period' => $row->period,
            'match' => self::match((array) json_decode((string) $row->match, true)), 'approval' => $row->approval, 'note' => $row->note,
            'created_by' => $row->created_by, 'created_via' => $row->created_via, 'created_at' => (string) $row->created_at,
            'archived_at' => $row->archived_at === null ? null : (string) $row->archived_at, 'archived_by' => $row->archived_by];
    }

    /** @return array<string, list<string>> */
    public static function match(array $match): array
    {
        $out = [];
        foreach ($match as $key => $values) {
            if (! in_array($key, self::MATCH_KEYS, true)) {
                throw new InvalidArgumentException("A budget matches by labs, kinds, purposes or models (not \"{$key}\").");
            }
        }
        foreach (self::MATCH_KEYS as $key) {
            $values = array_values(array_unique(array_filter(array_map(static fn ($v): string => trim((string) $v), (array) ($match[$key] ?? [])), static fn (string $v): bool => $v !== '')));
            foreach ($values as $v) {
                if (mb_strlen($v) > 96) {
                    throw new InvalidArgumentException('A budget match value is at most 96 characters.');
                }
                if ($key === 'labs' && ! in_array($v, SpendAttribution::LABS, true)) {
                    throw new InvalidArgumentException("Unknown lab \"{$v}\": one of ".implode(', ', SpendAttribution::LABS).'.');
                }
                if ($key === 'kinds' && ! in_array($v, SpendAttribution::KINDS, true)) {
                    throw new InvalidArgumentException("Unknown kind \"{$v}\": one of ".implode(', ', SpendAttribution::KINDS).'.');
                }
            }
            $out[$key] = $values;
        }

        return $out;
    }

    private static function cap(float $usd): float
    {
        if (! is_finite($usd) || $usd <= 0 || $usd >= 1_000_000) {
            throw new InvalidArgumentException('A budget cap is a USD amount above 0 and below 1,000,000.');
        }

        return round($usd, 6);
    }

    public static function approval(?string $approval): ?string
    {
        if ($approval === null || $approval === '') {
            return null;
        }
        if (preg_match('/\Aq_[0-9a-f]{6,40}(-[0-9a-f]{4,12}){0,4}\z/', $approval) !== 1) {
            throw new InvalidArgumentException('An approval is a ForceTheQuestion id (q_...).');
        }

        return $approval;
    }

    public static function actor(string $by): string
    {
        $by = trim($by);
        if ($by === '' || mb_strlen($by) > 96) {
            throw new InvalidArgumentException('Say who is doing this (--by=<owner or the agent\'s name>), at most 96 characters.');
        }

        return $by;
    }

    public static function via(string $via): string
    {
        if (! in_array($via, self::VIA, true)) {
            throw new InvalidArgumentException('Via is cli or ui.');
        }

        return $via;
    }
}
