<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\LabOutputAllowance;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;

/** One in-process root per durable session, rehydrated from the DB truth. */
final class SiteHarnessContexts
{
    private array $roots = [];

    public function forAccount(SiteBudgetAccount $account, int $maxSteps = 12, int $maxOutput = 2048, array $providerOptions = []): RunContext
    {
        if ($maxSteps < 1 || $maxSteps > 10000 || $maxOutput < 1) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        $snapshot = $account->snapshot();
        $pricing = SiteHarnessPricing::forModel($snapshot['model'], $providerOptions);
        $maxOutputPerCall = LabOutputAllowance::forModel($snapshot['model']);
        $key = $snapshot['session'];
        if (! isset($this->roots[$key])) {
            $observer = new SiteBudgetObserver(null, $key);
            $this->roots[$key] = [
                'context' => RunContext::root($key, new RunBudget(10000, maxCostUsd: $snapshot['session_cap'], maxOutputTokensPerCall: $maxOutputPerCall), pricing: $pricing, observer: $observer),
                'observer' => $observer,
                'pending' => [],
            ];
        }
        $entry = &$this->roots[$key];
        $root = $entry['context'];
        if ($root->budget->maxCostUsd !== $snapshot['session_cap'] || $root->budget->maxOutputTokensPerCall !== $maxOutputPerCall) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        $calls = array_column($snapshot['calls'], null, 'id');
        // These tokens represent reservations left by other/interrupted workers.
        // A live SDK call must finish before another scope asks for a context.
        $seeded = array_sum(array_column($entry['pending'], 'reserved'));
        if (abs($root->ledger->reservedCostUsd() - $seeded) > 0.0000001) {
            throw new SiteBudgetRefused('call_already_admitted');
        }
        foreach ($entry['pending'] as $id => $pending) {
            if (! isset($calls[$id])) {
                throw new SiteBudgetRefused('budget_account_mismatch');
            }
            if ($calls[$id]['actual'] !== null) {
                $root->ledger->settleCost($pending['token'], $calls[$id]['actual']);
                unset($entry['pending'][$id]);
            }
        }
        $delta = $snapshot['spent'] - $root->ledger->costUsd();
        if ($delta < -0.0000001) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        if ($delta > 0) {
            $root->ledger->recordCost($delta);
        }
        $pageReserved = 0.0;
        foreach ($calls as $id => $call) {
            if ($call['actual'] !== null) {
                continue;
            }
            if (! isset($entry['pending'][$id])) {
                $entry['pending'][$id] = ['token' => $root->ledger->reserveCost($root->budget, $call['reserved']), 'reserved' => $call['reserved']];
            }
            if ($call['subject'] === $snapshot['subject'] && $call['purpose'] === $snapshot['purpose']) {
                $pageReserved += $call['reserved'];
            }
        }
        $allowance = null;
        if ($snapshot['page_cap'] !== null) {
            if ($snapshot['page_spent'] > $snapshot['page_cap']) {
                throw new SiteBudgetRefused('page_budget_exceeded');
            }
            // RunLedger compares TOTAL settled+reserved against an absolute
            // ceiling. Offset other pages' open reservations so this page's
            // own remainder is consumed once, while the parent caps the root.
            $allowance = $snapshot['page_cap'] - $snapshot['page_spent'] + $root->ledger->reservedCostUsd() - $pageReserved;
        }
        $child = (new RunBudget($maxSteps, maxCostUsd: $allowance, maxOutputTokensPerCall: $maxOutput))
            ->nestedWithin($root->budget, $root->ledger);

        $run = new RunContext(ledger: $root->ledger, budget: $child, pricing: $pricing);
        $entry['observer']->bind($run, $account);

        return $run;
    }
}
