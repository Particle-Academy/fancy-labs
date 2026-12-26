<?php

declare(strict_types=1);

namespace App\Lab\Judging\Stats;

/**
 * The anchored 0 / 0.25 / 0.5 / 0.75 / 1 scale (Vision2Web, research 7.3) and
 * the plain statistics the judging layer needs on it.
 */
final class Scale
{
    public const LEVELS = [0.0, 0.25, 0.5, 0.75, 1.0];

    public const STEP = 0.25;

    public static function isLevel(float $v): bool
    {
        foreach (self::LEVELS as $level) {
            if (abs($v - $level) < 1e-9) {
                return true;
            }
        }

        return false;
    }

    /** The nearest level; a tie rounds UP. */
    public static function nearest(float $v): float
    {
        return max(0.0, min(1.0, floor($v / self::STEP + 0.5 + 1e-9) * self::STEP));
    }

    /** @param list<float> $values */
    public static function median(array $values): ?float
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 === 1 ? (float) $values[$mid] : ((float) $values[$mid - 1] + (float) $values[$mid]) / 2;
    }

    /** @param list<float> $values */
    public static function mean(array $values): ?float
    {
        return $values === [] ? null : array_sum($values) / count($values);
    }

    /** Sample standard deviation (n - 1); one value has none and is 0. @param list<float> $values */
    public static function sd(array $values): float
    {
        $n = count($values);
        if ($n < 2) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;

        return sqrt(array_sum(array_map(static fn ($v): float => ($v - $mean) ** 2, $values)) / ($n - 1));
    }

    /**
     * Quadratic-weighted kappa between two raters on the five levels (values
     * between levels are rounded to the nearest level first).
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function qwk(array $a, array $b): ?float
    {
        $n = count($a);
        if ($n === 0 || $n !== count($b)) {
            return null;
        }
        $k = count(self::LEVELS);
        $index = static fn (float $v): int => (int) round(self::nearest($v) / self::STEP);
        $observed = array_fill(0, $k, array_fill(0, $k, 0.0));
        $ha = array_fill(0, $k, 0.0);
        $hb = array_fill(0, $k, 0.0);
        for ($i = 0; $i < $n; $i++) {
            $x = $index((float) $a[$i]);
            $y = $index((float) $b[$i]);
            $observed[$x][$y]++;
            $ha[$x]++;
            $hb[$y]++;
        }
        $num = 0.0;
        $den = 0.0;
        for ($i = 0; $i < $k; $i++) {
            for ($j = 0; $j < $k; $j++) {
                $w = (($i - $j) ** 2) / (($k - 1) ** 2);
                $num += $w * $observed[$i][$j];
                $den += $w * $ha[$i] * $hb[$j] / $n;
            }
        }
        if ($den == 0.0) {
            // Both raters used one identical level throughout, or one category
            // each: identical answers agree, anything else does not.
            return $num == 0.0 ? 1.0 : 0.0;
        }

        return 1.0 - $num / $den;
    }
}
