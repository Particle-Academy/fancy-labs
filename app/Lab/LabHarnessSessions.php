<?php

declare(strict_types=1);

namespace App\Lab;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessContexts;
use App\Lab\Sites\SiteSpendBudget;
use App\Models\User;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Sessions\Session;
use Prism\Harness\Subagents\RunContext;
use WeakMap;

/** Participant, fresh conversation and durable cost account for a discrete lab operation. */
final class LabHarnessSessions
{
    /** @var WeakMap<Session, FlowTools> */
    private WeakMap $flowTools;

    public function __construct(private readonly SiteHarnessContexts $contexts = new SiteHarnessContexts)
    {
        $this->flowTools = new WeakMap;
    }

    /** @return array{Session, RunContext} */
    public function open(string $mode, string $model, string $subject, ?string $budgetSession = null, ?FlowTools $tools = null): array
    {
        [$purpose, $prefix] = match ($mode) {
            'flow_build' => ['flow_build', 'flow-lab-build'],
            'flow_reviewer' => ['flow_review', 'flow-lab-review'],
            'draft_flow', 'draft_documents', 'draft_sites' => ['test_draft', 'draft-lab-'.$mode],
            'reference_describer' => ['reference_describe', 'reference-lab-describe'],
            default => throw new SiteBudgetRefused('invalid_scope'),
        };
        if (($mode === 'flow_build') !== ($tools !== null)) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        $definition = app(ModeRegistry::class)->resolve($mode);
        if ($definition->subagents !== []) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        $budget = new SiteSpendBudget($budgetSession ?? 'lab-'.bin2hex(random_bytes(12)), $subject, $model, $purpose);
        $context = $this->contexts->forAccount($budget, $definition->maxSteps, LabOutputAllowance::forModel($model), $definition->providerOptions);
        $participant = User::firstOrCreate(['email' => 'lab@flabs.local'], [
            'name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16))),
        ]);
        $session = PrismHarness::session($participant, $prefix.':'.bin2hex(random_bytes(12)))
            ->usingMode($mode)->usingProvider('anthropic')->usingModel($model);
        if ($tools !== null) {
            $this->flowTools[$session] = $tools;
        }

        return [$session, $context];
    }

    public function flowToolsFor(Session $session): ?FlowTools
    {
        return $this->flowTools[$session] ?? null;
    }
}
