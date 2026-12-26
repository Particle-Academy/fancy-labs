<?php

declare(strict_types=1);

namespace App\Lab\Judging\Stats;

use InvalidArgumentException;

/**
 * Krippendorff's alpha, through the coincidence matrix (Krippendorff 2011,
 * "Computing Krippendorff's Alpha-Reliability"). Handles any number of raters,
 * missing ratings, and the nominal, ordinal and interval metrics.
 *
 *   alpha = 1 - (n - 1) * sum(o_ck * d2_ck) / sum(n_c * n_k * d2_ck)
 *
 * Units with fewer than two values are not pairable and contribute nothing.
 * No pairable value at all is `null`: there is nothing to measure, and that is
 * a different fact from "they disagree". Every pairable value identical is 1.0:
 * no disagreement was observed and none was possible.
 */
final class Krippendorff
{
    /**
     * @param  iterable<array<string|int, float|int|null>>  $units  unit => [rater => value|null]
     */
    public static function alpha(iterable $units, string $metric = 'ordinal'): ?float
    {
        if (! in_array($metric, ['nominal', 'ordinal', 'interval'], true)) {
            throw new InvalidArgumentException("Unknown alpha metric '{$metric}'.");
        }

        // Values are keyed as strings so floats like 0.25 compare exactly.
        $o = [];
        foreach ($units as $unit) {
            $values = array_values(array_map('floatval', array_filter($unit, static fn ($v): bool => $v !== null)));
            $m = count($values);
            if ($m < 2) {
                continue;
            }
            for ($i = 0; $i < $m; $i++) {
                for ($j = 0; $j < $m; $j++) {
                    if ($i === $j) {
                        continue;
                    }
                    $c = self::key($values[$i]);
                    $k = self::key($values[$j]);
                    $o[$c][$k] = ($o[$c][$k] ?? 0.0) + 1.0 / ($m - 1);
                }
            }
        }
        if ($o === []) {
            return null;
        }

        $values = array_keys($o);
        usort($values, static fn (string $a, string $b): int => (float) $a <=> (float) $b);
        $nc = [];
        foreach ($values as $c) {
            $nc[$c] = array_sum($o[$c]);
        }
        $n = array_sum($nc);

        $observed = 0.0;
        $expected = 0.0;
        foreach ($values as $ci => $c) {
            foreach ($values as $ki => $k) {
                $d2 = self::delta2($metric, $values, $nc, $ci, $ki);
                $observed += ($o[$c][$k] ?? 0.0) * $d2;
                $expected += $nc[$c] * $nc[$k] * $d2;
            }
        }
        if ($expected == 0.0) {
            return 1.0;
        }

        return 1.0 - ($n - 1) * $observed / $expected;
    }

    /** @param list<string> $values sorted; @param array<string,float> $nc */
    private static function delta2(string $metric, array $values, array $nc, int $ci, int $ki): float
    {
        if ($ci === $ki) {
            return 0.0;
        }

        return match ($metric) {
            'nominal' => 1.0,
            'interval' => ((float) $values[$ci] - (float) $values[$ki]) ** 2,
            'ordinal' => (function () use ($values, $nc, $ci, $ki): float {
                [$lo, $hi] = $ci < $ki ? [$ci, $ki] : [$ki, $ci];
                $sum = 0.0;
                for ($g = $lo; $g <= $hi; $g++) {
                    $sum += $nc[$values[$g]];
                }

                return ($sum - ($nc[$values[$ci]] + $nc[$values[$ki]]) / 2) ** 2;
            })(),
        };
    }

    private static function key(float $v): string
    {
        return rtrim(rtrim(number_format($v, 6, '.', ''), '0'), '.') ?: '0';
    }
}
