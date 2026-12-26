<?php

declare(strict_types=1);

namespace App\Lab\Heuristics;

final class CollectorPackages
{
    public const REPO = 'fancy-heuristics-js';

    public const NAME = '@particle-academy/fancy-heuristics-js';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
