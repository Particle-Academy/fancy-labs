<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Models\User;
use Prism\Harness\Facades\PrismHarness;
use Prism\Harness\Modes\ModeRegistry;
use Prism\Prism\Contracts\Schema;

/** A fresh conversation for each role; the durable budget alone is shared. */
final class SiteHarnessSessions
{
    public const BUILD_TOOLS = ['cms_describe', 'cms_icons', 'cms_assets', 'cms_apply', 'cms_get', 'cms_changes_since', 'cms_finish'];

    public static function open(string $mode, string $model, SiteCallBudget $budget, SiteHarnessContexts $contexts, ?int $laneId = null, ?Schema $schema = null): array
    {
        if (! $budget instanceof SiteBudgetAccount) {
            throw new SiteBudgetRefused('budget_account_unavailable');
        }
        $purpose = match ($mode) {
            'site_builder' => 'site_build', 'site_reviewer' => 'site_review', 'site_improver' => 'site_improve',
            default => throw new SiteBudgetRefused('invalid_scope'),
        };
        if ($purpose !== 'site_build') {
            SiteStructuredSchema::assertSupported($schema);
        }
        $snapshot = $budget->snapshot();
        if ($snapshot['model'] !== $model || $snapshot['purpose'] !== $purpose
            || ($laneId !== null && ($laneId < 1 || $snapshot['subject'] !== 'lane-'.$laneId))) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        $definition = app(ModeRegistry::class)->resolve($mode);
        if ($definition->subagents !== []) {
            throw new SiteBudgetRefused('invalid_scope');
        }
        $run = $contexts->forAccount($budget, maxSteps: $definition->maxSteps, maxOutput: 4096, providerOptions: $definition->providerOptions);
        $participant = User::firstOrCreate(['email' => 'lab@flabs.local'],
            ['name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16)))]);
        $role = match ($purpose) {
            'site_build' => 'build', 'site_review' => 'review', 'site_improve' => 'improve'
        };
        $scope = 'sites-lab-'.$role.':'.($laneId ?? 'proposal').':'.bin2hex(random_bytes(12));
        $session = PrismHarness::session($participant, $scope)->usingMode($mode)->usingProvider('anthropic')->usingModel($model);

        return [$session, $run];
    }
}
