<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use App\Lab\Docs\SpendLedger;
use App\Lab\Lanes\LaneCatalog;
use App\Lab\RunLog;
use App\Lab\Sites\Charlotte\SiteCharlotteBrief;
use App\Lab\Sites\Charlotte\SiteCharlotteBuilder;
use App\Lab\Sites\Charlotte\SiteCritiqueBaseline;
use App\Lab\Sites\Fonts\SiteCaptureFonts;
use App\Lab\Sites\Fonts\SiteFontBindings;
use App\Lab\Tests\LabTest;
use App\Lab\Verdict;
use Charlotte\Checks\Checks;
use Charlotte\Policy\LinkPolicy;
use Closure;
use FancyCms\Document\PageDoc;
use FancyCms\Exceptions\FontResolutionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Prism\Browser\Exceptions\BrowserRefused;
use RuntimeException;
use UnexpectedValueException;

/** One normal lane: build/freeze, check, capture, then judge those exact images. */
final readonly class SiteLabRunner
{
    public function __construct(private SiteSessions $sessions, private SitePageCapture $capture, private SiteModelGateway $models, private SiteGuideSource $guides) {}

    /**
     * Whatever happens to the lane, the site it left is saved as fancy-cms
     * configuration (SiteConfigs): the finished page, or the last draft of a
     * build that never finished. Saving never fails the lane.
     */
    public function run(int $laneId, LabTest $test, ?RunLog $log = null): SiteRunReport
    {
        try {
            return $this->runLane($laneId, $test, $log);
        } finally {
            app(SiteConfigs::class)->captureQuietly($laneId);
        }
    }

    private function runLane(int $laneId, LabTest $test, ?RunLog $log = null): SiteRunReport
    {
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if (! $test->isSites() || $run === null || (int) $run->test_id !== $test->testId || $lane->runtime !== 'php') {
            throw new InvalidArgumentException('The sites runner requires its own PHP lane and approved brief.');
        }
        $scope = SiteRsiScope::forRun((int) $run->id);
        $root = $scope?->budgetSession ?? 'sites-run:'.$run->id;
        $subject = 'lane-'.$laneId;
        $buildModel = $lane->builder === 'model' ? (string) $lane->model : null;
        $reviewModel = (string) config('lab.site_reviewer_model');
        // The lane's recorded per-page override, else the configured default.
        $pageLimit = LaneCatalog::pageLimit($lane->page_limit_usd ?? null);
        $configuredLimit = $buildModel === null ? null : config('lab.budget.sites.per_page_usd.'.(explode('-', $buildModel)[1] ?? ''));
        $effectiveLimit = $pageLimit ?? (is_int($configuredLimit) || is_float($configuredLimit) ? (float) $configuredLimit : null);
        $usage = [];
        $closingRefused = null;
        $failedAfterReady = null;
        $motifReuse = null;
        $critique = null;
        $checks = [];
        $revision = null;
        $captures = [];
        $captureFailure = null;
        $stack = [];
        $structural = Verdict::unknown('There is no finished page to check.');
        $review = SiteVerdict::notJudged('There is no finished page to review.');
        $log?->append('brief', ['brief' => $test->brief]);
        $log?->append('expectation', ['structural' => $test->structural, 'semantic' => $test->semantic]);
        try {
            $reviewPolicy = (string) $run->review_policy;
            if (! in_array($reviewPolicy, ['model', 'checks'], true)
                || ($reviewPolicy === 'checks' && ($lane->builder !== 'reference' || $scope !== null))) {
                throw new SiteRefused('invalid_review_policy');
            }
            $version = $this->guides->current();
            $stack = $version->stack;
            if ($version->isCandidate()) {
                $log?->append('site.candidate', ['candidate' => $version->candidate, 'summary' => SiteGuideVersion::describe($stack)]);
            }
            $scope?->assertReady($version, $buildModel, $reviewModel);
            $budget = function (string $model, string $purpose) use ($root, $subject, $scope, $buildModel, $reviewModel, $pageLimit): SiteCallBudget {
                $budget = new SiteSpendBudget($root, $subject, $model, $purpose, pageLimitUsd: $purpose === 'site_build' ? $pageLimit : null);

                return $scope?->guard($budget, $this->guides, $buildModel, $reviewModel) ?? $budget;
            };
            if ($lane->builder === 'reference') {
                if (! in_array($test->slug, [ReferencePages::BRIEF, ReferencePages::IMAGE_BRIEF], true)) {
                    throw new SiteRefused('reference_brief_mismatch');
                }
                $images = $test->slug === ReferencePages::IMAGE_BRIEF;
                $doc = match (true) {
                    in_array($lane->reference, ImageReferencePagesV4::REFERENCES, true) => $images
                        ? ImageReferencePagesV4::document($lane->reference) : throw new SiteRefused('reference_brief_mismatch'),
                    in_array($lane->reference, ImageReferencePagesV3::REFERENCES, true) => $images
                        ? ImageReferencePagesV3::document($lane->reference) : throw new SiteRefused('reference_brief_mismatch'),
                    in_array($lane->reference, RefinedReferencePages::REFERENCES, true) => $images
                        ? RefinedReferencePages::document($lane->reference) : throw new SiteRefused('reference_brief_mismatch'),
                    default => match ($lane->reference) {
                        'premium' => ReferencePages::premium($images),
                        'plain' => ReferencePages::plain($images),
                        default => ReferencePages::specimens($images)[$lane->reference]['doc'] ?? throw new SiteRefused('reference_missing'),
                    },
                };
                $state = $this->sessions->initialize($laneId, $doc);
                $this->sessions->finish($laneId, $state['revision']);
            } else {
                $this->sessions->initialize($laneId);
                $usage = $this->models->build($laneId, $test, $buildModel, $budget($buildModel, 'site_build'), (string) ($run->guidance ?? ''), $log);
                $closingRefused = is_string($usage[SiteCharlotteBuilder::CLOSING_REFUSED] ?? null) ? $usage[SiteCharlotteBuilder::CLOSING_REFUSED] : null;
                $failedAfterReady = is_string($usage[SiteCharlotteBuilder::FAILED_AFTER_READY] ?? null) ? $usage[SiteCharlotteBuilder::FAILED_AFTER_READY] : null;
                unset($usage[SiteCharlotteBuilder::CLOSING_REFUSED], $usage[SiteCharlotteBuilder::FAILED_AFTER_READY]);
            }
            $snapshot = $this->sessions->reviewSnapshot($laneId);
            $revision = $snapshot['revision'];
            $charlotteSession = DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id');
            $motifReuse = MotifReuse::measure($snapshot['doc'], $charlotteSession === null ? null : (string) $charlotteSession);
            $critique = self::critique($charlotteSession === null ? null : (string) $charlotteSession);
            if ($critique !== null && $failedAfterReady !== null && ($critique['revision_ran'] ?? false) === true) {
                // The revision's turn failed: the page judged is the one the critic saw.
                $critique['revision_failed'] = $failedAfterReady;
            }
            if ($critique !== null) {
                $log?->append('site.critique', $critique);
            }
            PageDoc::assert($snapshot['doc'], SiteSessions::nodeTypes());
            $checks = self::structuralChecks($snapshot['doc'], $revision, $test);
            $failures = PageChecks::failures($checks);
            $structural = $failures === []
                ? Verdict::unknown('Page checks pass; the capture must still measure overflow.')
                : Verdict::fail('The page failed structural checks.', array_column($failures, 'message'));
            try {
                $pages = $this->capture->capture($laneId);
                $set = (new SiteAssets)->forLane($laneId);
                $assetEvidence = [];
                $fontEvidence = [];
                $fonts = app(SiteFontBindings::class)->resolve($laneId, $snapshot['revision'], $snapshot['doc']);
                foreach ($pages as $page) {
                    $assetEvidence[$page->width] = SiteCaptureImages::verifiedEvidence($snapshot['doc'], $set, $page, (string) config('app.url'));
                    $fontEvidence[$page->width] = SiteCaptureFonts::evidence($fonts, $page);
                }
                $evidence = new SiteReviewEvidence($snapshot['doc'], $pages, $set->catalogue());
            } catch (BrowserRefused $error) {
                $captureFailure = SiteCaptureImages::failure($error);
                $review = SiteVerdict::notJudged('Capture refused: '.$error->code().'.');
                $evidence = null;
            } catch (InvalidArgumentException) {
                $review = SiteVerdict::notJudged('Capture refused: capture_incomplete.');
                $evidence = null;
            }
            if ($evidence !== null) {
                $measured = $evidence->measured();
                if ($measured[375]['scrollWidth'] > 375) {
                    $checks[] = ['code' => 'mobile_overflow', 'severity' => 'error', 'message' => 'The page scrolls horizontally at 375 px.'];
                }
                $failures = PageChecks::failures($checks);
                $structural = $failures === []
                    ? Verdict::pass('Page checks and measured mobile width pass.')
                    : Verdict::fail('The page failed structural checks.', array_column($failures, 'message'));
                $captures = $this->storeCaptures($laneId, $evidence, $assetEvidence, $fontEvidence);
                $log?->append('structural', ['outcome' => $structural->outcome->value, 'reasoning' => $structural->reasoning, 'evidence' => $structural->evidence]);
                $log?->append('site.captured', ['widths' => array_column($captures, 'width'), 'measured' => $measured]);
                try {
                    $review = $reviewPolicy === 'checks'
                        ? SiteVerdict::notJudged('Checks and captures only; model review was not requested.')
                        : $this->models->review($laneId, $test, $evidence, $reviewModel, $budget($reviewModel, 'site_review'));
                } catch (SiteBudgetRefused $error) {
                    $review = SiteVerdict::notJudged('Reviewer budget refused: '.$error->code().'.');
                } catch (UnexpectedValueException) {
                    $review = SiteVerdict::notJudged('The site reviewer answered outside its schema.');
                }
                $review = $review->withMeasured($measured);
                if ($critique !== null) {
                    $critique['ab'] = $this->judgeBefore($laneId, $test, $critique, $revision, $review, $reviewPolicy, $reviewModel, $budget, $root, $subject);
                }
            }
        } catch (FontResolutionException) {
            $captureFailure = ['code' => 'font_unavailable'];
            $review = SiteVerdict::notJudged('Required font unavailable.');
        } catch (SiteBudgetRefused $error) {
            $review = SiteVerdict::notJudged('Builder budget refused: '.$error->code().'.');
        } catch (SiteRefused $error) {
            $review = SiteVerdict::notJudged($error->reason === 'output_limit'
                ? 'Builder completion failed: output_limit.'
                : 'Page refused: '.$error->reason.'.');
        }
        // A critique whose finished page was never reviewed has no A/B pair; say why.
        if ($critique !== null && ! array_key_exists('ab', $critique)) {
            app(SiteCritiqueBaseline::class)->take($laneId);
            $critique['ab'] = ($critique['revision_ran'] ?? false) === true ? self::abUnjudged($critique, 'after_not_judged') : null;
        }
        if ($critique !== null) {
            $log?->append('site.critique_ab', ['arm' => $critique['arm'], 'ab' => $critique['ab']]);
        }
        $cost = static fn (string $purpose): float => round((float) DB::table('spend_ledger')->where('session', $root)->where('subject', $subject)->where('purpose', $purpose)->sum('cost_usd'), 6);
        $sessionLimit = config('lab.budget.sites.session_usd');
        $costs = [
            'build_cost' => $cost('site_build'), 'critic_cost' => $cost('site_critic'), 'review_cost' => $cost('site_review'),
            'critique' => $critique,
            'session_cost' => (new SpendLedger)->total($root),
            'session_limit' => (is_int($sessionLimit) || is_float($sessionLimit)) && is_finite((float) $sessionLimit) && $sessionLimit > 0 ? (float) $sessionLimit : null,
            'pending_cost' => (int) DB::table('site_budget_calls')->where('session', $root)->whereNull('actual_micros')->sum('reserved_micros') / 1_000_000,
            'budget_session' => $root, 'build_closing_refused' => $closingRefused, 'build_failed_after_ready' => $failedAfterReady,
            'page_limit' => $effectiveLimit, 'page_limit_overridden' => $pageLimit !== null,
            'motif_reuse' => $motifReuse, 'build_model' => $buildModel, 'review_model' => $reviewModel, 'build_usage' => $usage,
            'capture_failure' => $captureFailure,
            'review_policy' => (string) $run->review_policy,
        ];
        // A builder page is held to the premium reference by the same judge (owner
        // ruling q_940013cf); a hand-built control keeps the fixed anchor bar.
        $target = $buildModel === null ? null : ReferenceTarget::measure($reviewModel);
        $report = new SiteRunReport($test, $structural, $review, $checks, $revision, $captures, $costs, $stack, $target);
        $summary = $report->toArray();
        $log?->append('structural', $summary['structural']);
        $log?->append('semantic', $summary['semantic']);
        $log?->append('rubric', [...$summary['site'], 'gates' => $review->gatesHit]);
        $log?->append('verdict', ['structural' => $summary['structural'], 'semantic' => $summary['semantic']]);

        return $report;
    }

    /**
     * The structural instrument for every sites lane: Charlotte's checks on the
     * finished document. Only `error` defects fail the verdict (PageChecks::failures).
     *
     * Charlotte's staged design gates (Checks::STAGED_GATES: bare_list,
     * grid_orphan, hero_thin, tap_target) are WARNINGS while its own
     * `charlotte.finish.staged_gates` is on (the default), exactly as its
     * Workspace reports them. Checks::run defaults that flag to false, so
     * without passing it the lab turned a warning Charlotte does not block on
     * into a structural fail: run 573 refused invented-fact-v3 on bare_list.
     *
     * @return list<array<string,mixed>>
     */
    public static function structuralChecks(array $doc, string $revision, LabTest $test): array
    {
        return Checks::run($doc, $revision, SiteCharlotteBrief::from($test),
            new LinkPolicy(SiteCharlotteBrief::origins($test)),
            stagedGates: (bool) config('charlotte.finish.staged_gates', true))['defects'];
    }

    /**
     * Charlotte's design critique on this lane, from its event log (Charlotte
     * 0.4.0's `critique.result` / `critique.revised`): the critic's verdict,
     * its located items and what it dropped, what it saw, its cost and cost
     * cap, the A/B arm the revision ran in, and the revisions before and after
     * it. The critic gives no scores: the lab's reviewer judges both pages
     * (`ab`, added by {@see judgeBefore()}). Null when the loop did not run (no
     * Charlotte session, or the loop off).
     */
    private static function critique(?string $sessionId): ?array
    {
        if ($sessionId === null) {
            return null;
        }
        $read = static fn (string $type): ?array => json_decode((string) (DB::table('charlotte_events')->where('session_id', $sessionId)
            ->where('type', $type)->orderByDesc('seq')->value('data_json') ?? 'null'), true);
        $result = $read('critique.result');
        if (! is_array($result)) {
            return null;
        }
        $revised = $read('critique.revised');
        $shot = $result['revisionIncludesScreenshot'] ?? null;

        return [
            'outcome' => $result['outcome'] ?? null, 'verdict' => $result['verdict'] ?? null,
            'items' => count((array) ($result['items'] ?? [])), 'dropped' => $result['dropped'] ?? 0,
            'dropped_reasons' => is_array($result['droppedReasons'] ?? null) ? $result['droppedReasons'] : null,
            'model' => $result['model'] ?? null, 'cost_usd' => $result['costUsd'] ?? null, 'cost_cap' => $result['costCap'] ?? null,
            'captures' => count((array) ($result['captures'] ?? [])), 'captures_omitted' => (int) ($result['capturesOmitted'] ?? 0),
            'render_problem' => $result['renderProblem'] ?? null,
            'revision' => $result['revision'] ?? null, 'revision_ran' => ($result['revision'] ?? null) === 'running',
            'revised_ready' => is_array($revised) ? (bool) ($revised['ready'] ?? false) : null,
            'revision_includes_screenshot' => is_bool($shot) ? $shot : null,
            'arm' => $shot === true ? 'screenshot' : ($shot === false ? 'text_only' : null),
            'revision_images' => array_values(array_filter((array) ($result['revisionImages'] ?? []), 'is_string')),
            'before' => is_array($revised) ? ($revised['before'] ?? null) : null,
            'after' => is_array($revised) ? ($revised['after'] ?? null) : null,
            'changed' => is_array($revised) ? (bool) ($revised['changed'] ?? false) : null,
            'critiques' => DB::table('charlotte_events')->where('session_id', $sessionId)->where('type', 'critique.result')->count(),
        ];
    }

    /**
     * The A/B pair for a revised lane: the page the critic saw (judged from the
     * renderer's own full-page captures, {@see SiteCritiqueBaseline}) against
     * the finished, revised page (the lane's own review), by the same reviewer
     * model and under the same budget. `worse` is the revised page scoring
     * below the page before it. Null when no revision ran; otherwise
     * `judged: false` with a `reason` whenever one side has no score.
     *
     * The before review is a second paid reviewer call per revised lane, booked
     * as `site_review` in the run's ledger and reported as `before_review_cost`.
     */
    private function judgeBefore(int $laneId, LabTest $test, array $critique, string $revision, SiteVerdict $after, string $policy,
        string $reviewModel, Closure $budget, string $root, string $subject): ?array
    {
        $baseline = app(SiteCritiqueBaseline::class)->take($laneId);
        if (($critique['revision_ran'] ?? false) !== true) {
            return null;
        }
        $ab = self::abUnjudged($critique, null);
        if ($policy !== 'model') {
            return self::abUnjudged($critique, 'model_review_off');
        }
        if (is_string($critique['revision_failed'] ?? null)) {
            // No revised page exists: the lane's own review IS the before page's.
            $failed = array_replace(self::abUnjudged($critique, 'revision_failed'), ['before_revision' => $revision]);

            return $after->judged && $after->score() !== null ? array_replace($failed, ['before_score' => $after->score()]) : $failed;
        }
        if (! $after->judged || $after->score() === null) {
            return self::abUnjudged($critique, 'after_not_judged');
        }
        if ($critique['after'] === null || ! hash_equals((string) $critique['after'], $revision)) {
            return self::abUnjudged($critique, 'after_not_finished');
        }
        $ab['after_score'] = $after->score();
        if ($critique['before'] === $critique['after']) {
            // The revision changed nothing: one page, one review.
            return array_replace($ab, ['judged' => true, 'before_score' => $ab['after_score'], 'delta' => 0.0, 'worse' => false]);
        }
        if ($baseline === null || $baseline['revision'] !== $critique['before']) {
            return array_replace($ab, ['reason' => 'before_capture_missing']);
        }
        $spent = static fn (): float => (float) DB::table('spend_ledger')->where('session', $root)->where('subject', $subject)
            ->where('purpose', 'site_review')->sum('cost_usd');
        $start = $spent();
        try {
            $evidence = new SiteReviewEvidence($baseline['doc'], $baseline['pages'], (new SiteAssets)->forLane($laneId)->catalogue());
            $before = $this->models->review($laneId, $test, $evidence, $reviewModel, $budget($reviewModel, 'site_review'));
        } catch (InvalidArgumentException) {
            return array_replace($ab, ['reason' => 'before_capture_incomplete']);
        } catch (SiteBudgetRefused $error) {
            return array_replace($ab, ['reason' => 'before_budget_refused:'.$error->code(), 'before_review_cost' => round($spent() - $start, 6)]);
        } catch (UnexpectedValueException) {
            return array_replace($ab, ['reason' => 'before_invalid_review', 'before_review_cost' => round($spent() - $start, 6)]);
        }
        $ab['before_review_cost'] = round($spent() - $start, 6);
        if (! $before->judged || $before->score() === null) {
            return array_replace($ab, ['reason' => 'before_not_judged']);
        }
        $delta = round($ab['after_score'] - $before->score(), 1);

        return array_replace($ab, ['judged' => true, 'before_score' => $before->score(), 'delta' => $delta, 'worse' => $delta < 0]);
    }

    /** The A/B record's shape, unjudged, with why. */
    private static function abUnjudged(array $critique, ?string $reason): array
    {
        return ['judged' => false, 'reason' => $reason, 'before_revision' => $critique['before'] ?? null, 'after_revision' => $critique['after'] ?? null,
            'before_score' => null, 'after_score' => null, 'delta' => null, 'worse' => null, 'before_review_cost' => 0.0];
    }

    private function storeCaptures(int $laneId, SiteReviewEvidence $evidence, array $assetEvidence, array $fontEvidence): array
    {
        $out = [];
        foreach ($evidence->captures as $page) {
            if (! Storage::disk('local')->put('site-captures/lane-'.$laneId.'/'.$page->width.'.png', $page->image->rawContent())) {
                throw new RuntimeException('The site capture could not be stored.');
            }
            $out[] = [
                'width' => $page->width, 'captured_width' => $page->capturedWidth,
                'height' => $page->capturedHeight, 'bytes' => $page->bytes,
                'sha256' => hash('sha256', $page->image->rawContent()),
                'assets' => $assetEvidence[$page->width],
                ...($fontEvidence[$page->width] === [] ? [] : ['fonts' => $fontEvidence[$page->width]]),
                'url' => route('sites.capture', ['laneId' => $laneId, 'width' => $page->width], absolute: false),
            ];
        }

        return $out;
    }
}
