<?php

declare(strict_types=1);

namespace App\Lab\Records;

use App\Lab\Judging\Checklist\ChecklistStore;
use App\Lab\Judging\GateReadings;
use App\Lab\Judging\Gates\GateEvaluator;
use App\Lab\Judging\Panel\JudgePrompt;
use App\Lab\Judging\Panel\JudgeSpec;
use App\Lab\Judging\Points\ScoringPoints;
use App\Lab\Judging\Rounds\ChangeRequests;
use App\Lab\Judging\Rubrics\RubricCatalog;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Everything the judging commands persist that /judging did not reach: every
 * scoring point (not only the latest 40) with every file it collected, every
 * pass and score on it, each score's transcript, and the catalog -- frozen
 * rubric versions, checklists and seeded-defect sites. Read-only: nothing here
 * freezes, scores or calls a model.
 */
final class JudgingRecords
{
    public static function dir(object $point): ArtifactDirectory
    {
        return new ArtifactDirectory((string) $point->artifact_dir, 'judging-point');
    }

    /** @return list<array<string,mixed>> */
    public function points(): array
    {
        $scores = DB::table('judging_scores')->selectRaw('point_id, count(*) as n')->groupBy('point_id')->pluck('n', 'point_id')->all();

        // Each point's `reading`: whether its gate results were what its planted flaw should cause.
        return GateReadings::annotate(DB::table('judging_points')->leftJoin('judging_defect_sites', 'judging_defect_sites.id', '=', 'judging_points.defect_site_id')
            ->orderByDesc('judging_points.id')
            ->get(['judging_points.*', 'judging_defect_sites.defect_id', 'judging_defect_sites.severity', 'judging_defect_sites.target_kind', 'judging_defect_sites.target_id'])
            ->map(static function (object $p) use ($scores): array {
                $gates = json_decode((string) $p->gates, true) ?: [];

                return ['id' => (int) $p->id, 'kind' => $p->subject_kind, 'brief' => $p->brief_slug, 'lane_id' => $p->lane_id === null ? null : (int) $p->lane_id,
                    'round' => (int) $p->round, 'defect' => $p->defect_id === null ? null : "{$p->defect_id} {$p->severity} ({$p->target_id})",
                    'target_kind' => $p->target_kind, 'target_id' => $p->target_id,
                    'done' => GateEvaluator::allPass($gates), 'not_passing' => GateReadings::failing($gates),
                    'scores' => (int) ($scores[$p->id] ?? 0), 'created_at' => $p->created_at];
            })->all());
    }

    /** @return array<string,mixed> */
    public function point(int $id): array
    {
        $row = DB::table('judging_points')->find($id) ?? throw new RuntimeException("No scoring point {$id}.");
        $point = (new ScoringPoints)->get($id);
        $dir = self::dir($row);
        $listing = $dir->listing();
        $base = "/lab/judging/points/{$id}/file?f=";

        $defect = $row->defect_site_id === null ? null : DB::table('judging_defect_sites')->find($row->defect_site_id);
        $checklist = (new ChecklistStore)->current((string) $row->brief_slug);

        $passes = DB::table('judging_passes')->where('point_id', $id)->orderBy('id')->get()->map(static function (object $p): array {
            $result = DB::table('judging_results')->where('pass_id', $p->id)->first();

            return [
                'id' => (int) $p->id, 'purpose' => $p->purpose, 'calibration_id' => $p->calibration_id === null ? null : (int) $p->calibration_id,
                'target_round' => (int) $p->target_round, 'gateway' => $p->gateway, 'state' => $p->state, 'judges' => json_decode((string) $p->judges, true),
                'variants' => json_decode((string) $p->variants, true), 'repeats' => (int) $p->repeats, 'error' => $p->error,
                'approval_question' => $p->approval_question, 'created_at' => $p->created_at, 'finished_at' => $p->finished_at,
                'result' => $result === null ? null : ['q' => $result->q === null ? null : (float) $result->q, 'verdict' => $result->verdict,
                    'gates_pass' => (bool) $result->gates_pass, 'criteria' => json_decode((string) $result->criteria, true)],
                'scores' => DB::table('judging_scores')->where('pass_id', $p->id)->orderBy('id')->get()->map(static fn (object $s): array => [
                    'id' => (int) $s->id, 'unit' => $s->unit, 'criterion' => $s->criterion_id, 'judge' => $s->judge_id, 'model' => $s->judge_model_id,
                    'variant' => $s->rubric_variant, 'rubric_version' => (int) $s->rubric_version, 'repeat' => (int) $s->repeat_index,
                    'score' => $s->score === null ? null : (float) $s->score, 'cost_usd' => $s->cost_usd === null ? null : (float) $s->cost_usd,
                    'error' => $s->error === null ? null : mb_substr((string) $s->error, 0, 200),
                ])->all(),
            ];
        })->all();

        return [
            'point' => [
                'id' => $id, 'kind' => $row->subject_kind, 'brief' => $row->brief_slug, 'lane_id' => $point['lane_id'], 'round' => $point['round'],
                'builder_model' => $row->builder_model, 'created_at' => $row->created_at, 'site_digest' => $row->site_digest,
                'gates' => $point['gates'], 'items' => $point['items'], 'summary' => $point['summary'], 'done' => GateEvaluator::allPass($point['gates']),
                'dir_exists' => $dir->exists(),
            ],
            'defect' => $defect === null ? null : ['id' => (int) $defect->id, 'defect_id' => $defect->defect_id, 'severity' => $defect->severity,
                'target_kind' => $defect->target_kind, 'target_id' => $defect->target_id, 'change' => json_decode((string) $defect->change, true),
                'reason' => $defect->reason, 'created_by' => $defect->created_by],
            'checklist' => $checklist,
            'calibrations' => DB::table('judging_calibrations')->get(['id', 'point_ids', 'arm'])
                ->filter(static fn (object $c): bool => in_array($id, array_map('intval', (array) json_decode((string) $c->point_ids, true)), true))
                ->map(static fn (object $c): array => ['id' => (int) $c->id, 'arm' => $c->arm])->values()->all(),
            'captures' => array_values(array_map(static fn (array $f): array => $f + ['url' => $base.rawurlencode($f['path'])],
                array_filter($listing['files'], static fn (array $f): bool => in_array($f['type'], ['capture', 'inspector-screenshot'], true)))),
            'files' => array_map(static fn (array $f): array => $f + ['url' => $base.rawurlencode($f['path'])], $listing['files']),
            'unclassified' => $listing['unclassified'],
            'scratch' => $listing['scratch'],
            'passes' => $passes,
        ];
    }

    /**
     * One score's transcript: what was asked and what came back. The prompt is
     * not stored, only its hash, so it is RE-RENDERED from the stored inputs and
     * the hash is compared. A mismatch is shown as a mismatch -- the rendered
     * text is then today's prompt, not necessarily the one that was sent.
     *
     * @return array<string,mixed>
     */
    public function score(int $id): array
    {
        $s = DB::table('judging_scores')->find($id) ?? throw new RuntimeException("No score {$id}.");

        return [
            'id' => (int) $s->id, 'pass_id' => (int) $s->pass_id, 'point_id' => (int) $s->point_id, 'target_round' => (int) $s->target_round,
            'unit' => $s->unit, 'criterion' => $s->criterion_id, 'rubric' => "{$s->rubric_id} v{$s->rubric_version} ({$s->rubric_variant})",
            'judge' => $s->judge_id, 'model' => $s->judge_model_id, 'model_returned' => $s->judge_model_returned ?? null, 'provider' => $s->judge_provider,
            'family' => $s->judge_family, 'template' => $s->prompt_template_id, 'prompt_hash' => $s->prompt_hash, 'repeat' => (int) $s->repeat_index,
            'score' => $s->score === null ? null : (float) $s->score, 'rationale' => $s->rationale,
            'evidence' => json_decode((string) $s->evidence_refs, true), 'items' => json_decode((string) $s->item_verdicts, true),
            'raw_answer' => isset($s->raw_answer) ? json_decode((string) $s->raw_answer, true) : null, 'error' => $s->error,
            'input_tokens' => $s->input_tokens, 'output_tokens' => $s->output_tokens, 'cache_read_tokens' => $s->cache_read_tokens ?? null,
            'cache_write_tokens' => $s->cache_write_tokens ?? null, 'cost_usd' => $s->cost_usd === null ? null : (float) $s->cost_usd,
            'latency_ms' => $s->latency_ms, 'temperature' => $s->temperature, 'max_tokens' => $s->max_tokens, 'harness_version' => $s->harness_version,
            'input_artifact_hashes' => json_decode((string) $s->input_artifact_hashes, true),
            'started_at' => $s->started_at, 'finished_at' => $s->finished_at,
            'prompt' => $this->rerender($s),
        ];
    }

    /** @return array{system:?string, prompt:?string, images:list<string>, hash:?string, matches:bool, problem:?string} */
    private function rerender(object $s): array
    {
        $previous = config('judging.prompt_template');
        try {
            $point = (new ScoringPoints)->get((int) $s->point_id);
            $rubric = (new RubricCatalog)->get((string) $s->rubric_id, (string) $s->rubric_variant, (int) $s->rubric_version);
            $checklist = $this->checklist($point, (int) $s->target_round, (string) $s->checklist_digest);
            config(['judging.prompt_template' => (string) $s->prompt_template_id]);
            $points = new ScoringPoints;
            $call = JudgePrompt::render(JudgeSpec::find((string) $s->judge_id), $rubric, (string) $s->criterion_id, (string) $s->unit, $checklist,
                $points->pack($point), $points->inspection($point), (int) $s->repeat_index);

            return ['system' => $call->system, 'prompt' => $call->prompt, 'images' => $call->images, 'hash' => $call->promptHash,
                'matches' => hash_equals((string) $s->prompt_hash, $call->promptHash),
                'problem' => hash_equals((string) $s->prompt_hash, $call->promptHash) ? null : 'The prompt rendered today does not hash to the one recorded: an input changed since (rubric, checklist, judge config or artifacts). The text below is today\'s render, not necessarily what was sent.'];
        } catch (Throwable $e) {
            return ['system' => null, 'prompt' => null, 'images' => [], 'hash' => null, 'matches' => false, 'problem' => 'Cannot re-render the prompt: '.$e->getMessage()];
        } finally {
            config(['judging.prompt_template' => $previous]);
        }
    }

    /**
     * The target checklist a score was judged against, without freezing
     * anything: the frozen brief checklist by digest, plus the round's change
     * requests.
     *
     * @return array{digest:string, items:list<array<string,mixed>>}
     */
    private function checklist(array $point, int $round, string $digest): array
    {
        $byDigest = (new ChecklistStore)->byDigest($digest);
        if ($byDigest !== null) {
            return ['digest' => $byDigest['digest'], 'items' => $byDigest['items']];
        }
        $brief = (new ChecklistStore)->current((string) $point['brief']) ?? throw new RuntimeException('no frozen checklist for '.$point['brief']);
        $items = $brief['items'];
        $requests = new ChangeRequests;
        for ($r = 1; $r <= $round && $point['lane_id'] !== null; $r++) {
            $items = [...$items, ...(($requests->get((int) $point['lane_id'], $r) ?? throw new RuntimeException("round {$r} has no change request"))['items'])];
        }

        return ['digest' => ChecklistStore::digest($items), 'items' => $items];
    }

    /** Rubric versions, checklists and seeded-defect sites. @return array<string,mixed> */
    public function catalog(): array
    {
        return [
            'rubrics' => DB::table('judging_rubric_versions')->orderBy('rubric_id')->orderBy('version')->orderBy('variant')->get()->map(static fn (object $r): array => [
                'id' => (int) $r->id, 'rubric_id' => $r->rubric_id, 'version' => (int) $r->version, 'variant' => $r->variant, 'digest' => $r->digest,
                'definition' => json_decode((string) $r->definition, true), 'created_at' => $r->created_at,
            ])->all(),
            'checklists' => DB::table('judging_checklists')->orderBy('brief_slug')->orderBy('version')->get()->map(static fn (object $c): array => [
                'id' => (int) $c->id, 'brief' => $c->brief_slug, 'version' => (int) $c->version, 'digest' => $c->digest, 'derivation' => $c->derivation,
                'items' => json_decode((string) $c->items, true), 'reviewed_by' => $c->reviewed_by, 'reviewed_at' => $c->reviewed_at, 'created_at' => $c->created_at,
            ])->all(),
            'defects' => DB::table('judging_defect_sites')->orderBy('brief_slug')->orderBy('id')->get()->map(static fn (object $d): array => [
                'id' => (int) $d->id, 'brief' => $d->brief_slug, 'defect_id' => $d->defect_id, 'severity' => $d->severity, 'target_kind' => $d->target_kind,
                'target_id' => $d->target_id, 'change' => json_decode((string) $d->change, true), 'reason' => $d->reason, 'created_by' => $d->created_by,
                'created_at' => $d->created_at,
                'point_ids' => DB::table('judging_points')->where('defect_site_id', $d->id)->orderBy('id')->pluck('id')->map(fn ($i): int => (int) $i)->all(),
            ])->all(),
        ];
    }
}
