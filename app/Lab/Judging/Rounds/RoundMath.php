<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rounds;

use App\Lab\Judging\Stats\Scale;

/**
 * Scoring one change-request round, exactly as research 7.8 specifies. Pure.
 *
 * Both rounds are scored against the SAME current target T_r (brief items plus
 * every change-request item so far), so new requirements do not read as a drop.
 *
 *   SAT_r   = sum(w_i * sat_i) / sum(w_i) over CR_r                 (sat in {1, 0.5, 0})
 *   FIX_r   = |Failed(r-1) n Passed(r)| / |Failed(r-1)| over T_(r-1)  (null if nothing failed)
 *   delta_c = s_c(r) - s_c(r-1); flat if |delta_c| <= eps_c; targeted if a CR_r item names c
 *             (C1 is always targeted: change-request items are part of its checklist)
 *   R_gate  = gates pass at r-1 and fail at r
 *   R_item  = items of T_(r-1) with p = 1 at r-1 and p = 0 at r
 *   R_crit  = untargeted criteria with delta_c < -eps_c
 *   A_r     = sum(w_i * p_i(r)) / sum(w_i) over T_r;  A_(r-1)^(T_r) the same on round r-1
 *   M_r     = (A_r - A_(r-1)^(T_r)) + mu * mean(delta_c, untargeted) - lambda * (R_item + R_crit) / |T_r|
 *   eps_M   = noise_multiplier x SD of M over the judges' repeats
 *   AWAY    if R_gate > 0 or M_r < -eps_M;  TOWARD if M_r > eps_M and R_gate = 0;  else NEUTRAL
 *
 * Deltas are taken only over criteria applicable and reliable at BOTH rounds;
 * the rest are listed, never silently treated as zero change.
 */
final class RoundMath
{
    public const FORMULA = 'research-7.8/v1';

    /** @param array<string,mixed> $in */
    public static function compute(array $in): array
    {
        $mu = (float) $in['mu'];
        $lambda = (float) $in['lambda'];
        $mult = (float) $in['noise_multiplier'];
        $prevItems = $in['items_previous'];
        $curItems = $in['items_current'];
        $target = array_values($in['target_items']);
        $crItems = $in['change_request_items'];
        $targeted = ['C1' => true];
        foreach ($crItems as $i) {
            foreach ($i['targets'] ?? [] as $c) {
                $targeted[$c] = true;
            }
        }

        $weight = static fn (string $id, array $items): float => (float) ($items[$id]['weight'] ?? 1.0);
        $p = static fn (array $items, string $id, ?int $k = null): float => (float) ($k !== null && isset($items[$id]['per_repeat'][$k]) ? $items[$id]['per_repeat'][$k] : ($items[$id]['p'] ?? 0.0));
        $alignment = static function (array $items, ?int $k = null) use ($target, $weight, $p): float {
            $w = 0.0;
            $sum = 0.0;
            foreach ($target as $id) {
                $w += $weight($id, $items);
                $sum += $weight($id, $items) * $p($items, $id, $k);
            }

            return $w > 0 ? $sum / $w : 0.0;
        };

        // 1. Satisfaction and fix rate.
        $w = 0.0;
        $sum = 0.0;
        foreach ($crItems as $i) {
            $w += (float) $i['weight'];
            $sum += (float) $i['weight'] * $p($curItems, $i['id']);
        }
        $sat = $w > 0 ? round($sum / $w, 5) : null;
        $failed = array_values(array_filter($in['previous_target_items'], static fn ($id) => $p($prevItems, $id) === 0.0));
        $fixed = array_values(array_filter($failed, static fn ($id) => $p($curItems, $id) === 1.0));
        $fixRate = $failed === [] ? null : round(count($fixed) / count($failed), 5);

        // 2. Deltas.
        $deltas = [];
        $skipped = [];
        $eps = [];
        foreach ($in['criteria_current'] as $c => $cur) {
            $prev = $in['criteria_previous'][$c] ?? null;
            if ($prev === null || ! ($cur['applicable'] ?? false) || ! ($prev['applicable'] ?? false) || ! ($cur['reliable'] ?? false) || ! ($prev['reliable'] ?? false)
                || $cur['score'] === null || $prev['score'] === null) {
                $skipped[] = $c;

                continue;
            }
            $e = max((float) ($prev['eps'] ?? 0.0), (float) ($cur['eps'] ?? 0.0));
            $eps[$c] = $e;
            $d = (float) $cur['score'] - (float) $prev['score'];
            $deltas[$c] = ['previous' => (float) $prev['score'], 'current' => (float) $cur['score'], 'delta' => round($d, 5), 'eps' => $e,
                'direction' => abs($d) <= $e + 1e-9 ? 'flat' : ($d > 0 ? 'up' : 'down'), 'targeted' => isset($targeted[$c])];
        }

        // 3. Regressions.
        $rGate = [];
        foreach ($in['gates_current'] as $g) {
            foreach ($in['gates_previous'] as $pg) {
                if ($pg['id'] === $g['id'] && in_array($pg['status'], ['pass', 'partial'], true) && $g['status'] === 'fail') {
                    $rGate[] = $g['id'];
                }
            }
        }
        $rItem = array_values(array_filter($in['previous_target_items'], static fn ($id) => $p($prevItems, $id) === 1.0 && $p($curItems, $id) === 0.0));
        $rCrit = array_keys(array_filter($deltas, static fn ($d) => ! $d['targeted'] && $d['delta'] < -$d['eps'] - 1e-9));

        // 4 + 5. Alignment and movement, overall and per repeat.
        $aCur = $alignment($curItems);
        $aPrev = $alignment($prevItems);
        $untargeted = array_filter($deltas, static fn ($d) => ! $d['targeted']);
        $drift = $untargeted === [] ? 0.0 : array_sum(array_column($untargeted, 'delta')) / count($untargeted);
        $penalty = count($target) > 0 ? (count($rItem) + count($rCrit)) / count($target) : 0.0;
        $m = ($aCur - $aPrev) + $mu * $drift - $lambda * $penalty;

        $repeats = [];
        foreach ([...array_values($curItems), ...array_values($prevItems)] as $i) {
            $repeats = [...$repeats, ...array_keys($i['per_repeat'] ?? [])];
        }
        foreach ([...array_values($in['criteria_current']), ...array_values($in['criteria_previous'])] as $c) {
            $repeats = [...$repeats, ...array_keys($c['per_repeat'] ?? [])];
        }
        $repeats = array_values(array_unique($repeats));
        sort($repeats);
        $mk = [];
        foreach ($repeats as $k) {
            $driftK = [];
            foreach (array_keys($untargeted) as $c) {
                $cur = $in['criteria_current'][$c]['per_repeat'][$k] ?? $in['criteria_current'][$c]['score'];
                $prev = $in['criteria_previous'][$c]['per_repeat'][$k] ?? $in['criteria_previous'][$c]['score'];
                $driftK[] = (float) $cur - (float) $prev;
            }
            $mk[$k] = round(($alignment($curItems, $k) - $alignment($prevItems, $k)) + $mu * ($driftK === [] ? 0.0 : array_sum($driftK) / count($driftK)) - $lambda * $penalty, 6);
        }
        $epsM = count($mk) >= 2 ? round($mult * Scale::sd(array_values($mk)), 6) : null;
        $floor = $epsM ?? 0.0;

        $verdict = $rGate !== [] || $m < -$floor - 1e-9 ? 'AWAY' : ($m > $floor + 1e-9 ? 'TOWARD' : 'NEUTRAL');
        $d = $in['d_history'] ?? [];
        $d[(int) $in['round']] = round(1 - $aCur, 5);
        ksort($d);
        $converging = count($d) >= 2;
        $prevD = null;
        foreach ($d as $value) {
            if ($prevD !== null && ! ($prevD - $value > $floor + 1e-9)) {
                $converging = false;
            }
            $prevD = $value;
        }
        $total = count($rGate) + count($rItem) + count($rCrit);

        return [
            'round' => (int) $in['round'],
            'sat' => $sat,
            'fix_rate' => $fixRate,
            'fixed' => $fixed,
            'deltas' => $deltas,
            'deltas_skipped' => $skipped,
            'regressions' => ['gates' => $rGate, 'items' => $rItem, 'criteria' => array_values($rCrit), 'total' => $total],
            'a_current' => round($aCur, 6),
            'a_previous_on_current_target' => round($aPrev, 6),
            'distance' => round(1 - $aCur, 5),
            'drift' => round($drift, 6),
            'm' => round($m, 6),
            'm_per_repeat' => $mk,
            'eps_m' => $epsM,
            'verdict' => $verdict,
            'satisfied_with_regressions' => $sat === 1.0 && $total > 0,
            'trajectory' => $d,
            'converging' => $converging,
            'params' => ['formula' => self::FORMULA, 'mu' => $mu, 'lambda' => $lambda, 'noise_multiplier' => $mult, 'eps' => $eps,
                'eps_m' => $epsM, 'eps_m_source' => $epsM === null ? 'none (one repeat): verdict on M uses 0' : 'sd of M over repeats',
                'target_size' => count($target), 'targeted' => array_keys($targeted)],
        ];
    }
}
