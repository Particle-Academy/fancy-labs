<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

final class HashChainPackages
{
    public const REPO = 'fancy-hash-chain';

    public const NAME = 'particle-academy/fancy-hash-chain';

    public static function all(): array
    {
        return [self::REPO => ['ecosystem' => 'packagist', 'name' => self::NAME, 'target' => 'host']];
    }

    public static function find(string $repo): ?array
    {
        return self::all()[$repo] ?? null;
    }
}
