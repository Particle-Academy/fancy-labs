<?php

declare(strict_types=1);

namespace App\Lab\FeaturesPython;

final class FeaturesPackages
{
    public const REPO = 'fancy-features-py';

    public const NAME = 'fancy-features';

    public static function find(string $repo): ?array
    {
        return $repo === self::REPO ? ['ecosystem' => 'pypi', 'name' => self::NAME, 'target' => 'venv'] : null;
    }
}
