<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteBudgetAccount;
use App\Lab\Sites\SiteBudgetObserver;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteSpendBudget;
use Prism\Harness\Contracts\CallCostObserver;
use Prism\Harness\Subagents\CallReservation;
use Prism\Harness\Subagents\CallSettlement;
use Prism\Harness\Subagents\RunContext;
use WeakMap;

/**
 * One SDK root per Charlotte turn; every call uses the existing durable gate.
 *
 * The builder's calls go to the build account. Charlotte's design critic is a
 * CHILD run of the same tree on the configured critic model: its calls go to
 * a `site_critic` account on the same session and lane, under the build's
 * page cap (SiteSpendBudget::PAGE_GROUP) and the session cap. That holds when
 * the builder runs on the critic's own model too: it is the child run that
 * makes a call the critic's. Any other model is refused.
 */
final class SiteCharlotteObserver implements CallCostObserver
{
    private ?SiteBudgetObserver $observer = null;

    private array $scope = [];

    /** @var WeakMap<RunContext, true> */
    private WeakMap $critics;

    public function __construct(private readonly SiteBudgetAccount $account, private readonly ?string $criticModel = null)
    {
        $this->critics = new WeakMap;
    }

    public function reserving(CallReservation $call, RunContext $run): void
    {
        if ($this->observer === null) {
            $this->scope = $this->account->snapshot();
            $this->observer = new SiteBudgetObserver($this->account, $this->scope['session'], $this->scope['model'], $run->rootRunId());
        }
        $scope = $this->scope;
        // The critic is the CHILD run (a lab lane is a page session, whose only
        // child is the critic), on the critic model. Not "a model other than
        // the builder's": a Haiku builder with the Haiku critic booked the
        // critic as site_build (run 579, critic_cost 0).
        if ($this->criticModel !== null && $call->model === $this->criticModel
            && $run->isChild() && ! isset($this->critics[$run])) {
            $this->observer->bind($run, new SiteSpendBudget($scope['session'], $scope['subject'], $this->criticModel, 'site_critic',
                pageLimitUsd: $scope['page_cap'] ?? throw new SiteBudgetRefused('model_budget_unavailable')));
            $this->critics[$run] = true;
        }
        $this->observer->reserving($call, $run);
    }

    public function settled(CallSettlement $call, RunContext $run): void
    {
        ($this->observer ?? throw new SiteBudgetRefused('call_not_admitted'))->settled($call, $run);
    }
}
