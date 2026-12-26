<?php

declare(strict_types=1);

namespace App\Lab\Graph;

/** The selected renderer-neutral core uses the same artifact checks as adapters. */
final class GraphCoreCandidate extends GraphCandidate
{
    public const REPO = 'fancy-3d';

    public const NAME = '@particle-academy/fancy-3d';

    protected const LABEL = 'core';
}
