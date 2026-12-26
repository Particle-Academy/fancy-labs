<?php

declare(strict_types=1);

namespace App\Lab\Judging;

use App\Lab\Docs\SpendLedger;
use App\Lab\Judging\Calibration\CalibrationRunner;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rounds\RoundScorer;
use App\Lab\Judging\Scoring\PanelRunner;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A lane's three scoring points side by side (DONE, after round 1, after round
 * 2): each point's gates and its latest panel result against its own target,
 * each round's change request verbatim and its 7.8 result. Read-only.
 */
final class JudgingPresenter
{
    public function index(): array
    {
        $calibrations = new CalibrationRunner;
        $ledger = new SpendLedger;
        $cals = [];
        foreach (DB::table('judging_calibrations')->orderByDesc('id')->limit(20)->pluck('id') as $id) {
            $c = $calibrations->get((int) $id);
            // Spend under the approval: a resume shares its original's ledger session.
            $session = $c['ledger_session'] ?? ($c['approval_question'] === null ? null : 'judging-cal-'.$c['id']);
            $spent = $session === null ? 0 : $ledger->total($session);
            $metrics = $c['metrics'] ?? [];
            // This calibration's own share of a ledger session that a resume
            // chain shares: the spend booked while it ran.
            $own = $session === null ? 0.0 : round((float) DB::table('spend_ledger')->where('session', $session)
                ->where('created_at', '>=', $c['created_at'])->when($c['finished_at'] !== null, fn ($q) => $q->where('created_at', '<=', $c['finished_at']))
                ->sum('cost_usd'), 6);
            $cals[] = ['id' => $c['id'], 'own_spent_usd' => $own,
                'judge_names' => array_combine(array_column($c['judges'], 'id'), array_map(CalibrationOutcomes::judgeName(...), array_column($c['judges'], 'id'))), 'state' => $c['state'], 'gateway' => $c['gateway'], 'judges' => array_column($c['judges'], 'model', 'id'),
                'reference_panel' => $c['reference_panel'], 'variants' => array_keys($c['variants']), 'criteria' => $c['criteria'], 'repeats' => $c['repeats'],
                'point_ids' => $c['point_ids'], 'approval_question' => $c['approval_question'], 'approval_answer' => $c['approval_answer'],
                'cap_usd' => $c['cap_usd'], 'spent_usd' => $spent, 'family_rule' => $c['family_rule'], 'thresholds' => $c['thresholds'],
                'metrics' => array_filter($metrics, static fn ($k) => ! str_starts_with((string) $k, '_'), ARRAY_FILTER_USE_KEY),
                'plan' => $metrics['_plan'] ?? null, 'panel' => $metrics['_panel'] ?? null, 'selection' => $c['selection'], 'error' => $c['error'], 'resumes_id' => $c['resumes_id'], 'arm' => $c['arm'],
                'rubric_version' => $metrics['_plan']['rubric_version'] ?? null, 'created_at' => $c['created_at'], 'finished_at' => $c['finished_at']];
        }
        $labels = self::labels();
        $gateNames = $labels['gates'];
        $outcomes = CalibrationOutcomes::read($cals, $labels['criteria']);
        foreach ($cals as $i => $c) {
            $cals[$i]['outcome'] = $outcomes[$c['id']];
        }
        $points = DB::table('judging_points')->leftJoin('judging_defect_sites', 'judging_defect_sites.id', '=', 'judging_points.defect_site_id')
            ->orderByDesc('judging_points.id')->limit(40)
            ->get(['judging_points.id', 'judging_points.subject_kind', 'judging_points.brief_slug', 'judging_points.lane_id', 'judging_points.round',
                'judging_points.gates', 'judging_points.created_at', 'judging_defect_sites.defect_id', 'judging_defect_sites.severity',
                'judging_defect_sites.target_kind', 'judging_defect_sites.target_id'])
            ->map(static function (object $p) use ($gateNames, $labels): array {
                $gates = json_decode($p->gates, true);

                return ['id' => (int) $p->id, 'kind' => $p->subject_kind, 'brief' => $p->brief_slug, 'lane_id' => $p->lane_id === null ? null : (int) $p->lane_id,
                    'round' => (int) $p->round, 'defect' => $p->defect_id === null ? null : "{$p->defect_id} {$p->severity} ({$p->target_id})",
                    'defect_label' => $p->defect_id === null ? null : str_replace('-', ' ', (string) $p->defect_id).", {$p->severity}, aimed at "
                        .($p->target_kind === 'gate' ? ($gateNames[$p->target_id] ?? $p->target_id) : ($labels['criteria'][$p->target_id] ?? $p->target_id)),
                    'target_kind' => $p->target_kind, 'target_id' => $p->target_id,
                    'done' => GateEvaluator::allPass($gates), 'not_passing' => GateReadings::failing($gates), 'created_at' => $p->created_at];
            })->all();
        $points = GateReadings::annotate($points);

        return ['calibrations' => $cals, 'points' => $points, 'labels' => $labels, 'summary' => CalibrationOutcomes::summary($cals, $labels['criteria'])];
    }

    /**
     * Plain names for the criterion and gate codes (C6, G9), so the page can
     * say "Content and copy" and keep the code in a tooltip.
     *
     * @return array{criteria: array<string,string>, gates: array<string,string>}
     */
    public static function labels(): array
    {
        $criteria = [];
        $data = require database_path('data/judging_rubrics.php');
        foreach ($data[(string) config('judging.rubric')]['versions'] ?? [] as $version) {
            foreach ($version['criteria'] ?? [] as $id => $c) {
                $criteria[$id] = (string) $c['name'];
            }
        }

        return ['criteria' => $criteria, 'gates' => array_map(static fn (array $g): string => $g['name'], GateEvaluator::GATES)];
    }

    public function lane(int $laneId): array
    {
        $lane = DB::table('lab_lanes')->find($laneId) ?? throw new RuntimeException('No such lane.');
        $slug = DB::table('lab_runs')->join('lab_tests', 'lab_tests.id', '=', 'lab_runs.test_id')->where('lab_runs.id', $lane->run_id)->value('lab_tests.slug');
        $points = new ScoringPoints;
        $requests = new ChangeRequests;
        $rounds = new RoundScorer;
        $columns = [];
        for ($r = 0; $r <= (int) config('judging.rounds.max', 2); $r++) {
            $point = $points->forLane($laneId, $r);
            $result = null;
            if ($point !== null) {
                $pass = DB::table('judging_results')->where(['point_id' => $point['id'], 'target_round' => $r])->orderByDesc('id')->value('pass_id');
                $result = $pass === null ? null : PanelRunner::result((int) $pass);
            }
            $columns[] = [
                'round' => $r,
                'label' => $r === 0 ? 'DONE' : "After round {$r}",
                'point' => $point === null ? null : ['id' => $point['id'], 'created_at' => DB::table('judging_points')->where('id', $point['id'])->value('created_at'),
                    'gates' => $point['gates'], 'done' => GateEvaluator::allPass($point['gates']),
                    'items_failing' => array_values(array_column(array_filter($point['items'], static fn ($i) => $i['p'] < 1.0), 'id'))],
                'result' => $result === null ? null : ['q' => $result['q'], 'verdict' => $result['verdict'], 'criteria' => $result['criteria'], 'excluded' => $result['params']['excluded'] ?? []],
                'change_request' => $r === 0 ? null : $requests->get($laneId, $r),
                'round_result' => $r === 0 ? null : $rounds->latest($laneId, $r),
            ];
        }
        $next = null;
        foreach ($columns as $c) {
            if ($c['round'] > 0 && $c['change_request'] === null) {
                $prev = $columns[$c['round'] - 1]['point'];
                $next = ['round' => $c['round'], 'open' => $prev !== null && $prev['done'],
                    'why' => $prev === null ? 'Round '.($c['round'] - 1).' has no scoring point yet.' : ($prev['done'] ? null : 'Round '.($c['round'] - 1).' is not DONE.')];
                break;
            }
        }

        return ['lane' => ['id' => (int) $lane->id, 'brief' => $slug, 'builder' => $lane->builder ?? 'model', 'model' => $lane->model, 'status' => $lane->status],
            'columns' => $columns, 'next_request' => $next, 'max_rounds' => (int) config('judging.rounds.max', 2)];
    }
}
