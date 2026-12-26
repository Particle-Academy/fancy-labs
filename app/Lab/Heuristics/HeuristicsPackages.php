<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

/** Only the Python candidate earns credit; the browser peers are released fixtures. */
final class HeuristicsPackages
{
    public const REPO = 'fancy-heuristics-py';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'pypi', 'name' => 'fancy-heuristics', 'target' => 'venv'] : null;
    }
}
