<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use RuntimeException;
use Throwable;

/** An attempted engine identity is not execution credit. */
final class FlowMeasurementFault extends RuntimeException
{
    public function __construct(string $message, public readonly array $attempt, ?Throwable $previous = null)
    {
        parent::__construct('Lab Flow measurement fault: '.$message, 0, $previous);
    }
}
