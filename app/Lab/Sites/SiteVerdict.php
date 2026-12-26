<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/**
 * A scored review of one built page: five weighted dimensions, gates that zero
 * the score, and the defects behind the numbers. The website-builder twin of
 * `App\Lab\Docs\RubricVerdict` (.ai/plans/website-builder-agent.md).
 *
 * The model scores the dimensions and flags gates; this class does the
 * arithmetic. A gate the lab can MEASURE (overflow at a phone width, from the
 * capture) is set from the measurement by {@see withMeasured()}, so a reviewer
 * who missed a sideways scroll cannot pass it.
 *
 * `judged = false` means the review could not happen. That is an open question,
 * never a zero.
 */
final readonly class SiteVerdict
{
    public const WEIGHTS = [
        'brief_fit' => 0.25,
        'visual_design' => 0.25,
        'responsive' => 0.20,
        'accessibility' => 0.15,
        'editability' => 0.15,
    ];

    public const GATES = [
        'broken_render',
        'mobile_overflow',
        'invented_fact',
        'missing_required_fact',
        'unreadable_contrast',
    ];

    /** The professional bar: overall, and the two dimensions a page cannot hide behind. */
    public const BAR = 85.0;

    public const DIMENSION_FLOOR = 80;

    /** The narrowest width judged; overflow there is the mobile gate. */
    public const PHONE_WIDTH = 375;

    /**
     * @param  array<string,int>  $dimensions
     * @param  list<string>  $gatesHit
     * @param  list<array<string,string>>  $defects
     * @param  array<string,mixed>  $usage  the REVIEWER's tokens, never the page's cost
     */
    private function __construct(
        public bool $judged,
        public array $dimensions,
        public array $gatesHit,
        public array $defects,
        public string $summary,
        public array $usage,
        public ?string $notJudgedBecause,
        public array $measured = [],
    ) {}

    public static function judged(array $dimensions, array $gatesHit, array $defects, string $summary, array $usage = []): self
    {
        $clean = [];
        foreach (array_keys(self::WEIGHTS) as $key) {
            $clean[$key] = max(0, min(100, (int) round((float) ($dimensions[$key] ?? 0))));
        }

        return new self(
            true,
            $clean,
            array_values(array_unique(array_values(array_intersect($gatesHit, self::GATES)))),
            array_values(array_map(static fn (array $d): array => [
                'location' => (string) ($d['location'] ?? ''),
                'dimension' => (string) ($d['dimension'] ?? ''),
                'severity' => (string) ($d['severity'] ?? ''),
                'description' => (string) ($d['description'] ?? ''),
            ], array_slice($defects, 0, 12))),
            $summary,
            $usage,
            null,
        );
    }

    public static function notJudged(string $because, array $usage = []): self
    {
        return new self(false, [], [], [], '', $usage, $because);
    }

    /**
     * Apply what the capture measured. `$measured` is keyed by viewport width:
     * `['375' => ['scrollWidth' => int, 'viewportWidth' => int], ...]`.
     */
    public function withMeasured(array $measured): self
    {
        $gates = $this->gatesHit;
        $phone = $measured[(string) self::PHONE_WIDTH] ?? $measured[self::PHONE_WIDTH] ?? null;

        if (is_array($phone) && (int) ($phone['scrollWidth'] ?? 0) > (int) ($phone['viewportWidth'] ?? self::PHONE_WIDTH)) {
            $gates[] = 'mobile_overflow';
        }

        return new self($this->judged, $this->dimensions, array_values(array_unique($gates)), $this->defects, $this->summary, $this->usage, $this->notJudgedBecause, $measured);
    }

    /** The weighted score 0..100; 0 when any gate is hit; null when not judged. */
    public function score(): ?float
    {
        if (! $this->judged) {
            return null;
        }
        if ($this->gatesHit !== []) {
            return 0.0;
        }

        $total = 0.0;
        foreach (self::WEIGHTS as $key => $weight) {
            $total += $weight * ($this->dimensions[$key] ?? 0);
        }

        return round($total, 1);
    }

    /** True / false against the bar; null when the page was not judged. */
    public function professional(): ?bool
    {
        $score = $this->score();
        if ($score === null) {
            return null;
        }

        return $score >= self::BAR
            && ($this->dimensions['visual_design'] ?? 0) >= self::DIMENSION_FLOOR
            && ($this->dimensions['responsive'] ?? 0) >= self::DIMENSION_FLOOR;
    }

    public function toArray(): array
    {
        return [
            'judged' => $this->judged,
            'score' => $this->score(),
            'professional' => $this->professional(),
            'dimensions' => $this->dimensions,
            'gates_hit' => $this->gatesHit,
            'defects' => $this->defects,
            'summary' => $this->summary,
            'measured' => $this->measured,
            'reviewer_usage' => $this->usage,
            'not_judged_because' => $this->notJudgedBecause,
        ];
    }
}
