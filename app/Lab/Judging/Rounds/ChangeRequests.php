<?php

declare(strict_types=1);

namespace App\Lab\Judging\Rounds;

use App\Lab\Judging\Checklist\ChecklistStore;
use App\Lab\Judging\Checklist\ItemEvaluator;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Points\ScoringPoints;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * A tester's change requests on a DONE lane (owner, 2026-11-12): at most two
 * rounds, by a human or an agent, stored VERBATIM (text plus its sha256, in an
 * append-only table). Each request carries an itemised acceptance checklist
 * frozen by the tester (research 7.8): an item with a predicate is decided by
 * code, an item without one by the panel.
 *
 * Round r may be submitted only when round r-1 has a scoring point whose gates
 * all passed (DONE), and only once.
 */
final class ChangeRequests
{
    /**
     * @param  list<array{text:string, weight?:float, targets?:list<string>, predicate?:array}>  $items
     */
    public function submit(int $laneId, int $round, string $testerKind, string $tester, string $text, array $items): array
    {
        $max = (int) config('judging.rounds.max', 2);
        if ($round < 1 || $round > $max) {
            throw new InvalidArgumentException("A change request is round 1 to {$max}.");
        }
        if (! in_array($testerKind, ['human', 'agent'], true) || trim($tester) === '' || mb_strlen($tester) > 191) {
            throw new InvalidArgumentException('Name the tester and say whether it is a human or an agent.');
        }
        if (trim($text) === '') {
            throw new InvalidArgumentException('A change request needs its text.');
        }
        if ($items === [] || count($items) > 20) {
            throw new InvalidArgumentException('A change request needs 1 to 20 acceptance items.');
        }
        if (DB::table('judging_change_requests')->where(['lane_id' => $laneId, 'round' => $round])->exists()) {
            throw new RuntimeException("Round {$round} of lane {$laneId} already has its change request.");
        }
        if ($round > 1 && ! DB::table('judging_change_requests')->where(['lane_id' => $laneId, 'round' => $round - 1])->exists()) {
            throw new RuntimeException('Round '.($round - 1).' has no change request yet.');
        }
        $previous = (new ScoringPoints)->forLane($laneId, $round - 1);
        if ($previous === null) {
            throw new RuntimeException('Round '.($round - 1)." of lane {$laneId} has no scoring point: collect it first (judging:collect).");
        }
        if (! GateEvaluator::allPass($previous['gates'])) {
            throw new RuntimeException('Round '.($round - 1).' is not DONE: a gate failed or was not measured. Change requests start from a DONE site.');
        }

        $stored = [];
        foreach (array_values($items) as $n => $item) {
            $itemText = trim((string) ($item['text'] ?? ''));
            if ($itemText === '') {
                throw new InvalidArgumentException('Every acceptance item needs text.');
            }
            $targets = array_values(array_unique(array_map('strval', (array) ($item['targets'] ?? []))));
            foreach ($targets as $t) {
                if (preg_match('/\AC(1[01]|[1-9])\z/', $t) !== 1) {
                    throw new InvalidArgumentException("Unknown criterion '{$t}' in targets.");
                }
            }
            $predicate = $item['predicate'] ?? null;
            if ($predicate !== null && (! is_array($predicate) || ! in_array($predicate['type'] ?? null, ItemEvaluator::CR_PREDICATES, true))) {
                throw new InvalidArgumentException('A predicate is one of: '.implode(', ', ItemEvaluator::CR_PREDICATES).'.');
            }
            $weight = (float) ($item['weight'] ?? 1.0);
            if (! is_finite($weight) || $weight <= 0 || $weight > 10) {
                throw new InvalidArgumentException('An item weight is above 0 and at most 10.');
            }
            $stored[] = ['id' => "cr{$round}:".($n + 1), 'kind' => $predicate === null ? 'judged' : 'executable', 'text' => $itemText,
                'weight' => $weight, 'criteria' => ['C1'], 'targets' => $targets, 'predicate' => $predicate, 'source' => "change_request.round{$round}"];
        }
        DB::table('judging_change_requests')->insert([
            'lane_id' => $laneId, 'round' => $round, 'tester_kind' => $testerKind, 'tester' => $tester,
            'text' => $text, 'text_sha256' => hash('sha256', $text),
            'items' => json_encode($stored, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
            'created_at' => now(),
        ]);

        return $this->get($laneId, $round) ?? throw new RuntimeException('The change request was not stored.');
    }

    public function get(int $laneId, int $round): ?array
    {
        $row = DB::table('judging_change_requests')->where(['lane_id' => $laneId, 'round' => $round])->first();

        return $row === null ? null : ['lane_id' => (int) $row->lane_id, 'round' => (int) $row->round, 'tester_kind' => $row->tester_kind,
            'tester' => $row->tester, 'text' => $row->text, 'text_sha256' => $row->text_sha256, 'items' => json_decode($row->items, true), 'created_at' => $row->created_at];
    }

    /**
     * T_r: the frozen brief checklist plus every change-request item of rounds
     * 1..r. Every round is scored against the CURRENT target, so a round that
     * adds requirements does not read as a drop (research 4, takeaway 2).
     *
     * @return array{digest:string, items:list<array<string,mixed>>, brief_digest:string, round:int}
     */
    public function target(string $briefSlug, ?int $laneId, int $round): array
    {
        $brief = (new ChecklistStore)->freeze($briefSlug);
        $items = $brief['items'];
        for ($r = 1; $r <= $round && $laneId !== null; $r++) {
            $cr = $this->get($laneId, $r) ?? throw new RuntimeException("Round {$r} of lane {$laneId} has no change request.");
            $items = [...$items, ...$cr['items']];
        }

        return ['digest' => ChecklistStore::digest($items), 'items' => $items, 'brief_digest' => $brief['digest'], 'round' => $round];
    }
}
