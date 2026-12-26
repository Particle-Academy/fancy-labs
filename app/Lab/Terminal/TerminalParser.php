<?php

declare(strict_types=1);

namespace App\Lab\Terminal;

/** Recompute from CPU samples and trusted captured limits, never a driver's pass flag. */
final class TerminalParser
{
    public static function normalise(mixed $limits): ?array
    {
        if (! is_array($limits) || ! is_array($sizes = $limits['sizes'] ?? null) || ! array_is_list($sizes) || count($sizes) !== 3
            || count(array_filter($sizes, static fn ($value): bool => is_int($value) && $value > 0)) !== 3
            || $sizes[1] !== $sizes[0] * 2 || $sizes[2] !== $sizes[1] * 2) {
            return null;
        }
        $normal = ['sizes' => $sizes];
        foreach (['rounds', 'calibration_us', 'max_iterations', 'warmup_calls', 'safety_cpu_us', 'timeout_ms'] as $key) {
            if (! is_int($limits[$key] ?? null) || $limits[$key] < 1) {
                return null;
            }
            $normal[$key] = $limits[$key];
        }
        $growth = $limits['growth_max'] ?? null;
        if ((! is_int($growth) && ! is_float($growth)) || ! is_finite((float) $growth) || $growth <= 0
            || $normal['calibration_us'] >= $normal['safety_cpu_us']) {
            return null;
        }

        return $normal + ['growth_max' => (float) $growth];
    }

    public static function evaluate(mixed $report, array $expected): array
    {
        $report = is_array($report) ? $report : [];
        $limits = self::normalise($expected);
        $iterations = $report['iterations'] ?? null;
        $series = $report['series'] ?? null;
        $measured = $limits !== null && self::normalise($report['limits'] ?? null) === $limits
            && ($report['status'] ?? null) === 'measured' && is_int($iterations) && $iterations > 0
            && $iterations <= $limits['max_iterations'] && is_array($series) && array_is_list($series) && count($series) === 3;
        $calibration = $report['calibration'] ?? null;
        $measured = $measured && is_array($calibration) && array_is_list($calibration) && $calibration !== [];
        if ($measured) {
            $calls = 1;
            foreach ($calibration as $index => $sample) {
                if (! is_array($sample) || ($sample['calls'] ?? null) !== $calls
                    || ! is_int($sample['user_us'] ?? null) || ! is_int($sample['system_us'] ?? null)
                    || $sample['user_us'] < 0 || $sample['system_us'] < 0
                    || $limits['safety_cpu_us'] < $sample['user_us'] + $sample['system_us']) {
                    $measured = false;
                    break;
                }
                $finished = $limits['calibration_us'] <= $sample['user_us'] + $sample['system_us'] || $calls === $limits['max_iterations'];
                if ($index === count($calibration) - 1) {
                    $measured = $finished && $calls === $iterations;
                } elseif ($finished) {
                    $measured = false;
                    break;
                } else {
                    $calls = min($limits['max_iterations'], $calls * 2);
                }
            }
        }
        $medians = [];
        if ($measured) {
            foreach ($series as $index => $row) {
                $row = is_array($row) ? $row : [];
                $samples = $row['samples'] ?? null;
                if (($row['size'] ?? null) !== $limits['sizes'][$index] || ! is_array($samples)
                    || ! array_is_list($samples) || count($samples) !== $limits['rounds']) {
                    $measured = false;
                    break;
                }
                $values = [];
                foreach ($samples as $sample) {
                    if (! is_array($sample) || ($sample['calls'] ?? null) !== $iterations
                        || ! is_int($sample['user_us'] ?? null) || ! is_int($sample['system_us'] ?? null)
                        || $sample['user_us'] < 0 || $sample['system_us'] < 0) {
                        $measured = false;
                        break 2;
                    }
                    $total = $sample['user_us'] + $sample['system_us'];
                    if (! is_int($total) || $total <= 0 || $total > $limits['safety_cpu_us']) {
                        $measured = false;
                        break 2;
                    }
                    $values[] = $total / $iterations;
                }
                sort($values, SORT_NUMERIC);
                $middle = intdiv(count($values), 2);
                $medians[] = count($values) % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2;
            }
        }
        $proof = is_array($report['no_spawn'] ?? null) ? $report['no_spawn'] : [];
        $noSpawn = ($proof['permission_enabled'] ?? null) === true && ($proof['child_allowed'] ?? null) === false
            && ($proof['canary_denied'] ?? null) === true && ($proof['canary_code'] ?? null) === 'ERR_ACCESS_DENIED'
            && ($proof['canary_permission'] ?? null) === 'ChildProcess'
            && ($proof['attempts'] ?? null) === 0;
        $ratios = $measured ? [$medians[1] / $medians[0], $medians[2] / $medians[1]] : [];

        return ['measured' => $measured, 'no_spawn' => $noSpawn, 'medians' => $medians, 'ratios' => $ratios,
            'growth' => $measured && count(array_filter($ratios, static fn ($ratio): bool => is_finite($ratio) && $ratio <= $limits['growth_max'])) === 2];
    }
}
