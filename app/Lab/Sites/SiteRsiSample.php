<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** One settled ordinary lane, after validating its saved review and capture evidence. */
final readonly class SiteRsiSample
{
    public function __construct(
        public int $testId,
        public string $digest,
        public string $split,
        public string $buildModel,
        public string $reviewModel,
        public SiteVerdict $verdict,
        public ?float $buildCost,
    ) {}
}
