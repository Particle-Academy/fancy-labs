<?php

declare(strict_types=1);

namespace App\Lab\NativeUi;

final class NativePackages
{
    public const REPO = 'react-native-fancy';

    public const NAME = '@particle-academy/react-native-fancy';

    public const GITHUB = 'Particle-Academy/react-native-fancy';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'npm', 'name' => self::NAME, 'target' => 'fixture', 'runtime' => 'node'] : null;
    }
}
