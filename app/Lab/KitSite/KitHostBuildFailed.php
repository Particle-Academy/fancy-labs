<?php

declare(strict_types=1);

namespace App\Lab\KitSite;

use RuntimeException;

/** The golden host did not build. A structural fail of the lane that needed it, with its log. */
final class KitHostBuildFailed extends RuntimeException
{
    public function __construct(public readonly string $step, public readonly string $log, string $tail)
    {
        parent::__construct("The kit site host did not build: step '{$step}' failed. Log: {$log}\n{$tail}");
    }
}
