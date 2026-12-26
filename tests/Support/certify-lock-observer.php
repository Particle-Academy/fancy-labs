<?php

declare(strict_types=1);

// Loaded only after the worker's testing/root/SQLite/policy guards. Production
// never includes this function: the positive fixture delegates native flock.

namespace App\Lab\Certify;

use Tests\Support\CertifyWorkerProtocol;

function flock(mixed $stream, int $operation, ?int &$wouldBlock = null): bool
{
    return CertifyWorkerProtocol::flock($stream, $operation, $wouldBlock);
}
