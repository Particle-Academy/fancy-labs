<?php

declare(strict_types=1);

namespace App\Lab\Judging\Calibration;

use App\Lab\Docs\SpendLedger;
use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Panel\PaidApproval;
use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\Judging\Scoring\PanelRunner;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The variant matrix: judge model x rubric variant x repeat over a run set of
 * reference (clean) and seeded-defect points, then MatrixMetrics and the
 * selection report. One owner approval covers one calibration; the whole plan
 * is priced against its cap before the first call.
 *
 * A calibration measures ONE configuration and expires with it (research 7.5):
 * the judges' model ids, the rubric digests and the prompt template are stored
 * with it.
 */
final class CalibrationRunner
{
    public function __construct(private readonly PanelRunner $runner = new PanelRunner, private readonly ScoringPoints $points = new ScoringPoints, private readonly SpendLedger $ledger = new SpendLedger) {}

    /**
     * @param  list<int>  $pointIds
     * @param  list<string>  $judgeIds
     * @param  list<string>  $referenceIds
     * @param  array{question?:?string, answer?:?string, cap?:?float}  $approval
     */
    public function run(array $pointIds, array $judgeIds, array $referenceIds, array $variants, int $repeats, JudgeGateway $gateway, array $approval = [], ?array $criteria = null, ?int $resumes = null, bool $allowPartial = false, ?int $rubricVersion = null, ?string $arm = null): array
    {
        if ($allowPartial && $resumes === null) {
            throw new PanelRefused('--allow-partial is for a resume only: a first run has no measured costs to project from.');
        }
        $original = $resumes === null ? null : $this->resumable($resumes, $pointIds, [...$judgeIds, ...$referenceIds], $variants, $repeats, $criteria, $rubricVersion);
        if (count($referenceIds) < 2) {
            throw new PanelRefused('A reference panel needs at least 2 judges (leave-one-out agreement needs one other).');
        }
        $meta = $this->meta($pointIds);
        if (! in_array('clean', array_column($meta, 'kind'), true) || ! in_array('defect', array_column($meta, 'kind'), true)) {
            throw new PanelRefused('A run set needs clean reference points AND seeded-defect points.');
        }
        $judges = array_map(static fn ($id) => JudgeSpec::find($id), array_values(array_unique([...$judgeIds, ...$referenceIds])));
        $opts = ['judges' => $judges, 'purpose' => 'calibrate', 'variants' => $variants, 'repeats' => $repeats, 'gateway' => $gateway]
            + ($criteria === null ? [] : ['criteria' => $criteria])
            + ($rubricVersion === null ? [] : ['rubric_version' => $rubricVersion]);

        $plan = ['calls' => 0, 'estimate_usd' => 0.0];
        $ok = null;
        $session = null;
        $spentBefore = 0.0;
        if ($gateway->spends()) {
            if ($original !== null) {
                // The original's approval, cap and ledger session: one cap for
                // everything spent under that approval, the stopped run included.
                $ok = ['question' => null, 'answer' => null, 'cap' => (float) $original->cap_usd];
                $session = $original->ledger_session ?? 'judging-cal-'.$original->id;
                $spentBefore = $this->ledger->total($session);
            } else {
                $ok = PaidApproval::assert($approval['question'] ?? null, $approval['answer'] ?? null, $approval['cap'] ?? null, $arm);
            }
            foreach ($pointIds as $pid) {
                $e = $this->runner->run($pid, $opts + ['estimate_only' => true]);
                $plan['calls'] += $e['calls'];
                $plan['estimate_usd'] += $e['estimate_usd'];
            }
            if ($allowPartial && $spentBefore + $plan['estimate_usd'] > $ok['cap']) {
                // Project from what THIS configuration's calls actually cost (priced
                // usage in the shared ledger session), per model; a model with no
                // history is projected at its worst case. The per-call hard cap is
                // unchanged, so the run may stop early but cannot overspend.
                $avg = [];
                foreach (DB::table('spend_ledger')->where('session', $session)->get(['model', 'cost_usd', 'usage']) as $r) {
                    if ((json_decode($r->usage, true)['settlement'] ?? null) === 'priced_usage') {
                        $avg[$r->model][] = (float) $r->cost_usd;
                    }
                }
                $perJudge = intdiv($plan['calls'], max(1, count($judges)));
                $plan['projected_usd'] = 0.0;
                foreach ($judges as $j) {
                    $plan['projected_usd'] += isset($avg[$j->model])
                        ? $perJudge * array_sum($avg[$j->model]) / count($avg[$j->model])
                        : $plan['estimate_usd'] / max(1, count($judges));
                }
                $plan['projected_usd'] = round($plan['projected_usd'], 6);
                $plan['allow_partial'] = true;
                $plan['spent_before_usd'] = $spentBefore;
                if ($spentBefore + $plan['projected_usd'] > $ok['cap']) {
                    throw new PanelRefused(sprintf('Refused: even on measured costs the resume projects $%.4f on top of $%.4f spent, over the cap of $%.2f.', $plan['projected_usd'], $spentBefore, $ok['cap']));
                }
            } elseif ($spentBefore + $plan['estimate_usd'] > $ok['cap']) {
                throw new PanelRefused(sprintf('Refused: the matrix is %d calls estimated at up to $%.4f; with $%.4f already spent under this approval that is over the approved cap of $%.2f. Nothing was called.',
                    $plan['calls'], $plan['estimate_usd'], $spentBefore, $ok['cap']));
            }
        }
        $thresholds = (array) config('judging.selection');
        $rubrics = array_map(static fn ($v) => (new RubricCatalog)->freeze((string) config('judging.rubric'), $v, $rubricVersion)->digest, $variants);
        $id = DB::table('judging_calibrations')->insertGetId([
            'judges' => json_encode(array_map(static fn ($j) => $j->toArray(), $judges), JSON_THROW_ON_ERROR),
            'reference_panel' => json_encode($referenceIds, JSON_THROW_ON_ERROR),
            'variants' => json_encode(array_combine($variants, $rubrics), JSON_THROW_ON_ERROR),
            'repeats' => $repeats, 'point_ids' => json_encode($pointIds, JSON_THROW_ON_ERROR), 'gateway' => $gateway->name(),
            'approval_question' => $ok['question'] ?? null, 'approval_answer' => $ok['answer'] ?? null, 'cap_usd' => $ok['cap'] ?? ($original?->cap_usd),
            'arm' => $arm,
            'resumes_id' => $original?->id,
            'thresholds' => json_encode($thresholds, JSON_THROW_ON_ERROR), 'state' => 'running', 'created_at' => now(),
            // Recorded so a later second provider reads as a configuration change in the data.
            'family_rule' => json_encode(Panel::familyRule() + ['judge_families' => array_combine(array_map(static fn ($j) => $j->id, $judges), array_map(static fn ($j) => $j->family, $judges))], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'criteria' => $criteria === null ? null : json_encode(array_values($criteria), JSON_THROW_ON_ERROR),
        ]);
        if ($ok !== null) {
            $session ??= 'judging-cal-'.$id;
        } elseif ($original !== null) {
            $session = $original->ledger_session ?? 'judging-cal-'.$original->id;
        }
        DB::table('judging_calibrations')->where('id', $id)->update(['ledger_session' => $session]);
        if ($ok === null) {
            $session = null;
        }
        $scores = [];
        $state = 'finished';
        foreach ($pointIds as $pid) {
            $pass = $this->runner->run($pid, $opts + ['calibration_id' => $id] + ($ok === null ? [] : ['preapproved' => ['cap' => $ok['cap'], 'ledger_session' => $session, 'allow_partial' => $allowPartial]]));
            $scores[$pid] = PanelRunner::scores($pass['pass_id']);
            if ($pass['state'] !== 'finished') {
                $state = $pass['state'];
                break;
            }
        }
        $this->store($id, $meta, $scores, array_map(static fn ($j) => $j->id, $judges), $referenceIds, $criteria, $thresholds,
            ['_spent_usd' => $session === null ? 0.0 : $this->ledger->total($session), '_plan' => $plan + ['rubric_version' => $rubricVersion, 'prompt_template' => (string) config('judging.prompt_template')]]);
        DB::table('judging_calibrations')->where('id', $id)->update(['state' => $state, 'finished_at' => now()]);

        return $this->get($id);
    }

    /**
     * Recompute a calibration's metrics and selection from its stored scores
     * (zero paid): for a statistic added after it ran. Its plan and spend are
     * kept; only derived numbers change.
     */
    public function recompute(int $id): array
    {
        $row = DB::table('judging_calibrations')->find($id) ?? throw new RuntimeException("No calibration {$id}.");
        $meta = $this->meta(json_decode($row->point_ids, true));
        $scores = [];
        foreach (DB::table('judging_passes')->where('calibration_id', $id)->orderBy('id')->get(['id', 'point_id']) as $pass) {
            $scores[(int) $pass->point_id] = PanelRunner::scores((int) $pass->id);
        }
        $old = json_decode((string) $row->metrics, true) ?? [];
        $keep = array_filter($old, static fn ($k) => str_starts_with((string) $k, '_') && $k !== '_panel', ARRAY_FILTER_USE_KEY);
        $this->store($id, $meta, $scores, array_column(json_decode($row->judges, true), 'id'), json_decode($row->reference_panel, true),
            json_decode((string) $row->criteria, true), json_decode($row->thresholds, true), $keep);

        return $this->get($id);
    }

    /** @param array<int, list<array<string,mixed>>> $scores */
    private function store(int $id, array $meta, array $scores, array $judgeIds, array $referenceIds, ?array $criteria, array $thresholds, array $extra): void
    {
        $criteria = array_values(array_filter((new RubricCatalog)->get((string) config('judging.rubric'), (string) config('judging.variants')[0])->judgedCriteria(),
            static fn ($c) => $c !== 'C1' && ($criteria === null || in_array($c, $criteria, true))));
        $metrics = MatrixMetrics::compute($meta, $scores, $judgeIds, $referenceIds, $criteria);
        $selection = MatrixMetrics::select($metrics, $thresholds + ['agreement' => 0.8, 'repeat_sd' => 0.1, 'detection' => 0.9, 'false_drop' => 0.1], (float) config('judging.rounds.noise_multiplier', 2.0));
        DB::table('judging_calibrations')->where('id', $id)->update([
            'metrics' => json_encode($metrics + ['_panel' => MatrixMetrics::panel($meta, $scores, $criteria)] + $extra, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'selection' => json_encode($selection, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        ]);
    }

    /**
     * A calibration stopped by the lab's own fault may be rerun once more under
     * its approval, with EXACTLY its settings: what the owner approved is that
     * run, not a different one. Only an approved (paid) original qualifies.
     */
    private function resumable(int $id, array $pointIds, array $judgeIds, array $variants, int $repeats, ?array $criteria, ?int $rubricVersion = null): object
    {
        $o = DB::table('judging_calibrations')->find($id) ?? throw new PanelRefused("No calibration {$id} to resume.");
        if (! str_starts_with((string) $o->state, 'stopped') || $o->approval_question === null) {
            throw new PanelRefused("Calibration {$id} is {$o->state}".($o->approval_question === null ? ' and has no owner approval' : '').': only a stopped, approved calibration can be resumed.');
        }
        if (DB::table('judging_calibrations')->where('resumes_id', $id)->whereIn('state', ['running', 'finished'])->exists()) {
            throw new PanelRefused("Calibration {$id} was already resumed.");
        }
        $sorted = static function (array $a): array {
            $a = array_values(array_unique(array_map('strval', $a)));
            sort($a);

            return $a;
        };
        $same = $sorted(json_decode($o->point_ids, true)) === $sorted($pointIds)
            && $sorted(array_column(json_decode($o->judges, true), 'id')) === $sorted($judgeIds)
            && $sorted(array_keys(json_decode($o->variants, true))) === $sorted($variants)
            && (int) $o->repeats === $repeats
            && $sorted(json_decode((string) $o->criteria, true) ?? []) === $sorted($criteria ?? []);
        // The same rubric TEXT too: each variant's digest must match the original's.
        $catalog = new RubricCatalog;
        foreach (json_decode($o->variants, true) as $variant => $digest) {
            $same = $same && $catalog->get((string) config('judging.rubric'), (string) $variant, $rubricVersion)->digest === $digest;
        }
        if (! $same) {
            throw new PanelRefused("A resume must use the same settings as calibration {$id} (points, judges, variants, repeats, criteria): its approval covers that run only.");
        }

        return $o;
    }

    public function get(int $id): array
    {
        $row = DB::table('judging_calibrations')->find($id) ?? throw new RuntimeException("No calibration {$id}.");
        if ($row->approval_question === null && $row->resumes_id !== null) {
            // A resume runs under its original's approval: show that approval.
            $orig = DB::table('judging_calibrations')->find($row->resumes_id);
            $row->approval_question = $orig?->approval_question;
            $row->approval_answer = $orig?->approval_answer;
        }

        return ['id' => (int) $row->id, 'state' => $row->state, 'judges' => json_decode($row->judges, true), 'reference_panel' => json_decode($row->reference_panel, true),
            'variants' => json_decode($row->variants, true), 'repeats' => (int) $row->repeats, 'point_ids' => json_decode($row->point_ids, true),
            'gateway' => $row->gateway, 'thresholds' => json_decode($row->thresholds, true),
            'family_rule' => json_decode((string) $row->family_rule, true), 'criteria' => json_decode((string) $row->criteria, true),
            'approval_question' => $row->approval_question, 'approval_answer' => $row->approval_answer,
            'cap_usd' => $row->cap_usd === null ? null : (float) $row->cap_usd, 'created_at' => $row->created_at, 'finished_at' => $row->finished_at,
            'error' => $row->error, 'arm' => $row->arm ?? null, 'resumes_id' => $row->resumes_id === null ? null : (int) $row->resumes_id, 'ledger_session' => $row->ledger_session,
            'metrics' => json_decode((string) $row->metrics, true), 'selection' => json_decode((string) $row->selection, true)];
    }

    /** @return array<int, array{kind:string, brief:string, target_kind:?string, target_id:?string}> */
    private function meta(array $pointIds): array
    {
        $out = [];
        foreach ($pointIds as $pid) {
            $p = $this->points->get((int) $pid);
            if ($p['kind'] === 'reference') {
                $out[$p['id']] = ['kind' => 'clean', 'brief' => $p['brief'], 'target_kind' => null, 'target_id' => null];
            } elseif ($p['kind'] === 'defect') {
                $d = DB::table('judging_defect_sites')->find($p['defect_site_id']);
                $out[$p['id']] = ['kind' => 'defect', 'brief' => $p['brief'], 'target_kind' => $d->target_kind, 'target_id' => $d->target_id];
            } else {
                throw new PanelRefused("Point {$pid} is a lane point; a calibration run set is reference and seeded-defect points only.");
            }
        }

        return $out;
    }
}
