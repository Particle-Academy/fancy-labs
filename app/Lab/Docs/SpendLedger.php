<?php

declare(strict_types=1);

namespace App\Lab\Docs;

use App\Lab\Spend\LabBudgetRefused;
use App\Lab\Spend\LabBudgets;
use App\Lab\Spend\SpendAlerts;
use App\Lab\Spend\SpendAttribution;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Records what each model call cost and stops a session at its budget.
 *
 * The owner's cap is hard ("$15 tops"), so the guard is checked BEFORE a call
 * that would spend, against what has already been spent. It cannot know a call's
 * cost in advance; `assertRoomFor` takes an estimate, and the session total is
 * always the recorded truth.
 *
 * This is the lab's ONE spend tracker (App\Lab\Spend): every paid call is a row
 * here, and each row is attributed when it is booked -- lab, kind, test, run,
 * lane, provider, the approval it ran under and the budget it is linked to --
 * with what was reserved for it beside what it cost. Alerts are evaluated once
 * the row is committed, never inside the caller's transaction: on Postgres a
 * failed statement there would abort the booking itself.
 */
final class SpendLedger
{
    /** Store the harness's already-priced call, including tiers/overhead/geo. */
    public function recordCost(string $session, string $purpose, string $model, float $costUsd, array $usage, ?string $subject = null, ?float $reservedUsd = null): void
    {
        if (! is_finite($costUsd) || $costUsd < 0 || $costUsd >= 1_000_000) {
            throw new InvalidArgumentException('A recorded cost must be finite, nonnegative and fit the ledger.');
        }
        $this->insert($session, $purpose, $model, $subject, $usage, round($costUsd, 6), $reservedUsd);
    }

    /** @param array<string, mixed> $usage a Prism Usage->toArray() */
    public function record(string $session, string $purpose, string $model, array $usage, ?string $subject = null, ?float $reservedUsd = null): ?float
    {
        $cost = TokenCost::of($model, $usage);
        $this->insert($session, $purpose, $model, $subject, $usage, $cost, $reservedUsd);

        return $cost;
    }

    private function insert(string $session, string $purpose, string $model, ?string $subject, array $usage, ?float $cost, ?float $reservedUsd): void
    {
        $attributed = SpendAttribution::derive($session, $subject, $purpose, $model);
        $budgets = new LabBudgets;
        DB::table('spend_ledger')->insert([
            'session' => $session,
            'purpose' => $purpose,
            'model' => $model,
            'subject' => $subject,
            'usage' => json_encode($usage, JSON_THROW_ON_ERROR),
            'cost_usd' => $cost,
            'created_at' => now(),
            ...$attributed,
            'budget_id' => $budgets->linkFor([...$attributed, 'purpose' => $purpose, 'model' => $model]),
            'reserved_usd' => $reservedUsd === null ? null : round($reservedUsd, 6),
            'source' => 'live',
        ]);
        DB::afterCommit(static function (): void {
            try {
                (new SpendAlerts)->evaluate();
            } catch (Throwable $e) {
                // An alert that could not be evaluated is retried by the next
                // booking and by every page load; it never un-books a call.
                report($e);
            }
        });
    }

    /** Everything a session has spent so far, priced calls only. */
    public function total(string $session): float
    {
        return round((float) DB::table('spend_ledger')->where('session', $session)->sum('cost_usd'), 6);
    }

    /** How many recorded calls had no price -- a ledger with gaps must say so. */
    public function unpriced(string $session): int
    {
        return DB::table('spend_ledger')->where('session', $session)->whereNull('cost_usd')->count();
    }

    public function remaining(string $session): float
    {
        return round((float) config('lab.budget.session_usd') - $this->total($session), 6);
    }

    /**
     * Refuse a call that would take the session, or any lab budget the call
     * matches, past its cap.
     *
     * @param  array{purpose?: string, model?: string, subject?: ?string}  $call  what the call is, for matching lab budgets
     */
    public function assertRoomFor(string $session, float $estimatedUsd, array $call = []): void
    {
        if ($estimatedUsd > $this->remaining($session)) {
            throw new RuntimeException(sprintf(
                'Budget: session "%s" has spent $%.4f of $%.2f; a call estimated at $%.4f would exceed it. Stopping to report.',
                $session,
                $this->total($session),
                (float) config('lab.budget.session_usd'),
                $estimatedUsd,
            ));
        }
        $purpose = (string) ($call['purpose'] ?? '');
        $model = (string) ($call['model'] ?? '');
        try {
            (new LabBudgets)->assertRoomFor([...SpendAttribution::derive($session, $call['subject'] ?? null, $purpose, $model), 'purpose' => $purpose, 'model' => $model], $estimatedUsd);
        } catch (LabBudgetRefused $refused) {
            throw new RuntimeException('Budget: '.$refused->getMessage(), 0, $refused);
        }
    }

    /** The per-document ceiling for a model, by family; null if the family has none. */
    public static function ceilingFor(string $model): ?float
    {
        foreach ((array) config('lab.budget.per_document_usd') as $family => $usd) {
            if (str_contains($model, (string) $family)) {
                return (float) $usd;
            }
        }

        return null;
    }
}
