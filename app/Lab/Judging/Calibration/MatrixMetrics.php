<?php

declare(strict_types=1);

namespace App\Lab\Judging\Calibration;

use App\Lab\Judging\Stats\Krippendorff;
use App\Lab\Judging\Stats\Scale;

/**
 * The variant matrix's per-(judge, criterion) measurements and the selection
 * report (research 7.5). Pure: points and scores in.
 *
 *   agreement   quadratic-weighted kappa of the judge's per-unit score (median
 *               over repeats) against the REFERENCE PANEL's median for the same
 *               (point, variant, unit). A reference judge is compared with the
 *               rest of the panel only (leave-one-out), never with itself.
 *   repeat_sd   mean, over (point, variant, unit) with >= 2 repeats, of the SD
 *               of the judge's score across repeats.
 *   detection   on defect points aimed at this criterion: the share of
 *               (variant, repeat) in which SOME unit scores at least one step
 *               (0.25) below the judge's own baseline for that unit on the
 *               clean reference of the same brief. Per unit, because a defect
 *               on one page is diluted to nothing by a site-wide mean.
 *   false_drop  the same drop test on defect points aimed at ANY OTHER target
 *               (specificity: catches halo effects), pooled with clean points
 *               dropping one step below the reference panel's median.
 *   cost, latency  mean per call, as logged.
 *
 * A metric with nothing to measure is null, and null never clears a threshold:
 * a judge cannot be adopted for a criterion no seeded defect exercised.
 */
final class MatrixMetrics
{
    /**
     * @param  array<int, array{kind:string, brief:string, target_kind:?string, target_id:?string}>  $points
     * @param  array<int, list<array<string,mixed>>>  $scores  point id => score rows
     * @param  list<string>  $judges
     * @param  list<string>  $reference
     * @param  list<string>  $criteria  scalar judged criteria
     */
    public static function compute(array $points, array $scores, array $judges, array $reference, array $criteria): array
    {
        $x = [];
        $cost = [];
        $latency = [];
        foreach ($scores as $pid => $rows) {
            foreach ($rows as $s) {
                $cost[$s['judge_id']][] = $s['cost_usd'] === null ? null : (float) $s['cost_usd'];
                $latency[$s['judge_id']][] = (int) $s['latency_ms'];
                if (($s['error'] ?? null) !== null || $s['score'] === null) {
                    continue;
                }
                $x[$pid][$s['judge_id']][$s['criterion_id']][$s['rubric_variant']][$s['unit']][(int) $s['repeat_index']] = (float) $s['score'];
            }
        }
        $clean = [];
        foreach ($points as $pid => $p) {
            if ($p['kind'] === 'clean') {
                $clean[$p['brief']] = $pid;
            }
        }
        $step = Scale::STEP - 1e-9;
        $med = static fn (?array $byK): ?float => $byK === null ? null : Scale::median(array_values($byK));
        $ref = static function (int $pid, string $c, string $v, string $u, ?string $except) use ($x, $reference, $med): ?float {
            $vals = [];
            foreach ($reference as $r) {
                if ($r === $except) {
                    continue;
                }
                $m = $med($x[$pid][$r][$c][$v][$u] ?? null);
                if ($m !== null) {
                    $vals[] = $m;
                }
            }

            return Scale::median($vals);
        };

        $metrics = [];
        foreach ($judges as $j) {
            $known = array_values(array_filter($cost[$j] ?? [], static fn ($v) => $v !== null));
            foreach ($criteria as $c) {
                $a = [];
                $b = [];
                $sds = [];
                $det = [0, 0];
                $fd = [0, 0];
                foreach ($points as $pid => $p) {
                    foreach ($x[$pid][$j][$c] ?? [] as $v => $byU) {
                        foreach ($byU as $u => $byK) {
                            $r = $ref($pid, $c, $v, (string) $u, in_array($j, $reference, true) ? $j : null);
                            if ($r !== null) {
                                $a[] = $med($byK);
                                $b[] = $r;
                            }
                            if (count($byK) >= 2) {
                                $sds[] = Scale::sd(array_values($byK));
                            }
                        }
                        $repeats = array_values(array_unique(array_merge(...array_map('array_keys', array_values($byU)))));
                        foreach ($repeats as $k) {
                            if ($p['kind'] === 'clean') {
                                $dropped = false;
                                foreach ($byU as $u => $byK) {
                                    $r = $ref($pid, $c, $v, (string) $u, in_array($j, $reference, true) ? $j : null);
                                    if (isset($byK[$k]) && $r !== null && $byK[$k] <= $r - $step) {
                                        $dropped = true;
                                    }
                                }
                                $fd[1]++;
                                $fd[0] += $dropped ? 1 : 0;

                                continue;
                            }
                            $cleanPid = $clean[$p['brief']] ?? null;
                            if ($cleanPid === null) {
                                continue;
                            }
                            $dropped = false;
                            foreach ($byU as $u => $byK) {
                                $base = $med($x[$cleanPid][$j][$c][$v][$u] ?? null);
                                if (isset($byK[$k]) && $base !== null && $byK[$k] <= $base - $step) {
                                    $dropped = true;
                                }
                            }
                            $aimed = $p['target_kind'] === 'criterion' && $p['target_id'] === $c;
                            if ($aimed) {
                                $det[1]++;
                                $det[0] += $dropped ? 1 : 0;
                            } else {
                                $fd[1]++;
                                $fd[0] += $dropped ? 1 : 0;
                            }
                        }
                    }
                }
                // Raw agreement beside the chance-corrected kappa: raw alone rewards
                // a judge that always answers the most common level.
                $exact = 0;
                $within = 0;
                foreach ($a as $i => $v) {
                    $exact += Scale::nearest((float) $v) === Scale::nearest((float) $b[$i]) ? 1 : 0;
                    $within += abs((float) $v - (float) $b[$i]) <= Scale::STEP + 1e-9 ? 1 : 0;
                }
                $metrics[$j][$c] = [
                    'agreement' => $a === [] ? null : round((float) Scale::qwk($a, $b), 5),
                    'agreement_statistic' => 'quadratic-weighted kappa vs the reference panel median (chance-corrected)',
                    'raw_exact' => $a === [] ? null : round($exact / count($a), 5),
                    'raw_within_step' => $a === [] ? null : round($within / count($a), 5),
                    'units' => count($a),
                    'repeat_sd' => $sds === [] ? null : round(array_sum($sds) / count($sds), 5),
                    'detection' => $det[1] === 0 ? null : round($det[0] / $det[1], 5),
                    'detection_n' => $det[1],
                    'false_drop' => $fd[1] === 0 ? null : round($fd[0] / $fd[1], 5),
                    'false_drop_n' => $fd[1],
                    'cost_usd_per_call' => $known === [] ? null : round(array_sum($known) / count($known), 6),
                    'latency_ms_per_call' => ($latency[$j] ?? []) === [] ? null : (int) round(array_sum($latency[$j]) / count($latency[$j])),
                ];
            }
        }

        return $metrics;
    }

    /**
     * Agreement across the WHOLE panel (candidates and reference) per criterion:
     * Krippendorff's alpha (ordinal), units (point, variant, unit), raters every
     * judge, values the judge's median over repeats; beside it, the raw share of
     * judge pairs giving the same level on a unit.
     *
     * @param  array<int, array{kind:string}>  $points
     * @param  array<int, list<array<string,mixed>>>  $scores
     * @param  list<string>  $criteria
     * @return array<string, array{alpha:?float, raw_pairwise_exact:?float, units:int, statistic:string}>
     */
    public static function panel(array $points, array $scores, array $criteria): array
    {
        $out = [];
        foreach ($criteria as $c) {
            $units = [];
            foreach ($scores as $pid => $rows) {
                if (! isset($points[$pid])) {
                    continue;
                }
                $byUnit = [];
                foreach ($rows as $s) {
                    if ($s['criterion_id'] === $c && ($s['error'] ?? null) === null && $s['score'] !== null) {
                        $byUnit["{$pid}|{$s['rubric_variant']}|{$s['unit']}"][$s['judge_id']][] = (float) $s['score'];
                    }
                }
                foreach ($byUnit as $key => $byJudge) {
                    $units[$key] = array_map(static fn (array $v): ?float => Scale::median($v), $byJudge);
                }
            }
            $pairs = 0;
            $same = 0;
            foreach ($units as $byJudge) {
                $vals = array_values(array_map(static fn ($v) => Scale::nearest((float) $v), $byJudge));
                for ($x = 0; $x < count($vals); $x++) {
                    for ($y = $x + 1; $y < count($vals); $y++) {
                        $pairs++;
                        $same += $vals[$x] === $vals[$y] ? 1 : 0;
                    }
                }
            }
            $alpha = Krippendorff::alpha(array_values($units), 'ordinal');
            $out[$c] = ['alpha' => $alpha === null ? null : round($alpha, 5), 'raw_pairwise_exact' => $pairs === 0 ? null : round($same / $pairs, 5),
                'units' => count($units), 'statistic' => 'Krippendorff alpha (ordinal), every judge'];
        }

        return $out;
    }

    /**
     * The cheapest judge clearing EVERY threshold, per criterion; null where none
     * does (keep the reference panel there). Its noise floor is 2 x its repeat SD.
     *
     * @param  array<string, array<string, array<string,mixed>>>  $metrics
     * @param  array{agreement:float, repeat_sd:float, detection:float, false_drop:float}  $t
     */
    public static function select(array $metrics, array $t, float $noiseMultiplier = 2.0): array
    {
        $criteria = [];
        foreach ($metrics as $byC) {
            $criteria = [...$criteria, ...array_keys($byC)];
        }
        $out = [];
        foreach (array_values(array_unique($criteria)) as $c) {
            $passing = [];
            $why = [];
            foreach ($metrics as $j => $byC) {
                $m = $byC[$c] ?? null;
                $fails = [];
                if ($m === null) {
                    continue;
                }
                if ($m['agreement'] === null || $m['agreement'] < $t['agreement']) {
                    $fails[] = 'agreement '.var_export($m['agreement'], true).' < '.$t['agreement'];
                }
                if ($m['repeat_sd'] === null || $m['repeat_sd'] > $t['repeat_sd']) {
                    $fails[] = 'repeat SD '.var_export($m['repeat_sd'], true).' > '.$t['repeat_sd'];
                }
                if ($m['detection'] === null || $m['detection'] < $t['detection']) {
                    $fails[] = 'detection '.var_export($m['detection'], true).' < '.$t['detection'];
                }
                if ($m['false_drop'] === null || $m['false_drop'] > $t['false_drop']) {
                    $fails[] = 'false drops '.var_export($m['false_drop'], true).' > '.$t['false_drop'];
                }
                if ($fails === []) {
                    $passing[$j] = $m['cost_usd_per_call'] ?? INF;
                } else {
                    $why[$j] = $fails;
                }
            }
            asort($passing);
            $selected = array_key_first($passing);
            $out[$c] = [
                'selected' => $selected,
                'cost_usd_per_call' => $selected === null ? null : $metrics[$selected][$c]['cost_usd_per_call'],
                'noise_floor' => $selected === null ? null : round($noiseMultiplier * (float) $metrics[$selected][$c]['repeat_sd'], 5),
                'cleared' => array_keys($passing),
                'failed' => $why,
                'note' => $selected === null ? 'no judge clears every threshold: keep the reference panel for this criterion' : 'cheapest judge clearing every threshold',
            ];
        }
        ksort($out, SORT_NATURAL);

        return $out;
    }
}
