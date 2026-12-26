<?php

declare(strict_types=1);

namespace App\Lab\Devtools;

final class DevtoolsPackages
{
    public const REPO = 'fancy-devtools';

    public const NAME = '@particle-academy/fancy-devtools';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
