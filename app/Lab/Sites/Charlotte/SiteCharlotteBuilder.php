<?php

declare(strict_types=1);

namespace App\Lab\Sites\Charlotte;

use App\Lab\Lanes\LabRuns;
use App\Lab\RunLog;
use App\Lab\Sites\SiteBudgetAccount;
use App\Lab\Sites\SiteBudgetRefused;
use App\Lab\Sites\SiteCallBudget;
use App\Lab\Sites\SiteRefused;
use App\Lab\Sites\SiteSessions;
use App\Lab\Tests\LabTest;
use App\Models\User;
use Charlotte\Charlotte;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** The lab hosts the published Charlotte turn; it owns no builder model loop. */
final readonly class SiteCharlotteBuilder
{
    /**
     * Usage key naming a budget refusal of the turn's CLOSING call, after a ready
     * cms_finish the page still matches (run 516). The runner moves it out of the
     * usage into the report's `build_closing_refused`; the page is judged.
     */
    public const CLOSING_REFUSED = 'closing_refused';

    /**
     * Usage key naming the failure code of a turn that failed AFTER cms_finish
     * had made a page ready (run 653: the design revision's turn failed). The
     * ready page is finished and judged, never discarded; when the failed turn
     * had already written to the draft, the page judged is the ready revision,
     * replayed from the op log. The runner moves it into the report's
     * `build_failed_after_ready` and marks the critique's revision failed.
     */
    public const FAILED_AFTER_READY = 'failed_after_ready';

    public function __construct(private SiteCharlotteScope $scope) {}

    public function build(int $laneId, LabTest $test, string $model, SiteCallBudget $budget, string $guidance, ?RunLog $log): array
    {
        if (! $budget instanceof SiteBudgetAccount) {
            throw new SiteBudgetRefused('budget_account_unavailable');
        }
        $lane = DB::table('lab_lanes')->find($laneId);
        $run = $lane === null ? null : DB::table('lab_runs')->find($lane->run_id);
        if ($run === null || $run->lab !== 'sites' || (int) $run->test_id !== $test->testId
            || $lane->builder !== 'model' || $lane->model !== $model) {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }
        $approved = LabRuns::assertRunnable($test->testId);
        if (! hash_equals($approved['digest'], $test->digest) || $test->brief !== LabTest::fromRow($approved)->brief) {
            throw new SiteRefused('brief_digest_mismatch');
        }
        $account = $budget->snapshot();
        if ($account['subject'] !== 'lane-'.$laneId || $account['model'] !== $model || $account['purpose'] !== 'site_build') {
            throw new SiteBudgetRefused('budget_account_mismatch');
        }

        return $this->scope->within($laneId, $budget, function () use ($laneId, $test, $model, $guidance, $account, $log): array {
            $pages = app(SiteSessions::class);
            $document = $pages->initialize($laneId)['doc'];
            $brief = SiteCharlotteBrief::from($test);
            $participant = User::firstOrCreate(['email' => 'lab@flabs.local'],
                ['name' => 'flabs lab runner', 'password' => bcrypt(bin2hex(random_bytes(16)))]);
            $session = DB::transaction(function () use ($laneId, $participant, $brief, $model, $document) {
                DB::table('lab_lanes')->where('id', $laneId)->lockForUpdate()->first();
                if (DB::table('site_pages')->where('lane_id', $laneId)->value('charlotte_session_id') !== null) {
                    throw new SiteRefused('charlotte_turn_already_started');
                }
                $session = app(Charlotte::class)->for($participant)->tenant('flabs')->page('lane-'.$laneId)
                    ->brief($brief)->autonomy('full')->provider('anthropic')->model($model)->initialDocument($document)->open();
                DB::table('site_pages')->where('lane_id', $laneId)->update(['charlotte_session_id' => $session->id()]);

                return $session;
            });
            // The lane's A/B arm for the critique's revision (screenshots or
            // text only). The turn runs on the sync queue right here, so the
            // config Charlotte reads when it builds the loop is this lane's;
            // restored after, because a worker keeps config between jobs.
            $arm = SiteCritiqueArm::forLane($laneId);
            $previous = config('charlotte.critique.revision_includes_screenshot');
            if ($arm !== null) {
                config(['charlotte.critique.revision_includes_screenshot' => $arm]);
            }
            try {
                $session->send('Build the page from the approved brief. Read charlotte_brief and call cms_finish when the draft is ready.'
                    .($guidance === '' ? '' : "\n\nADDITIONAL INSTRUCTION FROM THE OPERATOR (not part of the agreed brief):\n".$guidance),
                    (string) $participant->getKey());
            } finally {
                config(['charlotte.critique.revision_includes_screenshot' => $previous]);
            }
            $cursor = 0;
            $failure = null;
            do {
                $events = $session->events($cursor);
                foreach ($events['events'] as $event) {
                    $data = $event['data'];
                    if ($event['type'] === 'run.failed') {
                        $failure = $data['code'];
                    }
                }
                $cursor = $events['cursor'];
            } while (count($events['events']) === 200);
            $record = $session->record();
            $closingRefused = null;
            $failedAfterReady = null;
            $budgetCode = is_string($failure) && (str_contains($failure, 'budget') || str_starts_with($failure, 'call_')
                || str_starts_with($failure, 'unpriced_') || $failure === 'model_price_unavailable');
            $draftAtReady = $record->readyRevision !== null && hash_equals($record->readyRevision, $pages->get($laneId)['revision']);
            if ($record->status !== 'idle') {
                if ($budgetCode && $draftAtReady) {
                    // Run 516: cms_finish said ready, then the turn's closing call was
                    // refused for budget. A refused call spends nothing and writes
                    // nothing, so the page IS the ready revision: record and judge it.
                    $closingRefused = $failure;
                } elseif ($record->readyRevision !== null) {
                    // Run 653: a page was ready, then a later turn (the design
                    // revision) failed. A ready page is never discarded: judge it as
                    // it was ready, even if the failed turn had written to the draft.
                    $failedAfterReady = is_string($failure) && $failure !== '' ? $failure : 'turn_failed';
                } else {
                    // No page was ever ready: nothing to judge.
                    if ($budgetCode) {
                        throw new SiteBudgetRefused($failure);
                    }
                    if ($failure === 'provider_error') {
                        throw new RuntimeException('The site builder stream failed.');
                    }
                    if ($failure === 'output_limit') {
                        throw new SiteRefused('output_limit');
                    }
                    throw new SiteRefused('charlotte_turn_failed');
                }
            }
            if ($record->readyRevision !== null) {
                if ($draftAtReady) {
                    $pages->finish($laneId, $record->readyRevision);
                } elseif ($failedAfterReady !== null) {
                    $pages->finishAt($laneId, $record->readyRevision);
                }
            }
            $usage = [];
            foreach (DB::table('spend_ledger')->where('session', $account['session'])->where('subject', $account['subject'])
                ->where('purpose', 'site_build')->pluck('usage') as $json) {
                foreach (json_decode($json, true, flags: JSON_THROW_ON_ERROR) as $key => $value) {
                    if (is_int($value) || is_float($value)) {
                        $usage[$key] = ($usage[$key] ?? 0) + $value;
                    }
                }
            }
            if ($closingRefused !== null) {
                $log?->append('site.build_closing_refused', ['code' => $closingRefused, 'ready_revision' => $record->readyRevision]);
                $usage[self::CLOSING_REFUSED] = $closingRefused;
            }
            if ($failedAfterReady !== null) {
                $log?->append('site.build_failed_after_ready', ['code' => $failedAfterReady, 'ready_revision' => $record->readyRevision,
                    'draft_moved' => ! $draftAtReady]);
                $usage[self::FAILED_AFTER_READY] = $failedAfterReady;
            }

            return $usage;
        }, $log);
    }
}
