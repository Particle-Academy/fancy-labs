<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use RuntimeException;

/** A run that is still running, or that evidence elsewhere depends on, is not deleted. */
final class RunNotDeletable extends RuntimeException
{
    /** @param list<string> $reasons */
    public function __construct(public readonly int $runId, public readonly array $reasons)
    {
        parent::__construct("Run {$runId} was not deleted: ".implode(' ', $reasons));
    }
}
