<?php

declare(strict_types=1);

namespace App\Lab\Certify;

/** Explicit fixture selections; website selections remain independent. */
final class SharedNpmPackages
{
    public const NAMES = [
        'fancy-file-commons' => '@particle-academy/fancy-file-commons',
        'fancy-doc-commons' => '@particle-academy/fancy-doc-commons',
        'fancy-auto-common' => '@particle-academy/fancy-auto-common',
    ];

    public static function find(string $repo): ?array
    {
        return isset(self::NAMES[$repo]) ? ['ecosystem' => 'npm', 'name' => self::NAMES[$repo], 'target' => 'fixture'] : null;
    }
}
