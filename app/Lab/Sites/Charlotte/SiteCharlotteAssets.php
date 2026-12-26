<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Sites\SiteAssets;
use Charlotte\Policy\AssetCatalogue;

/** Resolve only the immutable approved image set pinned to this lane. */
final readonly class SiteCharlotteAssets implements AssetCatalogue
{
    public function __construct(private SiteCharlotteScope $scope) {}

    public function has(string $handle): bool
    {
        return (new SiteAssets)->forLane($this->scope->lane())->asset($handle) !== null;
    }

    public function catalogue(): array
    {
        return array_map(static fn (array $asset): array => array_intersect_key($asset, array_flip(['handle', 'alt', 'width', 'height'])),
            (new SiteAssets)->forLane($this->scope->lane())->catalogue()['assets']);
    }
}
