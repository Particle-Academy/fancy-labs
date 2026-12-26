<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Lanes\LabRuns;

/**
 * A run's design-critique A/B, from its lane reports alone: how often
 * Charlotte's one revision made a page WORSE (the reviewer scored the revised
 * page below the page the critic saw), per arm (`screenshot`: items plus the
 * captures they concern; `text_only`: items only).
 *
 * The ONE summary: {@see LabRuns::find()} puts it on the run
 * (`critique_ab`), the run page renders it, and `lab:critique-ab` prints it.
 * Never recompute it in the client or the command.
 *
 * A lane counts once its critique ran. `revised`: a revision run started.
 * `judged_pairs`: both pages were judged; each is then `made_worse`,
 * `improved` or `unchanged` (equal scores). `unjudged`: revised, but one side
 * has no score (its `ab.reason` says why). `revision_failed`: of those, the
 * revision's turn failed and the page judged is the one the critic saw
 * (`ab.reason` `revision_failed`). `mean_delta`: after minus before,
 * over judged pairs, null with none. A lane whose arm is unknown counts in the
 * totals and in no arm.
 */
final class CritiqueAb
{
    public const ARMS = ['screenshot', 'text_only'];

    /**
     * @param  list<array<string, mixed>>  $lanes  shaped lanes, as LabRuns returns them
     * @return array<string, mixed>|null null when no lane ran a critique
     */
    public static function summarize(array $lanes): ?array
    {
        $total = self::empty();
        $arms = array_fill_keys(self::ARMS, self::empty());
        $deltas = ['all' => [], 'screenshot' => [], 'text_only' => []];
        foreach ($lanes as $lane) {
            $critique = $lane['report']['site']['critique'] ?? null;
            if (! is_array($critique)) {
                continue;
            }
            $shot = $critique['revision_includes_screenshot'] ?? null;
            $arm = $shot === true ? 'screenshot' : ($shot === false ? 'text_only' : null);
            $ab = is_array($critique['ab'] ?? null) ? $critique['ab'] : null;
            $counts = ['lanes' => 1, 'revised' => 0, 'judged_pairs' => 0, 'made_worse' => 0, 'improved' => 0, 'unchanged' => 0, 'unjudged' => 0, 'revision_failed' => 0];
            if (($critique['revision_ran'] ?? false) === true) {
                $counts['revised'] = 1;
                $counts['revision_failed'] = is_string($critique['revision_failed'] ?? null) ? 1 : 0;
                if ($ab !== null && ($ab['judged'] ?? false) === true && is_numeric($ab['delta'] ?? null)) {
                    $delta = (float) $ab['delta'];
                    $counts['judged_pairs'] = 1;
                    $counts[$delta < 0 ? 'made_worse' : ($delta > 0 ? 'improved' : 'unchanged')] = 1;
                    $deltas['all'][] = $delta;
                    if ($arm !== null) {
                        $deltas[$arm][] = $delta;
                    }
                } else {
                    $counts['unjudged'] = 1;
                }
            }
            foreach ($counts as $key => $n) {
                $total[$key] += $n;
                if ($arm !== null) {
                    $arms[$arm][$key] += $n;
                }
            }
        }
        if ($total['lanes'] === 0) {
            return null;
        }
        foreach (self::ARMS as $arm) {
            $arms[$arm]['mean_delta'] = self::mean($deltas[$arm]);
        }

        return $total + ['arms' => $arms];
    }

    /** @return array<string, int> */
    private static function empty(): array
    {
        return ['lanes' => 0, 'revised' => 0, 'judged_pairs' => 0, 'made_worse' => 0, 'improved' => 0, 'unchanged' => 0, 'unjudged' => 0, 'revision_failed' => 0];
    }

    /** @param list<float> $values */
    private static function mean(array $values): ?float
    {
        return $values === [] ? null : round(array_sum($values) / count($values), 1);
    }
}
