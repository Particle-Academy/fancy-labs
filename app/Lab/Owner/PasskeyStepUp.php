<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use App\Models\User;
use ChangeCouncil\StepUp\OwnerAction;
use ChangeCouncil\StepUp\StepUp;
use ChangeCouncil\StepUp\StepUpRefused;

/**
 * The lab's answer to change-council's step-up hook (Council::requireStepUpUsing,
 * bound in LabCouncilServiceProvider): every gated owner action needs a fresh
 * passkey assertion bound to that action (OwnerStepUps).
 *
 * Which actions are gated is `lab.step_up.actions`, by default every owner
 * action change-council has (OwnerAction::ALL): approve, reject, override and
 * revoke a Change, member weights, member removal, the silence policies, a
 * member's project and the blocking threshold. The owner named the first six;
 * the other four change outcomes or what the council shows just as much, so
 * they are gated too. The list is configuration, so the owner can narrow it.
 *
 * What is signed is `{council: OwnerAction::toArray(), digest}`: the action,
 * the Change ref or member address, and the validated params.
 */
final class PasskeyStepUp implements StepUp
{
    public function __construct(private readonly OwnerStepUps $stepUps) {}

    public function required(mixed $principal, OwnerAction $action): bool
    {
        return (bool) config('lab.step_up.enabled', true)
            && in_array($action->action, (array) config('lab.step_up.actions', OwnerAction::ALL), true);
    }

    public function challenge(mixed $principal, OwnerAction $action): array
    {
        return $this->stepUps->begin($this->owner($principal), self::context($action));
    }

    public function verify(mixed $principal, OwnerAction $action, array $proof): array
    {
        return $this->stepUps->finish($this->owner($principal), self::context($action), $proof);
    }

    /** @return array{council: array<string, mixed>, digest: string} */
    public static function context(OwnerAction $action): array
    {
        return ['council' => $action->toArray(), 'digest' => $action->digest()];
    }

    private function owner(mixed $principal): User
    {
        return $principal instanceof User ? $principal : throw new StepUpRefused('no_owner');
    }
}
