<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Support\Facades\DB;
use Prism\Harness\Modes\ModeRegistry;

/**
 * Charlotte's quality target: a builder page is professional when it scores at
 * least what the hand-built premium reference scores, on average, under the same
 * judge (owner ruling q_940013cf, 2026-11-15).
 *
 * Why not the fixed 85 / 80 / 80 bar ({@see SiteVerdict::BAR}): the premium
 * reference itself, built to be premium, averaged about 83 and cleared that bar
 * in only 3 of its 11 judgments, so the bar measured the judge's ceiling rather
 * than Charlotte. The fixed bar still exists, as the anchor-scale reading every
 * stored verdict records (`site.professional`); this class decides the lane.
 *
 * The target is COMPUTED, never typed in: the mean overall score and the mean
 * visual_design score of every stored, judged premium-v3 reference lane that
 *
 * - rendered the reference document as it is in code today (a changed document
 *   is a different reference, so its old scores stop counting), and
 * - was judged by the same judge: the same review model AND the same reviewer
 *   prompt and schema. A report records the prompt's fingerprint from
 *   2026-11-15 on; an older report has none and counts only while the current
 *   fingerprint is still {@see LEGACY_JUDGE_FINGERPRINT}: the site_reviewer
 *   prompt and review schema as last changed in be7a963 (2026-10-24), before
 *   the first premium-v3 lane (run 138, 2026-10-27), and unchanged since
 *   (`git log -L` on both, checked 2026-11-15). Edit the prompt or schema and
 *   the average starts again from the next judged reference.
 *
 * No stored score means no target, and no target means the page is not judged
 * against it: never a pass, never a fail.
 */
final class ReferenceTarget
{
    public const REFERENCE = 'premium-v3';

    public const RULING = 'owner ruling q_940013cf, 2026-11-15: professional = at least the premium reference\'s running average by the same judge';

    /** sha256 of the site_reviewer system prompt and review schema in force from 2026-10-24 (be7a963). Not a score. */
    public const LEGACY_JUDGE_FINGERPRINT = 'a8420acc513f18abbf67d295e2ae61d51b612dfccf947e2930e8877499d1e12e';

    /** The reviewer prompt and schema the site judge runs with now. */
    public static function judgeFingerprint(): string
    {
        $reviewer = app(ModeRegistry::class)->resolve('site_reviewer');

        return hash('sha256', json_encode(['prompt' => $reviewer->systemPrompt, 'schema' => SiteReview::schema()->toArray()], JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{measured: bool, overall: ?float, visual: ?float, samples: int, source: list<array{run: int, lane: int, score: float, visual: int}>,
     *               excluded: array<string,int>, reference: string, review_model: string, judge_fingerprint: string, label: string, why_unmeasured: ?string, ruling: string}
     */
    public static function measure(string $reviewModel): array
    {
        $fingerprint = self::judgeFingerprint();
        $document = self::digest(ImageReferencePagesV3::document(self::REFERENCE));
        $excluded = ['not_judged' => 0, 'other_judge' => 0, 'other_document' => 0];
        $source = [];
        $gated = [];
        $lanes = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_runs.lab', 'sites')->where('lab_lanes.reference', self::REFERENCE)->whereNotNull('lab_lanes.report')
            ->orderBy('lab_lanes.id')->get(['lab_lanes.id', 'lab_lanes.run_id', 'lab_lanes.report']);
        foreach ($lanes as $lane) {
            $site = self::site(json_decode((string) $lane->report, true));
            if ($site === null || ($site['judged'] ?? null) !== true || ! is_numeric($site['score'] ?? null)
                || ! is_numeric($site['dimensions']['visual_design'] ?? null)) {
                $excluded['not_judged']++;

                continue;
            }
            $recorded = $site['review_prompt_sha256'] ?? null;
            $sameJudge = ($site['review_model'] ?? null) === $reviewModel
                && (is_string($recorded) ? hash_equals($recorded, $fingerprint) : $fingerprint === self::LEGACY_JUDGE_FINGERPRINT);
            if (! $sameJudge) {
                $excluded['other_judge']++;

                continue;
            }
            $page = DB::table('site_pages')->where('lane_id', $lane->id)->first(['document_json', 'finished_document_json']);
            $doc = $page === null ? null : json_decode((string) ($page->finished_document_json ?? $page->document_json), true);
            if (! is_array($doc) || ! hash_equals($document, self::digest($doc))) {
                $excluded['other_document']++;

                continue;
            }
            if (($site['gates_hit'] ?? []) !== []) {
                $gated[] = (int) $lane->id;

                continue;
            }
            $source[] = ['run' => (int) $lane->run_id, 'lane' => (int) $lane->id, 'score' => (float) $site['score'], 'visual' => (int) $site['dimensions']['visual_design']];
        }

        $why = match (true) {
            $gated !== [] => 'The premium reference hit a gate (lane '.implode(', ', $gated).'), so it cannot set a target.',
            $source === [] => 'No stored judgment of the current premium reference by '.$reviewModel.' under this reviewer prompt. Judge a premium-v3 reference lane to set the target.',
            default => null,
        };
        $overall = $why === null ? round(array_sum(array_column($source, 'score')) / count($source), 1) : null;
        $visual = $why === null ? round(array_sum(array_column($source, 'visual')) / count($source), 1) : null;

        return [
            'measured' => $why === null, 'overall' => $overall, 'visual' => $visual, 'samples' => $why === null ? count($source) : 0,
            'source' => $why === null ? $source : [], 'excluded' => $excluded, 'reference' => self::REFERENCE,
            'review_model' => $reviewModel, 'judge_fingerprint' => $fingerprint,
            'label' => $why === null
                ? sprintf('target: matches the premium reference (%s / %s)', number_format($overall, 1), self::number($visual))
                : 'target: not measured yet',
            'why_unmeasured' => $why, 'ruling' => self::RULING,
        ];
    }

    /** @var array<string, array> measured targets by judge and reference-lane state, so a run page does not re-read every reference per lane */
    private static array $memo = [];

    /** {@see measure()}, re-read whenever a premium reference lane or the judge changes. */
    public static function current(string $reviewModel): array
    {
        $state = DB::table('lab_lanes')->where('reference', self::REFERENCE)->selectRaw('count(*) as n, max(updated_at) as at')->first();
        $key = implode('|', [$reviewModel, self::judgeFingerprint(), self::digest(ImageReferencePagesV3::document(self::REFERENCE)),
            $state->n ?? 0, $state->at ?? '', DB::table('lab_lanes')->where('reference', self::REFERENCE)->max('id') ?? 0]);
        if (count(self::$memo) > 16) {
            self::$memo = [];
        }

        return self::$memo[$key] ??= self::measure($reviewModel);
    }

    /** True / false against a measured target; null when the page was not judged or there is no target. */
    public static function meets(SiteVerdict $review, array $target): ?bool
    {
        $score = $review->score();
        if ($score === null || ($target['measured'] ?? false) !== true || ! is_numeric($target['overall'] ?? null) || ! is_numeric($target['visual'] ?? null)) {
            return null;
        }
        if ($review->gatesHit !== []) {
            return false;
        }

        return $score >= (float) $target['overall'] && ($review->dimensions['visual_design'] ?? 0) >= (float) $target['visual'];
    }

    /** The target for one stored lane's report, read now (pages judged before the ruling included). */
    public static function forStoredSite(array $site, ?array $target = null): ?array
    {
        if (($site['judged'] ?? null) !== true || ! is_numeric($site['score'] ?? null) || ! is_array($site['dimensions'] ?? null)) {
            return null;
        }
        $target ??= self::current((string) ($site['review_model'] ?? ''));
        $review = SiteVerdict::judged($site['dimensions'], is_array($site['gates_hit'] ?? null) ? $site['gates_hit'] : [], [], '');

        return [...$target, 'meets' => self::meets($review, $target)];
    }

    /** A report's site block: an array, or the JSON string some older reports stored. */
    public static function site(mixed $report): ?array
    {
        $site = is_array($report) ? ($report['site'] ?? null) : null;
        if (is_string($site)) {
            $site = json_decode($site, true);
        }

        return is_array($site) ? $site : null;
    }

    private static function digest(array $doc): string
    {
        return hash('sha256', json_encode(self::canonical($doc), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }

    private static function number(float $value): string
    {
        return floor($value) === $value ? (string) (int) $value : number_format($value, 1);
    }
}
