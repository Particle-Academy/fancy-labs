<?php

declare(strict_types=1);

namespace App\Lab\Sites;

/** Fixed acceptance arithmetic. Held-out samples never become improver input. */
final readonly class SiteRsiDecision
{
    private function __construct(public bool $accepted, public array $reasons, public array $statistics) {}

    /** @param list<SiteRsiSample> $baseline @param list<SiteRsiSample> $candidate */
    public static function compare(array $baseline, array $candidate): self
    {
        $before = self::index($baseline);
        $after = self::index($candidate);
        if ($before === null || $after === null || array_keys($before) !== array_keys($after)) {
            return new self(false, ['dataset_changed'], []);
        }
        $reasons = [];
        foreach ($before as $id => $old) {
            $new = $after[$id];
            if ($new->digest !== $old->digest || $new->split !== $old->split) {
                $reasons[] = 'dataset_changed';
            }
            if ($new->buildModel !== $old->buildModel || $new->reviewModel !== $old->reviewModel) {
                $reasons[] = 'provenance_changed';
            }
            if (! $old->verdict->judged || ! $new->verdict->judged) {
                $reasons[] = 'not_judged';
            }
            foreach ([$old->buildCost, $new->buildCost] as $cost) {
                if ($cost === null || ! is_finite($cost) || $cost < 0 || $cost >= 1_000_000) {
                    $reasons[] = 'unpriced';
                }
            }
            if (array_diff($new->verdict->gatesHit, $old->verdict->gatesHit) !== []) {
                $reasons[] = 'new_gate';
            }
        }
        if (array_intersect($reasons, ['dataset_changed', 'provenance_changed', 'not_judged', 'unpriced']) !== []) {
            return new self(false, array_values(array_unique($reasons)), []);
        }
        $oldStats = self::metrics($before);
        $newStats = self::metrics($after);
        $higher = $newStats['dev']['score_tenths'] > $oldStats['dev']['score_tenths'];
        $cheaper = $newStats['dev']['score_tenths'] === $oldStats['dev']['score_tenths']
            && $newStats['dev']['cost_micros'] < $oldStats['dev']['cost_micros'];
        if (! $higher && ! $cheaper) {
            $reasons[] = 'dev_did_not_improve';
        }
        if ($newStats['heldout']['score_tenths'] < $oldStats['heldout']['score_tenths']) {
            $reasons[] = 'heldout_regressed';
        }
        $accepted = $reasons === [];

        return new self($accepted, $accepted ? [$higher ? 'dev_improved' : 'dev_cost_fell'] : array_values(array_unique($reasons)),
            ['baseline' => $oldStats, 'candidate' => $newStats]);
    }

    /** Last three complete passes of the same guide, at the bar and within five points. */
    public static function stable(array $passes): bool
    {
        if (count($passes) < 3) {
            return false;
        }
        $last = array_slice($passes, -3);
        $hash = $last[0]['guide_hash'] ?? null;
        $stack = $last[0]['stack_hash'] ?? null;
        if (! is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/', $hash) !== 1
            || ! is_string($stack) || preg_match('/\A[a-f0-9]{64}\z/', $stack) !== 1) {
            return false;
        }
        $scores = ['dev' => [], 'heldout' => []];
        $first = null;
        foreach ($last as $pass) {
            if (($pass['guide_hash'] ?? null) !== $hash || ($pass['stack_hash'] ?? null) !== $stack || ! is_array($pass['samples'] ?? null)) {
                return false;
            }
            $samples = self::index($pass['samples']);
            if ($samples === null) {
                return false;
            }
            $first ??= $samples;
            if (array_keys($samples) !== array_keys($first)) {
                return false;
            }
            foreach ($samples as $sample) {
                $original = $first[$sample->testId];
                if ($sample->digest !== $original->digest || $sample->split !== $original->split
                    || $sample->buildModel !== $original->buildModel || $sample->reviewModel !== $original->reviewModel) {
                    return false;
                }
                if (! $sample->verdict->judged || $sample->verdict->gatesHit !== [] || $sample->buildCost === null
                    || ! is_finite($sample->buildCost) || $sample->buildCost < 0 || $sample->buildCost >= 1_000_000 || min($sample->verdict->dimensions) < 70) {
                    return false;
                }
            }
            $metrics = self::metrics($samples);
            foreach (['dev', 'heldout'] as $split) {
                if ($metrics[$split]['mean'] < SiteVerdict::BAR) {
                    return false;
                }
                $scores[$split][] = $metrics[$split]['mean'];
            }
        }

        return max($scores['dev']) - min($scores['dev']) <= 5 && max($scores['heldout']) - min($scores['heldout']) <= 5;
    }

    public function toArray(): array
    {
        return ['accepted' => $this->accepted, 'reasons' => $this->reasons, 'statistics' => $this->statistics];
    }

    /** Null for an incomplete, unjudged or unpriced dataset. */
    public static function summary(array $samples): ?array
    {
        return self::compare($samples, $samples)->statistics['baseline'] ?? null;
    }

    public static function atBar(array $samples): bool
    {
        $summary = self::summary($samples);
        if ($summary === null || $summary['dev']['mean'] < SiteVerdict::BAR || $summary['heldout']['mean'] < SiteVerdict::BAR) {
            return false;
        }
        foreach ($samples as $sample) {
            if ($sample->verdict->gatesHit !== [] || min($sample->verdict->dimensions) < 70) {
                return false;
            }
        }

        return true;
    }

    private static function index(array $samples): ?array
    {
        $indexed = [];
        $splits = ['dev' => 0, 'heldout' => 0];
        foreach ($samples as $sample) {
            if (! $sample instanceof SiteRsiSample || $sample->testId < 1 || isset($indexed[$sample->testId]) || ! isset($splits[$sample->split])) {
                return null;
            }
            $indexed[$sample->testId] = $sample;
            $splits[$sample->split]++;
        }
        if ($splits !== ['dev' => 9, 'heldout' => 3]) {
            return null;
        }
        ksort($indexed);

        return $indexed;
    }

    private static function metrics(array $samples): array
    {
        $out = ['dev' => ['score_tenths' => 0, 'cost_micros' => 0, 'count' => 0], 'heldout' => ['score_tenths' => 0, 'cost_micros' => 0, 'count' => 0]];
        foreach ($samples as $sample) {
            $split = $sample->split;
            $out[$split]['score_tenths'] += (int) round($sample->verdict->score() * 10);
            $out[$split]['cost_micros'] += (int) ceil($sample->buildCost * 1_000_000);
            $out[$split]['count']++;
        }
        foreach ($out as &$split) {
            $split['mean'] = round($split['score_tenths'] / $split['count'] / 10, 6);
            $split['build_cost'] = $split['cost_micros'] / 1_000_000;
        }

        return $out;
    }
}
