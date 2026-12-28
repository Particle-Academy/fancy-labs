<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

final class RustPackages
{
    public const JSON = 'fancy-json-rs';

    public static function find(string $repo): ?array
    {
        return $repo === self::JSON ? ['ecosystem' => 'crates', 'name' => 'fancy-json', 'target' => 'rust-source'] : null;
    }
}
