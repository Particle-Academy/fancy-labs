<?php

declare(strict_types=1);

namespace App\Lab\CatalogPython;

final class CatalogPackages
{
    public const REPO = 'fancy-catalog-py';

    public const NAME = 'fancy-catalog';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'pypi', 'name' => self::NAME, 'target' => 'venv'] : null;
    }
}
