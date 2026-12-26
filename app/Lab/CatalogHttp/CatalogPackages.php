<?php

declare(strict_types=1);

namespace App\Lab\CatalogHttp;

final class CatalogPackages
{
    public const REPO = 'fancy-catalog-js';

    public const NAME = '@particle-academy/fancy-catalog';

    public const PHP_REPO = 'laravel-catalog';

    public const PHP_NAME = 'particle-academy/laravel-catalog';

    public static function find(string $repo): ?array
    {
        return match ($repo) {
            self::REPO => ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'],
            self::PHP_REPO => ['ecosystem' => 'packagist', 'name' => self::PHP_NAME, 'runtime' => 'php'],
            default => null,
        };
    }
}
