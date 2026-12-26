<?php

declare(strict_types=1);

namespace App\Lab\Audio;

final class AudioPackages
{
    public const REPO = 'fancy-audio';

    public const NAME = '@particle-academy/fancy-audio';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
