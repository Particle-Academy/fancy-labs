<?php

declare(strict_types=1);

namespace App\Lab\Judging\Scoring;

use App\Lab\Docs\SpendLedger;
use App\Lab\Judging\Checklist\ItemEvaluator;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Panel\CostEstimate;
use App\Lab\Judging\Panel\JudgeCall;
use App\Lab\Judging\Panel\JudgeGateway;
use App\Lab\Judging\Panel\JudgePrompt;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Panel\PaidApproval;
use App\Lab\Judging\Panel\Panel;
use App\Lab\Judging\Panel\PanelRefused;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rubrics\RubricCatalog;
use App\Lab\Judging\Stats\Scale;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * One judging pass: judges x rubric variants x repeats over one scoring point,
 * against one target checklist (T_r). Every call is rendered first, so a paid
 * pass is priced in full and refused BEFORE its first call if it could exceed
 * the owner's cap; then each call runs in its own fresh context and each answer
 * is appended to the score log with every field of research 7.7, including the
 * ones that went wrong. The aggregate is computed from that log.
 */
final class PanelRunner
{
    public function __construct(
        private readonly ScoringPoints $points = new ScoringPoints,
        private readonly ChangeRequests $changeRequests = new ChangeRequests,
        private readonly RubricCatalog $rubrics = new RubricCatalog,
        private readonly SpendLedger $ledger = new SpendLedger,
    ) {}

    /**
     * @param  array{judges?: list<JudgeSpec>, panel?: ?Panel, variants?: list<string>, repeats?: int, target_round?: int,
     *               gateway: JudgeGateway, approval?: ?string, answer?: ?string, cap?: ?float, purpose?: string,
     *               calibration_id?: ?int, floors?: array<string,float>}  $o
     */
    public function run(int $pointId, array $o): array
    {
        $point = $this->points->get($pointId);
        $panel = $o['panel'] ?? null;
        $judges = $o['judges'] ?? ($panel?->judges ?? throw new PanelRefused('A pass needs a panel or a list of judges.'));
        $purpose = $o['purpose'] ?? 'score';
        if ($purpose === 'score' && $panel === null) {
            throw new PanelRefused('A scoring pass needs a valid panel (Panel::resolve); a bare judge list is for calibration only.');
        }
        $variants = $o['variants'] ?? (array) config('judging.variants');
        $repeats = (int) ($o['repeats'] ?? config('judging.repeats.score'));
        $targetRound = (int) ($o['target_round'] ?? $point['round']);
        if ($repeats < 1 || $repeats > 10) {
            throw new PanelRefused('Repeats are 1 to 10.');
        }
        if ($targetRound < $point['round'] || $targetRound > (int) config('judging.rounds.max', 2)) {
            throw new PanelRefused("A round-{$point['round']} point can be scored against target rounds {$point['round']} to ".config('judging.rounds.max', 2).'.');
        }
        $gateway = $o['gateway'];
        $target = $this->changeRequests->target($point['brief'], $point['lane_id'], $targetRound);
        // A named rubric version (the C6 v1/v2 A/B), or the rubric's default.
        $version = isset($o['rubric_version']) ? (int) $o['rubric_version'] : null;
        $rubrics = array_map(fn (string $v) => $this->rubrics->freeze((string) config('judging.rubric'), $v, $version), $variants);
        $pack = $this->points->pack($point);
        $inspection = $this->points->inspection($point);

        $judgedItems = array_values(array_map(static fn ($i) => $i['id'], array_filter($target['items'], static fn ($i) => $i['kind'] === 'judged')));
        // A calibration may judge only the criteria its seeded defects exercise;
        // a scoring pass always judges every criterion, or Q would be partial.
        $only = $o['criteria'] ?? null;
        if ($only !== null) {
            if ($purpose === 'score') {
                throw new PanelRefused('A scoring pass judges every criterion; --criteria is for calibration.');
            }
            $unknown = array_diff($only, $rubrics[0]->judgedCriteria());
            if ($only === [] || $unknown !== []) {
                throw new PanelRefused('Only judged criteria can be selected ('.implode(', ', $rubrics[0]->judgedCriteria()).'); not: '.implode(', ', $unknown).'.');
            }
        }
        $calls = [];
        foreach ($rubrics as $rubric) {
            foreach ($rubric->judgedCriteria() as $c) {
                if ($only !== null && ! in_array($c, $only, true)) {
                    continue;
                }
                if ($rubric->criteria[$c]['method'] === 'checklist' && $judgedItems === []) {
                    continue;
                }
                $units = $rubric->criteria[$c]['unit'] === 'route' ? $pack->routes() : ['site'];
                foreach ($units as $unit) {
                    foreach ($judges as $judge) {
                        for ($k = 0; $k < $repeats; $k++) {
                            $calls[] = [$rubric, JudgePrompt::render($judge, $rubric, $c, $unit, $target, $pack, $inspection, $k)];
                        }
                    }
                }
            }
        }

        if ($o['estimate_only'] ?? false) {
            $usd = 0.0;
            $sizes = [];
            foreach ($calls as [, $call]) {
                $usd += CostEstimate::call($call)['usd'];
                $sizes[] = ['judge' => $call->judge->id, 'chars' => mb_strlen($call->system) + mb_strlen($call->prompt), 'images' => count($call->images)];
            }

            return ['calls' => count($calls), 'estimate_usd' => round($usd, 6), 'sizes' => $sizes];
        }

        $approval = null;
        $estimate = 0.0;
        $preapproved = $o['preapproved'] ?? null;
        if ($gateway->spends() && $preapproved !== null) {
            // A calibration's one approval covers its passes; its whole plan was
            // priced against the cap before the first pass started.
            $approval = ['question' => null, 'answer' => null, 'cap' => (float) $preapproved['cap'], 'session' => (string) $preapproved['ledger_session']];
        } elseif ($gateway->spends()) {
            $approval = PaidApproval::assert($o['approval'] ?? null, $o['answer'] ?? null, $o['cap'] ?? null);
        }
        if ($approval !== null) {
            foreach ($calls as [, $call]) {
                $estimate += CostEstimate::call($call)['usd'];
            }
            $spentSoFar = isset($approval['session']) ? $this->ledger->total($approval['session']) : 0.0;
            // A resume started on measured costs (--allow-partial) skips only this
            // up-front worst case; the per-call guard below still holds the cap.
            if ($spentSoFar + $estimate > $approval['cap'] && ! ($preapproved['allow_partial'] ?? false)) {
                throw new PanelRefused(sprintf('Refused: %d calls are estimated at up to $%.4f, over the approved cap of $%.2f. Nothing was called.', count($calls), $estimate, $approval['cap']));
            }
        }

        $passId = DB::table('judging_passes')->insertGetId([
            'point_id' => $pointId, 'target_round' => $targetRound, 'purpose' => $purpose, 'calibration_id' => $o['calibration_id'] ?? null,
            'gateway' => $gateway->name(),
            'judges' => json_encode($panel?->toArray() ?? ['judges' => array_map(static fn (JudgeSpec $j) => $j->toArray(), $judges)], JSON_THROW_ON_ERROR),
            'variants' => json_encode(array_map(static fn ($r) => ['variant' => $r->variant, 'version' => $r->version, 'digest' => $r->digest], $rubrics), JSON_THROW_ON_ERROR),
            'repeats' => $repeats, 'checklist_digest' => $target['digest'],
            'family_rule' => json_encode(Panel::familyRule(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'approval_question' => $approval['question'] ?? null, 'approval_answer' => $approval['answer'] ?? null, 'cap_usd' => $approval['cap'] ?? null,
            'state' => 'running', 'created_at' => now(),
        ]);
        $session = $gateway->spends() ? ($approval['session'] ?? 'judging-pass-'.$passId) : null;
        if ($session !== null) {
            DB::table('judging_passes')->where('id', $passId)->update(['ledger_session' => $session]);
        }

        $state = 'finished';
        foreach ($calls as [$rubric, $call]) {
            if ($approval !== null && $this->ledger->total($session) + CostEstimate::call($call)['usd'] > $approval['cap']) {
                $state = 'stopped_at_cap';
                break;
            }
            $error = $this->score($passId, $point, $targetRound, $rubric, $call, $gateway, ['ledger_session' => $session, 'subject' => 'point-'.$pointId], $judgedItems);
            // A rejected credential fails every later call the same way, and each
            // failure is booked at its reserved maximum: stop at the first one.
            if ($error !== null && preg_match('/Error \[(401|403)\]|authentication_error|permission_error/i', $error) === 1) {
                // The state column is varchar(16), which Postgres enforces and SQLite does not.
                $state = 'stopped_auth';
                break;
            }
        }

        $result = $this->aggregate($passId, $point, $target, $pack, $inspection, $o['floors'] ?? []);
        DB::table('judging_passes')->where('id', $passId)->update(['state' => $state, 'finished_at' => now()]);

        return ['pass_id' => $passId, 'state' => $state, 'calls' => count($calls), 'estimate_usd' => round($estimate, 6),
            'spent_usd' => $session === null ? 0.0 : $this->ledger->total($session), 'result' => $result];
    }

    /** @param array{ledger_session:?string, subject:string} $account */
    /** @return ?string the error, when the call failed */
    private function score(int $passId, array $point, int $targetRound, $rubric, JudgeCall $call, JudgeGateway $gateway, array $account, array $judgedItems): ?string
    {
        $started = now();
        $t0 = hrtime(true);
        $answer = null;
        $parsed = null;
        $error = null;
        try {
            $answer = $gateway->answer($call, $account);
            $parsed = JudgePrompt::parse($call, $answer->structured, $judgedItems);
        } catch (Throwable $e) {
            $error = mb_substr($e::class.': '.$e->getMessage(), 0, 2000);
        }
        DB::table('judging_scores')->insert([
            'pass_id' => $passId, 'point_id' => $point['id'], 'target_round' => $targetRound, 'unit' => $call->unit,
            'criterion_id' => $call->criterion, 'rubric_id' => $rubric->id, 'rubric_version' => $rubric->version,
            'rubric_variant' => $rubric->variant, 'rubric_digest' => $rubric->digest, 'checklist_digest' => $call->artifactHashes['checklist'],
            // Both ids: the requested one is the comparable identity; the returned
            // meta->model is stored as the provider sent it (Prism: not normalised).
            'judge_id' => $call->judge->id, 'judge_model_id' => $call->judge->model, 'judge_model_returned' => $answer === null || $answer->modelId === '' ? null : $answer->modelId,
            'judge_provider' => $call->judge->provider, 'cache_read_tokens' => $answer?->cacheReadTokens, 'cache_write_tokens' => $answer?->cacheWriteTokens,
            'judge_family' => $call->judge->family, 'prompt_template_id' => $call->templateId, 'prompt_hash' => $call->promptHash,
            'input_artifact_hashes' => json_encode($call->artifactHashes, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'temperature' => $call->judge->temperature, 'top_p' => null, 'max_tokens' => $call->judge->maxTokens, 'seed' => null,
            'repeat_index' => $call->repeat, 'score' => $parsed['score'] ?? null,
            'scale' => json_encode(Scale::LEVELS, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'rationale' => $parsed['reason'] ?? null,
            'evidence_refs' => json_encode($parsed['evidence'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'item_verdicts' => json_encode($parsed['items'] ?? [], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'input_tokens' => $answer?->inputTokens, 'output_tokens' => $answer?->outputTokens, 'cost_usd' => $answer?->costUsd,
            'latency_ms' => $answer?->latencyMs ?? (int) ((hrtime(true) - $t0) / 1_000_000), 'harness_version' => $answer?->harnessVersion,
            'error' => $error, 'started_at' => $started, 'finished_at' => now(), 'created_at' => now(),
            // A rejected answer is kept, so a rejection can be audited; an accepted
            // one already lives in its own columns.
            'raw_answer' => $error !== null && $answer !== null ? json_encode($answer->structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR) : null,
        ]);

        return $error;
    }

    private function aggregate(int $passId, array $point, array $target, $pack, array $inspection, array $floors): array
    {
        $codeItems = [];
        foreach ($point['items'] as $i) {
            $codeItems[$i['id']] = $i;
        }
        foreach ($target['items'] as $item) {
            if ($item['kind'] === 'executable' && ! isset($codeItems[$item['id']])) {
                $codeItems[$item['id']] = ItemEvaluator::evaluate($item, $inspection, $pack);
            }
        }
        $scores = self::scores($passId);
        $criteria = $this->rubrics->get((string) config('judging.rubric'), (string) config('judging.variants')[0])->criteria;
        $agg = Aggregator::aggregate($criteria, $scores, $target['items'], $codeItems, $point['summary'], $floors);
        $gatesPass = GateEvaluator::allPass($point['gates']);
        $params = $agg['params'] + ['target_round' => $target['round'], 'checklist_digest' => $target['digest'], 'brief_checklist_digest' => $target['brief_digest'],
            'errors' => count(array_filter($scores, static fn ($s) => $s['error'] !== null)), 'scores' => count($scores)];
        DB::table('judging_results')->insert([
            'pass_id' => $passId, 'point_id' => $point['id'], 'target_round' => $target['round'],
            'criteria' => json_encode($agg['criteria'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE),
            'items' => json_encode($agg['items'], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE),
            'q' => $agg['q'], 'gates_pass' => $gatesPass, 'verdict' => $gatesPass ? 'DONE' : 'NOT_DONE',
            'params' => json_encode($params + ['excluded' => $agg['excluded']], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'created_at' => now(),
        ]);

        return self::result($passId);
    }

    /** @return list<array<string,mixed>> */
    public static function scores(int $passId): array
    {
        return DB::table('judging_scores')->where('pass_id', $passId)->orderBy('id')->get()->map(static function (object $s): array {
            $a = (array) $s;
            $a['score'] = $s->score === null ? null : (float) $s->score;
            $a['repeat_index'] = (int) $s->repeat_index;
            $a['item_verdicts'] = json_decode($s->item_verdicts, true);
            $a['input_artifact_hashes'] = json_decode($s->input_artifact_hashes, true);
            $a['evidence_refs'] = json_decode($s->evidence_refs, true);

            return $a;
        })->all();
    }

    public static function result(int $passId): array
    {
        $row = DB::table('judging_results')->where('pass_id', $passId)->first() ?? throw new RuntimeException("Pass {$passId} has no result.");

        return ['pass_id' => (int) $row->pass_id, 'point_id' => (int) $row->point_id, 'target_round' => (int) $row->target_round,
            'criteria' => json_decode($row->criteria, true), 'items' => json_decode($row->items, true),
            'q' => $row->q === null ? null : (float) $row->q, 'gates_pass' => (bool) $row->gates_pass, 'verdict' => $row->verdict,
            'params' => json_decode($row->params, true)];
    }
}
