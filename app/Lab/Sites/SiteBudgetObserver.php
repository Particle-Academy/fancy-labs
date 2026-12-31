<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Exceptions\CallRefused;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunContext;
use Throwable;
use WeakMap;

/** One observer per SDK ledger; each provider context has an explicit host account. */
final class SiteBudgetObserver implements CallCostObserver
{
    private WeakMap $accounts;

    private ?array $default = null;

    private array $calls = [];

    public function __construct(?SiteBudgetAccount $budget, private readonly string $root, ?string $model = null, private readonly ?string $sdkRoot = null)
    {
        $this->accounts = new WeakMap;
        if ($budget !== null) {
            $this->default = $this->scope($budget);
            if ($this->default['model'] !== $model) {
                throw new SiteBudgetRefused('invalid_scope');
            }
        }
    }

    public function bind(RunContext $run, SiteBudgetAccount $account): void
    {
        if ($run->rootRunId() !== ($this->sdkRoot ?? $this->root) || isset($this->accounts[$run])) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        $this->accounts[$run] = $this->scope($account);
    }

    private function scope(SiteBudgetAccount $account): array
    {
        $snapshot = $account->snapshot();
        if ($snapshot['session'] !== $this->root) {
            throw new SiteBudgetRefused('invalid_scope');
        }

        return ['account' => $account, 'model' => $snapshot['model'],
            'identity' => [$snapshot['session'], $snapshot['subject'], $snapshot['purpose'], $snapshot['model']]];
    }

    private function account(RunContext $run): array
    {
        // Unregistered descendants cannot silently inherit another page's account.
        $scope = $this->accounts[$run] ?? $this->default;
        if ($run->rootRunId() !== ($this->sdkRoot ?? $this->root) || $scope === null) {
            throw new SiteBudgetRefused('invalid_scope');
        }

        return $scope;
    }

    public function reserving(CallReservation $call, RunContext $run): void
    {
        $installed = false;
        try {
            $scope = $this->account($run);
            if ($call->callId === '' || strlen($call->callId) > 191 || str_contains($call->callId, "\0")
                || $call->provider !== 'anthropic' || $call->model !== $scope['model']
                || ! in_array($call->kind, ['text', 'structured', 'stream'], true)) {
                throw new SiteBudgetRefused('invalid_scope');
            }
            $tuple = [$scope['identity'], $call->provider, $call->model, $call->kind, $call->worstCaseUsd];
            if (isset($this->calls[$call->callId])) {
                $prior = $this->calls[$call->callId];
                if ($prior['tuple'] !== $tuple) {
                    throw new SiteBudgetRefused('budget_account_mismatch');
                }
                if ($prior['settled']) {
                    throw new SiteBudgetRefused('call_already_settled');
                }
            } elseif (count($this->calls) >= 10000) {
                throw new SiteBudgetRefused('budget_history_limit');
            }
            $scope['account']->reserveCall($call->callId, $call->worstCaseUsd, function () use ($call, $scope, $tuple, &$installed): void {
                if (! isset($this->calls[$call->callId])) {
                    $this->calls[$call->callId] = ['tuple' => $tuple, 'account' => $scope['account'], 'settled' => false];
                    $installed = true;
                }
            });
        } catch (Throwable $error) {
            if ($installed) {
                unset($this->calls[$call->callId]);
            }
            $code = $error instanceof SiteBudgetRefused ? $error->code()
                : ($error instanceof SiteRefused ? $error->reason : 'call_refused_by_host');
            throw new CallRefused($code);
        }
    }

    public function settled(CallSettlement $call, RunContext $run): void
    {
        $scope = $this->account($run);
        $pending = $this->calls[$call->callId] ?? null;
        if ($pending === null || $pending['settled'] || $pending['tuple'][0] !== $scope['identity']) {
            throw new SiteBudgetRefused('call_not_admitted');
        }
        if (! in_array($call->outcome, ['completed', 'failed', 'abandoned'], true)
            || ($call->usageKnown && $call->usage === null)) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        // The released Anthropic stream handler substitutes Usage(0, 0) when
        // no usage arrived. Its "known" flag cannot make that a free call.
        $zeroUsage = ($call->usage !== null && $call->usage->promptTokens < 1)
            || ($call->outcome === 'completed' && $call->chargedUsd === 0.0);
        $interrupted = $pending['tuple'][3] === 'stream' && $call->outcome !== 'completed';
        $known = $call->usageKnown && ! $zeroUsage && ! $interrupted;
        $charged = $zeroUsage || $interrupted ? max($pending['tuple'][4], $call->chargedUsd) : $call->chargedUsd;
        if (! $known && $charged < $pending['tuple'][4]) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        $detail = [...($call->usage?->toArray() ?? []), 'call_id' => $call->callId, 'kind' => $pending['tuple'][3],
            'usage_known' => $known, 'outcome' => $call->outcome,
            'settlement' => $zeroUsage ? 'zero_usage_reserved_maximum' : ($interrupted ? 'interrupted_stream_reserved_maximum' : ($known ? 'priced_usage' : 'reserved_maximum'))];
        if (! $known) {
            $detail['cost_estimated'] = true;
        }
        if ($zeroUsage || $interrupted) {
            $detail['sdk_usage_known'] = $call->usageKnown;
            $detail['sdk_charged_usd'] = $call->chargedUsd;
        }
        try {
            // Settlement remains possible after an RSI stop. The SDK's priced
            // USD is authoritative for complete input/output usage. Interrupted,
            // unknown or zero usage consumes the proven maximum without lowering
            // a larger bill already observed.
            $pending['account']->settleCall($call->callId, $charged, $detail);
        } catch (SiteBudgetRefused $error) {
            if ($error->code() === 'cost_exceeded_reservation') {
                $this->calls[$call->callId]['settled'] = true;
            }
            throw $error;
        }
        $this->calls[$call->callId]['settled'] = true;
        if (($zeroUsage || $interrupted) && $charged > $call->chargedUsd) {
            // SDK settlement has already occurred. Keep its shared ledger in
            // step with the conservative host charge before a continuation.
            $run->ledger->recordCost($charged - $call->chargedUsd);
        }
    }
}
