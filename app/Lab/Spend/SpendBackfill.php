<?php

declare(strict_types=1);

namespace App\Lab\Spend;

use App\Lab\Docs\TokenCost;
use Illuminate\Support\Facades\DB;

/**
 * Recovers into the spend tracker what the lab spent before it booked everything.
 *
 * Two jobs, both idempotent:
 *
 *  1. ATTRIBUTE rows booked before the tracker had columns for it: the lab,
 *     kind, test, run, lane, provider and approval, read from the session and
 *     subject each row already names (SpendAttribution).
 *  2. RECOVER document runs, which never booked: a documents lane's report
 *     keeps the build's usage and cost and the rubric review's usage and cost,
 *     so those become ledger rows (`source = backfill`, keyed so a second run
 *     adds nothing). The rubric's reviewer model was not recorded; it is named
 *     only when exactly one priced model reproduces the recorded cost from the
 *     recorded usage, and is otherwise `unrecorded`.
 *
 * What cannot be recovered is COUNTED and reported, never guessed: the semantic
 * review of every documents lane (its usage was held in memory and never
 * stored), documents builds whose lane kept no rubric, and flow and site model
 * lanes that left no cost anywhere.
 */
final class SpendBackfill
{
    public const REPORT = 'app/spend-backfill.json';

    /** @return array<string, mixed> */
    public function run(bool $dryRun = false): array
    {
        $report = ['ran_at' => now()->toIso8601String(), 'dry_run' => $dryRun, 'attributed' => 0,
            'documents' => ['model_lanes' => 0, 'builds_recovered' => 0, 'rubric_reviews_recovered' => 0, 'already_backfilled' => 0, 'booked_live' => 0,
                'builds_unrecoverable' => 0, 'semantic_reviews_unrecoverable' => 0, 'reviewer_model_inferred' => 0, 'reviewer_model_unrecorded' => 0, 'recovered_usd' => 0.0],
            'unbooked_model_lanes' => ['flow' => 0, 'sites' => 0]];

        // 1. Attribution for rows booked before the columns existed.
        DB::table('spend_ledger')->whereNull('kind')->orderBy('id')->chunkById(500, function ($rows) use (&$report, $dryRun): void {
            foreach ($rows as $r) {
                $a = SpendAttribution::derive((string) $r->session, $r->subject, (string) $r->purpose, (string) $r->model);
                if (! $dryRun) {
                    DB::table('spend_ledger')->where('id', $r->id)->update($a);
                }
                $report['attributed']++;
            }
        });

        // 2. Documents lanes.
        $booked = DB::table('spend_ledger')->where('subject', 'like', 'lane-%')->distinct()->pluck('subject')->flip();
        $lanes = DB::table('lab_lanes as l')->join('lab_runs as r', 'r.id', '=', 'l.run_id')->where('l.builder', 'model')
            ->orderBy('l.id')->get(['l.id', 'l.run_id', 'l.model', 'l.report', 'l.semantic_outcome', 'l.started_at', 'l.finished_at', 'l.created_at', 'r.lab']);
        foreach ($lanes as $lane) {
            if ($lane->lab !== 'documents') {
                if (! isset($booked['lane-'.$lane->id]) && isset($report['unbooked_model_lanes'][$lane->lab])) {
                    $report['unbooked_model_lanes'][$lane->lab]++;
                }

                continue;
            }
            $report['documents']['model_lanes']++;
            $session = 'documents-run:'.$lane->run_id;
            $subject = 'lane-'.$lane->id;
            if (DB::table('spend_ledger')->where('session', $session)->where('subject', $subject)->where('source', 'live')->exists()) {
                $report['documents']['booked_live']++;

                continue;
            }
            $rep = (array) json_decode((string) $lane->report, true);
            $rubric = is_array($rep['rubric'] ?? null) ? $rep['rubric'] : null;
            $at = $lane->finished_at ?? $lane->started_at ?? $lane->created_at;
            $semanticReached = $lane->semantic_outcome !== null && ($rep['artifact'] ?? null) !== null;
            if ($semanticReached) {
                $report['documents']['semantic_reviews_unrecoverable']++;
            }

            $buildUsage = is_array($rubric['build_usage'] ?? null) ? $rubric['build_usage'] : null;
            $buildModel = (string) ($rubric['build_model'] ?? $lane->model ?? '');
            if ($rubric === null || ($buildUsage === null && ! is_numeric($rubric['build_cost'] ?? null)) || $buildModel === '') {
                $report['documents']['builds_unrecoverable']++;

                continue;
            }
            $buildCost = $buildUsage !== null ? TokenCost::of($buildModel, $buildUsage) : (float) $rubric['build_cost'];
            $wrote = $this->insert("doc-lane:{$lane->id}:build", $session, $subject, 'doc_build', $buildModel, $buildUsage ?? [], $buildCost, $at, $dryRun,
                ['backfill' => 'documents lane report: rubric.build_usage', 'recorded_build_cost' => $rubric['build_cost'] ?? null]);
            $wrote === null ? $report['documents']['already_backfilled']++ : $report['documents']['builds_recovered']++;
            $report['documents']['recovered_usd'] += (float) ($wrote ?? 0);

            if (is_numeric($rubric['review_cost'] ?? null) && is_array($rubric['reviewer_usage'] ?? null)) {
                $model = self::inferModel($rubric['reviewer_usage'], (float) $rubric['review_cost']);
                $model === null ? $report['documents']['reviewer_model_unrecorded']++ : $report['documents']['reviewer_model_inferred']++;
                $wrote = $this->insert("doc-lane:{$lane->id}:rubric", $session, $subject, 'doc_rubric', $model ?? 'unrecorded', $rubric['reviewer_usage'],
                    round((float) $rubric['review_cost'], 6), $at, $dryRun,
                    ['backfill' => 'documents lane report: rubric.reviewer_usage and review_cost', 'reviewer_model' => $model === null ? 'not recorded; no single priced model reproduces the cost' : 'inferred: the only priced model whose price reproduces the recorded cost']);
                if ($wrote !== null) {
                    $report['documents']['rubric_reviews_recovered']++;
                    $report['documents']['recovered_usd'] += $wrote;
                }
            }
        }
        $report['documents']['recovered_usd'] = round($report['documents']['recovered_usd'], 6);

        if (! $dryRun) {
            @mkdir(dirname(storage_path(self::REPORT)), 0775, true);
            file_put_contents(storage_path(self::REPORT), json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            (new SpendAlerts)->evaluate();
        }

        return $report;
    }

    /** @return ?array<string, mixed> the last report written */
    public static function last(): ?array
    {
        $path = storage_path(self::REPORT);

        return is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
    }

    /** The one priced model whose prices reproduce `cost` from `usage`, if exactly one does. */
    public static function inferModel(array $usage, float $cost): ?string
    {
        $hits = [];
        foreach (array_keys((array) config('lab.prices.models')) as $model) {
            $priced = TokenCost::of((string) $model, $usage);
            if ($priced !== null && abs($priced - $cost) < 0.0000015) {
                $hits[] = (string) $model;
            }
        }

        return count($hits) === 1 ? $hits[0] : null;
    }

    /** @return ?float the cost inserted, or null when this key was already backfilled */
    private function insert(string $key, string $session, string $subject, string $purpose, string $model, array $usage, ?float $cost, mixed $at, bool $dryRun, array $note): ?float
    {
        if (DB::table('spend_ledger')->where('backfill_key', $key)->exists()) {
            return null;
        }
        if (! $dryRun) {
            DB::table('spend_ledger')->insert([
                'session' => $session, 'purpose' => $purpose, 'model' => $model, 'subject' => $subject,
                'usage' => json_encode([...$usage, ...$note], JSON_THROW_ON_ERROR), 'cost_usd' => $cost,
                'created_at' => $at ?? now(), ...SpendAttribution::derive($session, $subject, $purpose, $model),
                'source' => 'backfill', 'backfill_key' => $key,
            ]);
        }

        return (float) ($cost ?? 0);
    }
}
