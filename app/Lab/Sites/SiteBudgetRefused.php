<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use RuntimeException;

final class SiteBudgetRefused extends RuntimeException
{
    public function __construct(private readonly string $errorCode)
    {
        parent::__construct('Site budget refused: '.$errorCode.'.');
    }

    public function code(): string
    {
        return $this->errorCode;
    }
}
