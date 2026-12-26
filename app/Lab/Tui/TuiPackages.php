<?php

declare(strict_types=1);

namespace App\Lab\Tui;

final class TuiPackages
{
    public const REPO = 'fancy-tui';

    public const NAME = '@particle-academy/fancy-tui';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
