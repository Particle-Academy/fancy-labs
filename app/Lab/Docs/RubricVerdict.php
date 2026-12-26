<?php

declare(strict_types=1);

namespace App\Lab\Docs;

/**
 * A scored review of one document: five weighted dimensions, hard gates that
 * zero the score whatever the dimensions say, and the defects behind the numbers.
 *
 * The weights are the research document's proposed starting point
 * (.ai/knowledge/professional-office-agent-research.md) — explicitly not an
 * industry standard — and live here, in code, so the formula cannot drift with a
 * model's mood. The model scores dimensions and flags gates; this class does the
 * arithmetic.
 *
 * `judged = false` means the review could not happen (no renderer, reviewer
 * unreachable). That is an open question, never a score of zero: a lab that
 * records "could not look" as "looked and it was bad" reports defects it never saw.
 */
final readonly class RubricVerdict
{
    public const WEIGHTS = [
        'correctness' => 0.30,
        'visual_design' => 0.25,
        'editability' => 0.20,
        'audience_fit' => 0.15,
        'accessibility' => 0.10,
    ];

    public const GATES = [
        'corrupt',
        'missing_required_content',
        'wrong_calculation',
        'broken_required_feature',
        'clipped_or_unreadable',
    ];

    /**
     * @param  array<string, int>  $dimensions  0..100 per WEIGHTS key
     * @param  list<string>  $gatesHit
     * @param  list<array{location: string, dimension: string, severity: string, description: string}>  $defects
     * @param  array<string, mixed>  $usage  the REVIEWER's tokens — lab overhead, never the document's cost
     */
    private function __construct(
        public bool $judged,
        public array $dimensions,
        public array $gatesHit,
        public array $defects,
        public string $summary,
        public array $usage,
        public ?string $notJudgedBecause,
    ) {}

    /**
     * @param  array<string, mixed>  $dimensions
     * @param  list<string>  $gatesHit
     * @param  list<array<string, mixed>>  $defects
     * @param  array<string, mixed>  $usage
     */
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

    /** @param array<string, mixed> $usage */
    public static function notJudged(string $because, array $usage = []): self
    {
        return new self(false, [], [], [], '', $usage, $because);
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

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'judged' => $this->judged,
            'score' => $this->score(),
            'dimensions' => $this->dimensions,
            'gates_hit' => $this->gatesHit,
            'defects' => $this->defects,
            'summary' => $this->summary,
            'reviewer_usage' => $this->usage,
            'not_judged_because' => $this->notJudgedBecause,
        ];
    }
}
