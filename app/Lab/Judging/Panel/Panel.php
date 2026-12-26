<?php

declare(strict_types=1);

namespace App\Lab\Judging\Panel;

/**
 * A judge panel that satisfies research 7.4: at least `min_judges` judges from
 * at least `min_families` model families, with the BUILDER's family excluded
 * by default (self-preference). Exclusion happens first; what remains must
 * still qualify, so excluding a family can make a panel invalid and the
 * refusal says why rather than quietly running a smaller panel.
 */
final class Panel
{
    /** @param list<JudgeSpec> $judges @param list<string> $excluded */
    private function __construct(
        public readonly array $judges,
        public readonly array $excluded,
        public readonly ?string $builderFamily,
        public readonly bool $builderFamilyAllowed,
    ) {}

    public static function named(string $name, ?string $builderModel, bool $allowBuilderFamily = false): self
    {
        $ids = config('judging.panels.'.$name);
        if (! is_array($ids)) {
            throw new PanelRefused("No panel '{$name}' is configured.");
        }

        return self::resolve(array_values($ids), $builderModel, $allowBuilderFamily);
    }

    /** @param list<string> $ids */
    public static function resolve(array $ids, ?string $builderModel, bool $allowBuilderFamily = false): self
    {
        $rules = (array) config('judging.panel_rules');
        $specs = array_map(static fn (string $id): JudgeSpec => JudgeSpec::find($id), array_values(array_unique($ids)));
        $builderFamily = $builderModel === null ? null : self::familyOf($builderModel);
        $excluded = [];
        if ($builderFamily !== null && ($rules['exclude_builder_family'] ?? true) && ! $allowBuilderFamily) {
            $excluded = array_values(array_map(static fn (JudgeSpec $j) => $j->id, array_filter($specs, static fn (JudgeSpec $j) => $j->family === $builderFamily)));
            $specs = array_values(array_filter($specs, static fn (JudgeSpec $j) => $j->family !== $builderFamily));
        }
        $min = (int) ($rules['min_judges'] ?? 3);
        $minFamilies = (int) ($rules['min_families'] ?? 2);
        $families = array_values(array_unique(array_map(static fn (JudgeSpec $j) => $j->family, $specs)));
        $why = $excluded === [] ? '' : ' after excluding the builder\'s family ('.$builderFamily.': '.implode(', ', $excluded).')';
        if (count($specs) < $min) {
            throw new PanelRefused("A panel needs at least {$min} judges; ".count($specs)." remain{$why}.");
        }
        if (count($families) < $minFamilies) {
            throw new PanelRefused("A panel needs judges from at least {$minFamilies} model families; it has ".count($families).' ('.implode(', ', $families).')'."{$why}.");
        }

        return new self($specs, $excluded, $builderFamily, $allowBuilderFamily && $builderFamily !== null);
    }

    public static function familyOf(string $model): ?string
    {
        $m = strtolower($model);
        foreach ((array) config('judging.families') as $prefix => $vendor) {
            if (str_starts_with($m, strtolower((string) $prefix))) {
                $line = null;
                foreach ((array) config('judging.lines') as $linePrefix => $name) {
                    if (str_starts_with($m, strtolower((string) $linePrefix))) {
                        $line = (string) $name;
                    }
                }

                return JudgeSpec::family((string) $vendor, $line);
            }
        }

        return null;
    }

    /** @return array{granularity:string, decided:?string} */
    public static function familyRule(): array
    {
        return ['granularity' => (string) config('judging.family_rule.granularity', 'vendor'), 'decided' => config('judging.family_rule.decided')];
    }

    /** @return list<string> */
    public function families(): array
    {
        $f = array_values(array_unique(array_map(static fn (JudgeSpec $j) => $j->family, $this->judges)));
        sort($f);

        return $f;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return ['judges' => array_map(static fn (JudgeSpec $j) => $j->toArray(), $this->judges), 'excluded' => $this->excluded,
            'builder_family' => $this->builderFamily, 'builder_family_allowed' => $this->builderFamilyAllowed, 'family_rule' => self::familyRule()];
    }
}
