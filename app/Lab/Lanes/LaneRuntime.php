<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

/**
 * The runtime the current lane runs on, bound in the container for the length
 * of the lane.
 *
 * Unbound — an authored brief run from a lab page, or a test run before lanes —
 * means `php`, which is what every run was before lanes existed.
 */
final readonly class LaneRuntime
{
    public function __construct(public string $name) {}

    public static function current(): self
    {
        return app()->bound(self::class) ? app(self::class) : new self('php');
    }
}
