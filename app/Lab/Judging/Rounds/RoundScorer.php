<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rounds;

use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Scoring\PanelRunner;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Scores change-request round r of a lane: the round-r site AND the round-(r-1)
 * site, each judged against T_r in its own fresh pass (never "before" and
 * "after" side by side, and never with a prior score), then research 7.8 over
 * the two results. The movement noise needs repeats, so a round pass runs at
 * least two.
 *
 * A paid round makes two passes, so it needs two owner approvals: one each.
 */
final class RoundScorer
{
    public function __construct(
        private readonly ScoringPoints $points = new ScoringPoints,
        private readonly ChangeRequests $changeRequests = new ChangeRequests,
        private readonly PanelRunner $runner = new PanelRunner,
    ) {}

    /**
     * @param  array{panel: Panel, gateway: JudgeGateway, repeats?: int, variants?: list<string>,
     *               approvals?: array{current?: array{question:?string, answer:?string, cap:?float}, previous?: array{question:?string, answer:?string, cap:?float}}}  $o
     */
    public function score(int $laneId, int $round, array $o): array
    {
        $cr = $this->changeRequests->get($laneId, $round) ?? throw new RuntimeException("Round {$round} of lane {$laneId} has no change request.");
        $current = $this->points->forLane($laneId, $round) ?? throw new RuntimeException("Round {$round} of lane {$laneId} has no scoring point: the builder must report DONE again and the site be collected.");
        $previous = $this->points->forLane($laneId, $round - 1) ?? throw new RuntimeException('Round '.($round - 1)." of lane {$laneId} has no scoring point.");
        $repeats = (int) ($o['repeats'] ?? config('judging.repeats.round'));
        if ($repeats < 2) {
            throw new PanelRefused('A round needs at least 2 repeats: its movement noise (eps_M) is the spread of M across repeats.');
        }
        $common = ['panel' => $o['panel'], 'gateway' => $o['gateway'], 'repeats' => $repeats, 'target_round' => $round] + (isset($o['variants']) ? ['variants' => $o['variants']] : []);
        $a = $o['approvals'] ?? [];
        $cur = $this->runner->run($current['id'], $common + self::approval($a['current'] ?? []));
        $prev = $this->runner->run($previous['id'], $common + self::approval($a['previous'] ?? []));

        $target = $this->changeRequests->target($current['brief'], $laneId, $round);
        $targetPrev = $this->changeRequests->target($current['brief'], $laneId, $round - 1);
        $ids = static fn (array $t): array => array_values(array_map(static fn ($i) => $i['id'], array_filter($t['items'], static fn ($i) => $i['kind'] !== 'context')));
        $history = $this->history($laneId, $round, $prev['result'], $current['brief']);

        $result = RoundMath::compute([
            'round' => $round,
            'target_items' => $ids($target),
            'previous_target_items' => $ids($targetPrev),
            'change_request_items' => $cr['items'],
            'items_previous' => $prev['result']['items'], 'items_current' => $cur['result']['items'],
            'criteria_previous' => $prev['result']['criteria'], 'criteria_current' => $cur['result']['criteria'],
            'gates_previous' => $previous['gates'], 'gates_current' => $current['gates'],
            'mu' => (float) config('judging.rounds.mu'), 'lambda' => (float) config('judging.rounds.lambda'),
            'noise_multiplier' => (float) config('judging.rounds.noise_multiplier'), 'd_history' => $history,
        ]);
        $result['passes'] = ['current' => $cur['pass_id'], 'previous' => $prev['pass_id']];
        $result['points'] = ['current' => $current['id'], 'previous' => $previous['id']];
        $result['q'] = ['previous' => $prev['result']['q'], 'current' => $cur['result']['q']];
        $params = $result['params'] + ['passes' => $result['passes'], 'checklist_digest' => $target['digest'], 'change_request_sha256' => $cr['text_sha256'], 'repeats' => $repeats];
        DB::table('judging_round_results')->insert([
            'lane_id' => $laneId, 'round' => $round, 'verdict' => $result['verdict'],
            'result' => json_encode($result, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE),
            'params' => json_encode($params, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'created_at' => now(),
        ]);

        return $result;
    }

    public function latest(int $laneId, int $round): ?array
    {
        $row = DB::table('judging_round_results')->where(['lane_id' => $laneId, 'round' => $round])->orderByDesc('id')->first();

        return $row === null ? null : json_decode($row->result, true) + ['params' => json_decode($row->params, true)];
    }

    /** d_0 .. d_(r-1): stored round results first; d_0 from the brief items of the round-(r-1) pass when it is round 1. */
    private function history(int $laneId, int $round, array $previousResult, string $brief): array
    {
        if ($round > 1 && ($stored = $this->latest($laneId, $round - 1)) !== null) {
            return $stored['trajectory'];
        }
        $t0 = $this->changeRequests->target($brief, $laneId, 0);
        $w = 0.0;
        $sum = 0.0;
        foreach ($t0['items'] as $i) {
            if ($i['kind'] === 'context') {
                continue;
            }
            $w += (float) $i['weight'];
            $sum += (float) $i['weight'] * (float) ($previousResult['items'][$i['id']]['p'] ?? 0.0);
        }

        return [0 => $w > 0 ? round(1 - $sum / $w, 5) : 0.0];
    }

    private static function approval(array $a): array
    {
        return ['approval' => $a['question'] ?? null, 'answer' => $a['answer'] ?? null, 'cap' => $a['cap'] ?? null];
    }
}
