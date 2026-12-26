<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rubrics;

/** One rubric variant at one version: criteria (shared) plus this variant's phrasing. */
final class Rubric
{
    /**
     * @param  array<string, array{name:string, weight:float, method:string, unit:string, source:string}>  $criteria
     * @param  array<string, array<string,mixed>>  $phrasing  criterion => question + levels|deductions
     */
    public function __construct(
        public readonly string $id,
        public readonly int $version,
        public readonly string $variant,
        public readonly array $scale,
        public readonly array $criteria,
        public readonly array $phrasing,
        public readonly string $digest,
    ) {}

    /** @return list<string> */
    public function judgedCriteria(): array
    {
        return array_values(array_filter(array_keys($this->criteria), fn (string $id): bool => in_array($this->criteria[$id]['method'], ['judged', 'checklist'], true)));
    }

    /** @return array<string,float> */
    public function weights(): array
    {
        return array_map(static fn (array $c): float => (float) $c['weight'], $this->criteria);
    }

    /** The criterion as the judge reads it: the question plus its anchors or deductions. */
    public function prompt(string $criterion): string
    {
        $p = $this->phrasing[$criterion];
        $out = $p['question'];
        if (isset($p['exclusions'])) {
            $out .= "\n".$p['exclusions'];
        }
        if (isset($p['levels'])) {
            $out .= "\nScore on this scale:";
            foreach ($p['levels'] as $level => $anchor) {
                $out .= "\n  {$level}: {$anchor}";
            }
        }
        if (isset($p['deductions'])) {
            $out .= "\nDefect classes, 0.25 each:";
            foreach ($p['deductions'] as $i => $d) {
                $out .= "\n  ".($i + 1).". {$d}";
            }
        }
        if (($p['evidence'] ?? null) === 'quotes') {
            $out .= "\nFirst quote the exact passages you rely on, then give your reasoning, then the score.";
        }
        if (isset($p['examples'])) {
            $out .= "\nWorked examples (other sites, not this one):";
            foreach ($p['examples'] as $i => $e) {
                $label = match ($e['kind']) {
                    'boundary' => ' (on the boundary)',
                    'counterexample' => ' (counter-example)',
                    default => '',
                };
                $out .= "\n  Example ".($i + 1)."{$label}: {$e['case']}\n    Rationale: {$e['rationale']}\n    Score: {$e['score']}";
            }
        }

        return $out;
    }

    /** @return array<string,mixed> */
    public function definition(): array
    {
        return ['id' => $this->id, 'version' => $this->version, 'variant' => $this->variant, 'scale' => $this->scale,
            'criteria' => $this->criteria, 'phrasing' => $this->phrasing];
    }
}
