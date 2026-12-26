<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteHarnessPricing;
use Charlotte\Critique\CriticMode;
use Charlotte\Critique\CritiqueSettings;
use Charlotte\Guide\BuilderMode;
use Charlotte\Runtime\Turn;
use Charlotte\Runtime\TurnContextFactory;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Harness\Subagents\RunBudget;
use Prism\Harness\Subagents\RunContext;

/** Per-turn limits and durable admission; Charlotte composes its own runtime. */
final readonly class SiteCharlotteContexts implements TurnContextFactory
{
    public function __construct(private SiteCharlotteScope $scope, private ModeRegistry $modes) {}

    public function forTurn(Turn $turn): RunContext
    {
        $session = $turn->session;
        $this->scope->page($session->tenant, $session->page);
        $budget = $this->scope->budget();
        $account = $budget->snapshot();
        $mode = $this->modes->resolve(BuilderMode::NAME);
        if ($session->provider !== 'anthropic' || $session->model !== $account['model']
            || $account['subject'] !== 'lane-'.$this->scope->lane() || $account['purpose'] !== 'site_build'
            || $turn->harness->mode() !== BuilderMode::NAME || $turn->harness->provider() !== $session->provider
            || $turn->harness->model() !== $session->model || $mode->subagents !== []) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        $settings = config('prism-harness.agent');
        $requested = $turn->harness->maxSteps();
        $steps = $requested ?? $mode->maxSteps;
        if ($requested !== null && isset($settings['max_steps_ceiling'])) {
            $steps = min($steps, $settings['max_steps_ceiling']);
        }

        $pricing = SiteHarnessPricing::forModel($session->model, $mode->providerOptions);
        // Charlotte's design critic runs on this same tree, on its own model.
        // Priced from the same lab.prices table; an unpriced critic model is
        // left out, so the harness refuses the critic (recorded as a
        // critique outcome) and never the build.
        $critic = CritiqueSettings::fromConfig(config())->modelFor($session->provider, $session->model);
        if ($critic !== $session->model) {
            try {
                $pricing = array_replace_recursive($pricing, SiteHarnessPricing::forModel($critic, $this->modes->resolve(CriticMode::NAME)->providerOptions));
            } catch (SiteBudgetRefused) {
                // unpriced: the critic is refused, the build is not
            }
        }

        return RunContext::root('charlotte-'.$session->id, new RunBudget(
            maxSteps: $steps,
            maxCostUsd: min($account['session_cap'], $account['page_cap'] ?? $account['session_cap']),
            maxSeconds: $settings['max_seconds'] ?? null,
            maxOutputTokensPerCall: self::maxOutputPerCall($session->model),
        ), pricing: $pricing,
            observer: new SiteCharlotteObserver($budget, $critic));
    }

    /**
     * The tree's output cap per provider call, by the builder's model tier
     * (`lab.budget.sites.max_output_tokens_per_call`, keyed like per_page_usd).
     * It counts THINKING too. Haiku 5.5 thinks adaptively by default, and at
     * the old flat 4096 one call spent 4000 thinking, every continuation hit
     * the cap again, and run 581 ended output_limit. A token cap, not a cost
     * cap: the page and session caps still bound every reservation.
     */
    public static function maxOutputPerCall(string $model): int
    {
        $caps = (array) config('lab.budget.sites.max_output_tokens_per_call', []);
        $cap = $caps[explode('-', $model)[1] ?? ''] ?? $caps['default'] ?? 4096;

        return is_numeric($cap) ? max(1024, min(65536, (int) $cap)) : 4096;
    }
}
