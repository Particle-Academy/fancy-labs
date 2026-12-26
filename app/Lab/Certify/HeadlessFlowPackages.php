<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/** The entrypoints executed by lanes/node/flow-runner.mjs, not its optional peers. */
final class HeadlessFlowPackages
{
    public const NAMES = ['@particle-academy/fancy-flow'];

    /** Only unmeasured dependency-closure claims are corrected; actual measurements survive. */
    public static function dependencyClaim(array $entry, string $lab, string $runtime, array $stack): bool
    {
        return $lab === 'flow' && $runtime === 'node'
            && ($stack['engine']['name'] ?? null) === '@particle-academy/fancy-flow'
            && ! array_key_exists('used_packages', $stack['engine'])
            && ($entry['ecosystem'] ?? null) === 'npm'
            && is_string($entry['name'] ?? null)
            && ! in_array($entry['name'] ?? null, self::NAMES, true);
    }
}
