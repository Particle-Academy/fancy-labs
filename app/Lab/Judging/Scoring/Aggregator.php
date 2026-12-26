<?php

declare(strict_types=1);

namespace App\Lab\Judging\Scoring;

use App\Lab\Judging\Stats\Krippendorff;
use App\Lab\Judging\Stats\Scale;

/**
 * The panel's aggregate for one pass (research 7.3 and 7.4). Pure: scores in,
 * result out, with the parameters it used.
 *
 * Judged criterion c:
 *   x[j][v][u][k]  judge j, rubric variant v, unit u (a route, or the site), repeat k
 *   m[j][v][u]     = median over k
 *   s_j            = mean over u of (median over v of m[j][v][u])
 *   s_c            = median over j of s_j                       (panel median)
 *   alpha_c        = Krippendorff ordinal, units (u, v), raters j, values m
 *   reliable       = alpha_c >= threshold; else UNRELIABLE: out of Q, human review
 *   sd_c           = mean over (j, v, u) with >= 2 repeats of SD over k
 *   eps_c          = noise_multiplier x sd_c (or the calibrated floor when k = 1)
 *   variant flag   = |s_c(v1) - s_c(v2)| > eps_c: reviewed, still counted
 *
 * Checklist criterion (C1): each executable item's p comes from code; each
 * judged item's p is the median over judges of each judge's median verdict
 * (pass 1, partial 0.5, fail 0; PoLL voting), floored to the half-step.
 * s = sum(w p) / sum(w). Its alpha is over the judged items only.
 *
 * Q = sum(w_c s_c) / sum(w_c) over criteria that are applicable AND reliable.
 */
final class Aggregator
{
    public const METHOD = 'median of judges; judge = mean over units of the median over variants of the median over repeats';

    /**
     * @param  array<string, array{weight:float, method:string, unit:string, name:string}>  $criteria
     * @param  list<array<string,mixed>>  $scores  judging_scores rows as arrays
     * @param  list<array<string,mixed>>  $targetItems  T_r items
     * @param  array<string, array{p:float, detail?:string, unmeasured?:bool}>  $codeItems  executable item id => verdict
     * @param  array<string,mixed>  $summary  the point's measure summary (lcp)
     * @param  array<string, float>  $floors  calibrated eps per criterion, used when there is one repeat
     */
    public static function aggregate(array $criteria, array $scores, array $targetItems, array $codeItems, array $summary, array $floors = []): array
    {
        $threshold = (float) config('judging.alpha_threshold', 0.667);
        $mult = (float) config('judging.rounds.noise_multiplier', 2.0);
        $valid = array_values(array_filter($scores, static fn (array $s): bool => ($s['error'] ?? null) === null));
        $out = [];
        $itemsOut = self::items($targetItems, $codeItems, $valid);

        foreach ($criteria as $cid => $c) {
            $row = ['name' => $c['name'], 'method' => $c['method'], 'weight' => (float) $c['weight'], 'score' => null, 'applicable' => true,
                'alpha' => null, 'reliable' => true, 'flags' => [], 'per_repeat' => [], 'repeat_sd' => null, 'eps' => null, 'judges' => [], 'variants' => [], 'n_scores' => 0];
            if ($c['method'] === 'judged') {
                $row = self::judged($row, array_values(array_filter($valid, static fn ($s) => $s['criterion_id'] === $cid)), $threshold, $mult, $floors[$cid] ?? null);
            } elseif ($c['method'] === 'checklist') {
                $row = self::checklist($row, $itemsOut, $valid, $cid, $threshold, $mult, $floors[$cid] ?? null);
            } elseif ($c['method'] === 'flows') {
                $flow = array_values(array_filter($itemsOut, static fn ($i) => in_array('C2', $i['criteria'], true)));
                if ($flow === []) {
                    $row['applicable'] = false;
                    $row['flags'][] = 'no_interaction_items';
                } else {
                    $row['score'] = self::weighted($flow, 'p');
                    $row['eps'] = 0.0;
                }
            } elseif ($c['method'] === 'lcp') {
                $lcp = $summary['lcp_ms_median'] ?? null;
                $bands = (array) config('judging.lcp_bands_ms');
                if ($lcp === null) {
                    $row['applicable'] = false;
                    $row['flags'][] = 'lcp_unmeasured';
                } else {
                    $row['score'] = $lcp <= $bands['good'] ? 1.0 : ($lcp <= $bands['poor'] ? 0.5 : 0.0);
                    $row['eps'] = 0.0;
                    $row['measured'] = ['lcp_ms' => $lcp, 'bands_ms' => $bands];
                }
            }
            $row['needs_human_review'] = $row['applicable'] && (! $row['reliable'] || in_array('variant_disagreement', $row['flags'], true) || $row['score'] === null);
            $out[$cid] = $row;
        }

        $num = 0.0;
        $den = 0.0;
        $excluded = [];
        foreach ($out as $cid => $row) {
            if ($row['applicable'] && $row['reliable'] && $row['score'] !== null) {
                $num += $row['weight'] * $row['score'];
                $den += $row['weight'];
            } elseif ($row['applicable']) {
                $excluded[] = $cid;
            }
        }

        return [
            'criteria' => $out,
            'items' => $itemsOut,
            'q' => $den > 0 ? round($num / $den, 5) : null,
            'excluded' => $excluded,
            'params' => ['alpha_threshold' => $threshold, 'alpha_metric' => 'ordinal', 'noise_multiplier' => $mult, 'aggregation' => self::METHOD,
                'weights' => array_map(static fn ($c) => (float) $c['weight'], $criteria), 'floors' => $floors, 'q' => 'sum(w*s)/sum(w) over applicable reliable criteria'],
        ];
    }

    private static function judged(array $row, array $scores, float $threshold, float $mult, ?float $floor): array
    {
        $row['n_scores'] = count($scores);
        if ($scores === []) {
            $row['reliable'] = false;
            $row['flags'][] = 'unscored';

            return $row;
        }
        $x = [];
        foreach ($scores as $s) {
            $x[$s['judge_id']][$s['rubric_variant']][$s['unit']][(int) $s['repeat_index']] = (float) $s['score'];
        }
        $m = [];
        $sds = [];
        foreach ($x as $j => $byV) {
            foreach ($byV as $v => $byU) {
                foreach ($byU as $u => $byK) {
                    $m[$j][$v][$u] = Scale::median(array_values($byK));
                    if (count($byK) >= 2) {
                        $sds[] = Scale::sd(array_values($byK));
                    }
                }
            }
        }
        $judgeScore = static function (array $byV, ?callable $pick = null): ?float {
            $units = [];
            foreach ($byV as $v => $byU) {
                foreach ($byU as $u => $val) {
                    $units[$u][] = $pick ? $pick($v, $u) : $val;
                }
            }
            $perUnit = [];
            foreach ($units as $vals) {
                $vals = array_values(array_filter($vals, static fn ($v) => $v !== null));
                if ($vals !== []) {
                    $perUnit[] = Scale::median($vals);
                }
            }

            return Scale::mean($perUnit);
        };
        foreach ($m as $j => $byV) {
            $row['judges'][$j] = $judgeScore($byV);
        }
        $row['score'] = Scale::median(array_values(array_filter($row['judges'], static fn ($v) => $v !== null)));

        $units = [];
        foreach ($m as $j => $byV) {
            foreach ($byV as $v => $byU) {
                foreach ($byU as $u => $val) {
                    $units["{$u}|{$v}"][$j] = $val;
                }
            }
        }
        $row['alpha'] = Krippendorff::alpha(array_values($units), 'ordinal');
        $row['reliable'] = $row['alpha'] !== null && $row['alpha'] >= $threshold;
        if (! $row['reliable']) {
            $row['flags'][] = $row['alpha'] === null ? 'alpha_unmeasurable' : 'low_agreement';
        }

        // Per variant, and per repeat (for the movement score's noise).
        $variants = array_values(array_unique(array_merge(...array_map('array_keys', array_values($m)))));
        foreach ($variants as $v) {
            $js = [];
            foreach ($m as $j => $byV) {
                if (isset($byV[$v])) {
                    $js[] = Scale::mean(array_values($byV[$v]));
                }
            }
            $row['variants'][$v] = Scale::median($js);
        }
        $repeats = array_values(array_unique(array_map(static fn ($s) => (int) $s['repeat_index'], $scores)));
        sort($repeats);
        foreach ($repeats as $k) {
            $js = [];
            foreach ($x as $j => $byV) {
                $perUnit = [];
                $unitVals = [];
                foreach ($byV as $v => $byU) {
                    foreach ($byU as $u => $byK) {
                        if (isset($byK[$k])) {
                            $unitVals[$u][] = $byK[$k];
                        }
                    }
                }
                foreach ($unitVals as $vals) {
                    $perUnit[] = Scale::median($vals);
                }
                if ($perUnit !== []) {
                    $js[] = Scale::mean($perUnit);
                }
            }
            $row['per_repeat'][$k] = Scale::median($js);
        }
        $row['repeat_sd'] = $sds === [] ? null : round(array_sum($sds) / count($sds), 5);
        $row['eps'] = $row['repeat_sd'] !== null ? round($mult * $row['repeat_sd'], 5) : $floor;
        $row['eps_source'] = $row['repeat_sd'] !== null ? 'repeat_sd_this_pass' : ($floor !== null ? 'calibration' : 'none');
        if (count($row['variants']) >= 2) {
            if ($row['eps'] === null) {
                $row['flags'][] = 'noise_floor_unmeasured';
            } elseif (max($row['variants']) - min($row['variants']) > $row['eps'] + 1e-9) {
                $row['flags'][] = 'variant_disagreement';
            }
        }

        return $row;
    }

    /** Item verdicts for T_r, from code (executable) and the panel (judged). */
    private static function items(array $targetItems, array $codeItems, array $scores): array
    {
        $votes = [];
        foreach ($scores as $s) {
            foreach ($s['item_verdicts'] ?? [] as $iv) {
                $votes[$iv['id']][$s['judge_id']][$s['rubric_variant']][(int) $s['repeat_index']] = ['pass' => 1.0, 'partial' => 0.5, 'fail' => 0.0][$iv['verdict']];
            }
        }
        $out = [];
        foreach ($targetItems as $item) {
            if ($item['kind'] === 'context') {
                continue;
            }
            $row = ['id' => $item['id'], 'kind' => $item['kind'], 'text' => $item['text'], 'weight' => (float) $item['weight'],
                'criteria' => $item['criteria'], 'targets' => $item['targets'] ?? [], 'source' => $item['source'], 'per_repeat' => []];
            if ($item['kind'] === 'executable') {
                $code = $codeItems[$item['id']] ?? ['p' => 0.0, 'unmeasured' => true, 'detail' => 'no result'];
                $row += ['p' => (float) $code['p'], 'basis' => 'code', 'detail' => $code['detail'] ?? '', 'unmeasured' => $code['unmeasured'] ?? false];
            } else {
                $byJudge = $votes[$item['id']] ?? [];
                $perJudge = [];
                foreach ($byJudge as $j => $byV) {
                    $all = [];
                    foreach ($byV as $byK) {
                        $all = [...$all, ...array_values($byK)];
                    }
                    $perJudge[$j] = Scale::median($all);
                }
                $row += ['p' => $perJudge === [] ? 0.0 : self::half(Scale::median(array_values($perJudge))), 'basis' => 'panel',
                    'votes' => $perJudge, 'unmeasured' => $perJudge === []];
                $ks = [];
                foreach ($byJudge as $byV) {
                    foreach ($byV as $byK) {
                        $ks = [...$ks, ...array_keys($byK)];
                    }
                }
                foreach (array_unique($ks) as $k) {
                    $js = [];
                    foreach ($byJudge as $byV) {
                        $vals = [];
                        foreach ($byV as $byK) {
                            if (isset($byK[$k])) {
                                $vals[] = $byK[$k];
                            }
                        }
                        if ($vals !== []) {
                            $js[] = Scale::median($vals);
                        }
                    }
                    $row['per_repeat'][$k] = self::half(Scale::median($js));
                }
                ksort($row['per_repeat']);
            }
            $out[$item['id']] = $row;
        }

        return $out;
    }

    private static function checklist(array $row, array $items, array $scores, string $cid, float $threshold, float $mult, ?float $floor): array
    {
        $mine = array_values(array_filter($items, static fn ($i) => in_array($cid, $i['criteria'], true)));
        if ($mine === []) {
            $row['applicable'] = false;

            return $row;
        }
        $row['score'] = self::weighted($mine, 'p');
        $judged = array_values(array_filter($mine, static fn ($i) => $i['basis'] === 'panel'));
        $row['n_scores'] = count(array_filter($scores, static fn ($s) => $s['criterion_id'] === $cid));
        if ($judged === []) {
            $row['eps'] = 0.0;
            $row['eps_source'] = 'executable_only';

            return $row;
        }
        if (array_filter($judged, static fn ($i) => $i['unmeasured'])) {
            $row['reliable'] = false;
            $row['flags'][] = 'items_unjudged';
        }
        $units = [];
        foreach ($scores as $s) {
            if ($s['criterion_id'] !== $cid) {
                continue;
            }
            foreach ($s['item_verdicts'] ?? [] as $iv) {
                $units[$iv['id'].'|'.$s['rubric_variant']][$s['judge_id']][] = ['pass' => 1.0, 'partial' => 0.5, 'fail' => 0.0][$iv['verdict']];
            }
        }
        $row['alpha'] = Krippendorff::alpha(array_map(static fn ($byJ) => array_map(static fn ($vals) => Scale::median($vals), $byJ), array_values($units)), 'ordinal');
        if ($row['alpha'] === null || $row['alpha'] < $threshold) {
            $row['reliable'] = false;
            $row['flags'][] = $row['alpha'] === null ? 'alpha_unmeasurable' : 'low_agreement';
        }
        $ks = [];
        foreach ($judged as $i) {
            $ks = [...$ks, ...array_keys($i['per_repeat'])];
        }
        $ks = array_values(array_unique($ks));
        sort($ks);
        foreach ($ks as $k) {
            $row['per_repeat'][$k] = self::weighted(array_map(static fn ($i) => ['weight' => $i['weight'], 'p' => $i['basis'] === 'panel' ? ($i['per_repeat'][$k] ?? $i['p']) : $i['p']], $mine), 'p');
        }
        $row['repeat_sd'] = count($row['per_repeat']) >= 2 ? round(Scale::sd(array_values($row['per_repeat'])), 5) : null;
        $row['eps'] = $row['repeat_sd'] !== null ? round($mult * $row['repeat_sd'], 5) : $floor;
        $row['eps_source'] = $row['repeat_sd'] !== null ? 'repeat_sd_this_pass' : ($floor !== null ? 'calibration' : 'none');

        return $row;
    }

    private static function weighted(array $items, string $key): ?float
    {
        $w = array_sum(array_column($items, 'weight'));

        return $w > 0 ? round(array_sum(array_map(static fn ($i) => $i['weight'] * $i[$key], $items)) / $w, 5) : null;
    }

    private static function half(?float $v): float
    {
        return $v === null ? 0.0 : floor($v * 2 + 1e-9) / 2;
    }
}
