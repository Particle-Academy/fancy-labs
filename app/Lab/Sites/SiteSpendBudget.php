<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Docs\SpendLedger;
use App\Lab\Spend\LabBudgetRefused;
use App\Lab\Spend\LabBudgets;
use App\Lab\Spend\SpendAttribution;
use App\Lab\Spend\StreamTiming;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Persistent reservations share one configured root across builds and reviews.
 * The original site tables also hold flow and auxiliary lab calls. Purpose
 * selects a closed policy: site and flow limits never fall back to document limits.
 * This is the host adapter, not a replacement model loop: the harness MUST
 * admit a priced worst case before EVERY provider call and settle afterward.
 */
final class SiteSpendBudget implements SiteBudgetAccount
{
    // Prism's stream_deadline bounds the transfer, including blocking-read
    // overrun (conservatively 2 * deadline + 1). Windows has no pcntl_alarm:
    // keep expiry beyond that transport bound plus a tested settlement margin.
    public static function reservationTtlSeconds(): int
    {
        return StreamTiming::reservationTtlSeconds();
    }

    private ?string $admitted = null;

    public function __construct(
        private readonly string $session,
        private readonly string $subject,
        private readonly string $model,
        private readonly string $purpose = 'site_build',
        private readonly SpendLedger $ledger = new SpendLedger,
        // The lane's per-page build limit override (lab_lanes.page_limit_usd), for
        // site_build only; null = lab.budget.sites.per_page_usd. Never above the
        // sites session cap: pageCap() refuses one that is.
        private readonly ?float $pageLimitUsd = null,
    ) {
        foreach ([[$session, 64], [$subject, 191], [$model, 96]] as [$value, $limit]) {
            if ($value === '' || strlen($value) > $limit || str_contains($value, "\0")) {
                throw new SiteBudgetRefused('invalid_scope');
            }
        }
        // site_judge: the website-quality judge panel (app/Lab/Judging), under the sites session cap.
        // site_critic: Charlotte's design critic inside a build turn, under the BUILD's page cap (PAGE_GROUP).
        if (! in_array($purpose, ['site_build', 'site_critic', 'site_review', 'site_improve', 'site_judge', 'flow_build', 'flow_review', 'test_draft', 'reference_describe', 'advisor_turn'], true)) {
            throw new SiteBudgetRefused('invalid_scope');
        }
    }

    public function admit(float $worstCaseUsd): void
    {
        if ($this->admitted !== null) {
            throw new SiteBudgetRefused('call_already_admitted');
        }
        $this->admitted = $this->reserve(null, $worstCaseUsd);
    }

    public function reserveCall(string $callId, float $worstCaseUsd, Closure $onReserved): void
    {
        self::assertCallId($callId);
        $this->reserve($callId, $worstCaseUsd, $onReserved);
    }

    private function reserve(?string $callId, float $worstCaseUsd, ?Closure $onReserved = null): string
    {
        $worst = self::micros($worstCaseUsd);
        [$sessionCap, $pageCap] = $this->caps();
        $this->expireReservations();

        return $this->locked(function () use ($callId, $worst, $pageCap, $sessionCap, $onReserved): string {
            if ($callId !== null) {
                $existing = DB::table('site_budget_calls')->where('session', $this->session)->where('call_key', $callId)->first();
                if ($existing !== null) {
                    $this->assertScope($existing);
                    if ((int) $existing->reserved_micros !== $worst) {
                        throw new SiteBudgetRefused('budget_account_mismatch');
                    }
                    if ($existing->actual_micros !== null) {
                        throw new SiteBudgetRefused('call_already_settled');
                    }
                    $onReserved?->__invoke();

                    return $existing->id;
                }
            }
            if ($this->ledger->unpriced($this->session) !== 0) {
                throw new SiteBudgetRefused('unpriced_session');
            }
            $pending = DB::table('site_budget_calls')->where('session', $this->session)->whereNull('actual_micros');
            if (self::micros($this->ledger->total($this->session)) + (int) (clone $pending)->sum('reserved_micros') + $worst > $sessionCap) {
                throw new SiteBudgetRefused('session_budget_exceeded');
            }
            if ($pageCap !== null) {
                $spent = (float) DB::table('spend_ledger')->where('session', $this->session)
                    ->whereIn('purpose', $this->pagePurposes())->where('subject', $this->subject)->sum('cost_usd');
                $reserved = (int) (clone $pending)->whereIn('purpose', $this->pagePurposes())->where('subject', $this->subject)->sum('reserved_micros');
                if (self::micros($spent) + $reserved + $worst > $pageCap) {
                    throw new SiteBudgetRefused('page_budget_exceeded');
                }
            }
            // Every lab budget this call matches (App\Lab\Spend\LabBudgets), under
            // one cross-session lock so two runs cannot each take the last dollar.
            $budgets = new LabBudgets;
            $budgets->lock();
            try {
                $budgets->assertRoomFor([...SpendAttribution::derive($this->session, $this->subject, $this->purpose, $this->model),
                    'purpose' => $this->purpose, 'model' => $this->model], $worst / 1_000_000);
            } catch (LabBudgetRefused) {
                throw new SiteBudgetRefused('lab_budget_exceeded');
            }
            $id = (string) Str::uuid();
            DB::table('site_budget_calls')->insert([
                'id' => $id, 'session' => $this->session, 'subject' => $this->subject,
                'model' => $this->model, 'purpose' => $this->purpose,
                'reserved_micros' => $worst, 'created_at' => now(), 'call_key' => $callId,
            ]);
            $onReserved?->__invoke();

            return $id;
        });
    }

    public function record(float $actualUsd, array $usage = []): void
    {
        if ($this->admitted === null) {
            throw new SiteBudgetRefused('call_not_admitted');
        }
        $overrun = $this->settle($actualUsd, $usage, $this->admitted);
        $this->admitted = null;
        if ($overrun) {
            throw new SiteBudgetRefused('cost_exceeded_reservation');
        }
    }

    public function settleCall(string $callId, float $chargedUsd, array $usage = []): void
    {
        self::assertCallId($callId);
        if ($this->settle($chargedUsd, $usage, callId: $callId)) {
            throw new SiteBudgetRefused('cost_exceeded_reservation');
        }
    }

    private function settle(float $actualUsd, array $usage, ?string $id = null, ?string $callId = null): bool
    {
        $actual = self::micros($actualUsd);

        return $this->locked(function () use ($actual, $usage, $id, $callId): bool {
            $query = DB::table('site_budget_calls')->where('session', $this->session);
            $row = ($id !== null ? $query->where('id', $id) : $query->where('call_key', $callId))->first();
            if ($row === null || $row->actual_micros !== null) {
                throw new SiteBudgetRefused('call_not_admitted');
            }
            $this->assertScope($row);
            $this->ledger->recordCost($this->session, $this->purpose, $this->model, $actual / 1_000_000, $usage, $this->subject, (int) $row->reserved_micros / 1_000_000);
            DB::table('site_budget_calls')->where('id', $row->id)->update([
                'actual_micros' => $actual, 'settled_at' => now(),
            ]);

            return $actual > (int) $row->reserved_micros;
        });
    }

    private function assertScope(object $row): void
    {
        if ($row->session !== $this->session || $row->subject !== $this->subject || $row->model !== $this->model || $row->purpose !== $this->purpose) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
    }

    private static function assertCallId(string $id): void
    {
        if ($id === '' || strlen($id) > 191 || str_contains($id, "\0")) {
            throw new SiteBudgetRefused('invalid_scope');
        }
    }

    private function locked(Closure $work): mixed
    {
        return DB::transaction(function () use ($work): mixed {
            DB::table('site_budget_sessions')->insertOrIgnore(['session' => $this->session, 'created_at' => now()]);
            DB::table('site_budget_sessions')->where('session', $this->session)->lockForUpdate()->first();

            return $work();
        });
    }

    /**
     * The purposes one page cap covers. A Charlotte lane's design critic runs
     * INSIDE the build turn, so its spend counts against the build's page
     * limit as well as the session cap: the critique is part of building the
     * page, not a separate allowance.
     */
    public const PAGE_GROUP = ['site_build', 'site_critic'];

    /** @return list<string> */
    private function pagePurposes(): array
    {
        return in_array($this->purpose, self::PAGE_GROUP, true) ? self::PAGE_GROUP : [$this->purpose];
    }

    private function pageCap(): ?int
    {
        if ($this->purpose === 'advisor_turn') {
            return self::configuredCap(config('advisor_lab.turn_usd'));
        }
        if ($this->purpose === 'site_critic') {
            // The BUILD's cap, handed over by the build's own account; a critic
            // model's tier has no page limit of its own and never gets one.
            if ($this->pageLimitUsd === null) {
                throw new SiteBudgetRefused('model_budget_unavailable');
            }
            $cap = self::configuredCap($this->pageLimitUsd);
            if ($cap > self::configuredCap(config('lab.budget.sites.session_usd'))) {
                throw new SiteBudgetRefused('page_limit_invalid');
            }

            return $cap;
        }
        if (! in_array($this->purpose, ['site_build', 'flow_build'], true)) {
            return null;
        }

        $parts = explode('-', $this->model);
        if ($parts[0] !== 'claude' || ! isset($parts[1])) {
            throw new SiteBudgetRefused('model_budget_unavailable');
        }

        if ($this->purpose === 'site_build' && $this->pageLimitUsd !== null) {
            $override = self::configuredCap($this->pageLimitUsd);
            if ($override > self::configuredCap(config('lab.budget.sites.session_usd'))) {
                throw new SiteBudgetRefused('page_limit_invalid');
            }

            return $override;
        }

        $key = $this->purpose === 'site_build' ? 'lab.budget.sites.per_page_usd.' : 'lab.budget.flows.per_run_usd.';

        return self::configuredCap(config($key.$parts[1]));
    }

    /** Validate launch configuration without creating a reservation or a fake bill. */
    public function assertConfigured(): void
    {
        $this->caps();
    }

    /** Durable input for rehydrating the SDK account between worker calls. */
    public function snapshot(): array
    {
        [$sessionCap, $pageCap] = $this->caps();
        $this->expireReservations();

        return $this->locked(function () use ($sessionCap, $pageCap): array {
            if ($this->ledger->unpriced($this->session) !== 0) {
                throw new SiteBudgetRefused('unpriced_session');
            }
            $calls = DB::table('site_budget_calls')->where('session', $this->session)->orderBy('created_at')->limit(10001)->get();
            if ($calls->count() > 10000) {
                throw new SiteBudgetRefused('budget_history_limit');
            }
            $pageSpent = (float) DB::table('spend_ledger')->where('session', $this->session)->where('subject', $this->subject)
                ->whereIn('purpose', $this->pagePurposes())->sum('cost_usd');

            return [
                'session' => $this->session, 'subject' => $this->subject, 'model' => $this->model, 'purpose' => $this->purpose,
                'session_cap' => (float) ($sessionCap / 1_000_000), 'page_cap' => $pageCap === null ? null : (float) ($pageCap / 1_000_000),
                'spent' => $this->ledger->total($this->session), 'page_spent' => $pageSpent,
                'calls' => $calls->map(static fn (object $row): array => [
                    'id' => $row->id, 'call_key' => $row->call_key, 'subject' => $row->subject, 'purpose' => $row->purpose,
                    'reserved' => $row->reserved_micros / 1_000_000,
                    'actual' => $row->actual_micros === null ? null : $row->actual_micros / 1_000_000,
                ])->all(),
            ];
        });
    }

    /** Reconcile dead workers at their proven maximum, never a zero refund. */
    public function expireReservations(): int
    {
        return $this->locked(function (): int {
            $rows = DB::table('site_budget_calls')->where('session', $this->session)->whereNull('actual_micros')
                ->where('created_at', '<=', now()->subSeconds(self::reservationTtlSeconds()))->limit(1000)->get();
            foreach ($rows as $row) {
                $this->ledger->recordCost($this->session, $row->purpose, $row->model, $row->reserved_micros / 1_000_000, [
                    'call_id' => $row->call_key ?? $row->id, 'usage_known' => false, 'settlement' => 'expired_reserved_maximum',
                    'expiry_seconds' => self::reservationTtlSeconds(),
                ], $row->subject, $row->reserved_micros / 1_000_000);
                DB::table('site_budget_calls')->where('id', $row->id)->update(['actual_micros' => $row->reserved_micros, 'settled_at' => now()]);
            }

            return $rows->count();
        });
    }

    private function caps(): array
    {
        $price = config('lab.prices.models.'.$this->model);
        foreach (['input', 'output', 'cache_write', 'cache_read'] as $field) {
            $value = is_array($price) ? ($price[$field] ?? null) : null;
            if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value < 0) {
                throw new SiteBudgetRefused('model_price_unavailable');
            }
        }

        $key = str_starts_with($this->purpose, 'site_') ? 'lab.budget.sites.session_usd' : 'lab.budget.session_usd';

        return [self::configuredCap(config($key)), $this->pageCap()];
    }

    private static function configuredCap(mixed $usd): int
    {
        if ((! is_int($usd) && ! is_float($usd)) || ! is_finite((float) $usd) || $usd <= 0 || $usd >= 1_000_000) {
            throw new SiteBudgetRefused('model_budget_unavailable');
        }
        $micros = (int) floor($usd * 1_000_000);
        if ($micros < 1) {
            throw new SiteBudgetRefused('model_budget_unavailable');
        }

        return $micros;
    }

    private static function micros(float $usd): int
    {
        if (! is_finite($usd) || $usd < 0 || $usd >= 1_000_000) {
            throw new SiteBudgetRefused('invalid_cost');
        }

        // Conservative by < $0.000001/call; never round down across a hard cap.
        return (int) ceil($usd * 1_000_000);
    }
}
