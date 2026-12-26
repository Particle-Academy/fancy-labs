<?php

declare(strict_types=1);

namespace App\Lab\Map;

use App\Lab\Graph\GraphCandidate;

/** The selected fancy-map, held to the packed-artifact checks the graph peers use. */
final class MapCandidate extends GraphCandidate
{
    public const REPO = MapPackages::REPO;

    public const NAME = MapPackages::NAME;

    protected const LABEL = 'test package fancy-map';
}
