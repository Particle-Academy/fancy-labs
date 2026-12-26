<?php

declare(strict_types=1);

namespace App\Lab\Pwa;

final class PwaPackages
{
    public const REPO = 'fancy-pwa';

    public const NAME = '@particle-academy/fancy-pwa';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
