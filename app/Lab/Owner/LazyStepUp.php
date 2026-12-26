<?php

declare(strict_types=1);

namespace App\Lab\Owner;

use ChangeCouncil\StepUp\OwnerAction;
use ChangeCouncil\StepUp\StepUp;
use Closure;

/**
 * Hands Council::requireStepUpUsing() a step-up that is built on first use,
 * so the relying party (and its validation) is not constructed at boot for
 * every request and command that never makes an owner decision.
 */
final class LazyStepUp implements StepUp
{
    private ?StepUp $inner = null;

    /** @param Closure(): StepUp $make */
    public function __construct(private readonly Closure $make) {}

    public function required(mixed $principal, OwnerAction $action): bool
    {
        return $this->inner()->required($principal, $action);
    }

    public function challenge(mixed $principal, OwnerAction $action): array
    {
        return $this->inner()->challenge($principal, $action);
    }

    public function verify(mixed $principal, OwnerAction $action, array $proof): array
    {
        return $this->inner()->verify($principal, $action, $proof);
    }

    private function inner(): StepUp
    {
        return $this->inner ??= ($this->make)();
    }
}
