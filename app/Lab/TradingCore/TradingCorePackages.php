<?php

declare(strict_types=1);

namespace App\Lab\TradingCore;

final class TradingCorePackages
{
    public const REPO = 'fancy-trading-js';

    public const NAME = '@particle-academy/fancy-trading';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
