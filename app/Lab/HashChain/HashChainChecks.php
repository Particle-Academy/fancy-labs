<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

use LabHashChain\Checks;

final class HashChainChecks
{
    public static function evaluate(array $matrix, array $candidate, int $exit): array
    {
        require_once HashChainHost::overlay().'/Provenance.php';
        require_once HashChainHost::overlay().'/Checks.php';

        return Checks::evaluate($matrix, $candidate, $exit);
    }
}
