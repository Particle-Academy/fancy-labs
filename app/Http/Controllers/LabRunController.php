<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Jobs\ReportZeroLearningJob;
use App\Lab\Feedback\LabError;
use App\Lab\Feedback\LaneResults;
use App\Lab\Feedback\ZeroLearningReporter;
use App\Lab\Lanes\LabRuns;
use App\Lab\Lanes\LaneActivity;
use App\Lab\Lanes\LaneNotCancellable;
use App\Lab\Lanes\RunDeletion;
use App\Lab\Lanes\RunNotDeletable;
use App\Lab\Navigation\LabMenu;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use RuntimeException;

/**
 * Running a test's lanes -- one now, or several as a queue -- and the run room.
 *
 * Both starts refuse an unapproved test, a test whose words no longer match its
 * digest, and a lane this machine cannot run, before anything is created. A
 * queue runs its lanes strictly one after another; see {@see LabRuns}.
 */
final class LabRunController extends Controller
{
    public function runLane(int $laneId, Request $request): JsonResponse
    {
        return $this->started(fn (LabRuns $runs): array => $runs->runLane(
            $laneId, (string) $request->input('guidance', ''), $this->reviewPolicy($request),
        ));
    }

    public function queue(int $testId, Request $request): JsonResponse
    {
        $ids = $request->input('lanes');

        return $this->started(fn (LabRuns $runs): array => $runs->queue(
            $testId,
            is_array($ids) ? array_values(array_map('intval', $ids)) : null,
            (string) $request->input('guidance', ''),
            $this->reviewPolicy($request),
        ));
    }

    public function cancel(int $id): JsonResponse
    {
        try {
            return response()->json(['run' => (new LabRuns)->cancel($id)]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    /** One queued or stuck-running lane, audited; the UI twin of `lab:lane-cancel`. */
    public function cancelLane(Request $request, int $id): JsonResponse
    {
        $reason = $request->input('reason');
        try {
            return response()->json(['run' => (new LabRuns)->cancelLane($id, is_string($reason) ? $reason : '', 'ui')]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        } catch (LaneNotCancellable $e) {
            return response()->json(['error' => $e->getMessage()], 409);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    /** What deleting the run would remove, or why it is refused: the run room's confirmation reads this. */
    public function deletionPlan(int $id, RunDeletion $deletion): JsonResponse
    {
        try {
            return response()->json($deletion->plan($id));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    /** The UI twin of `lab:run-delete`: the same class, the same refusals, audited as the UI. */
    public function destroy(int $id, Request $request, RunDeletion $deletion): JsonResponse
    {
        try {
            $summary = $deletion->delete($id, 'ui', $request->user()?->email);
        } catch (RunNotDeletable $e) {
            return response()->json(['error' => $e->getMessage(), 'refusals' => $e->reasons], 409);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }

        return response()->json(['deleted' => $summary, 'redirect' => $summary['redirect']]);
    }

    public function show(int $id): InertiaResponse
    {
        try {
            $run = (new LabRuns)->find($id);
            $test = (new LabTests)->find($run['test_id']);
        } catch (RuntimeException) {
            abort(404, 'No such run.');
        }

        // The menu marks the lab this run's test belongs to (App\Lab\Navigation\LabMenu).
        request()->attributes->set(LabMenu::LAB_ATTRIBUTE, (string) ($test['lab'] ?? ''));

        return Inertia::render('LabRun', [
            'run' => $run,
            'test' => TestPresenter::spec($test),
        ]);
    }

    /** The run and its lanes, for the run room to poll. */
    public function lanes(int $id): JsonResponse
    {
        try {
            return response()->json(['run' => (new LabRuns)->find($id)]);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    /**
     * A person reporting a lane to the fancy agent as a [0L]: "this looks wrong".
     *
     * Filed synchronously so the page can link the issue it created. The note is
     * required -- a report that does not say what is wrong asks the agent to
     * guess, and the lane's own record is attached either way.
     */
    /**
     * One click files the lane as a [0L], with its results attached.
     *
     * Nothing has to be typed: the issue carries the test, both verdicts, what
     * was observed and the steps, built by {@see LaneResults}. A note is still
     * taken when a caller sends one, and is never asked for.
     */
    public function report(int $id, Request $request): JsonResponse
    {
        $error = LaneResults::report($id);
        if ($error === null) {
            return response()->json(['error' => 'No such lane.'], 404);
        }

        $note = trim((string) $request->input('note', ''));
        if ($note !== '') {
            $error = new LabError(
                source: $error->source,
                summary: $error->summary,
                exceptionClass: null,
                message: $error->message,
                context: $error->context,
                note: mb_substr($note, 0, 2000),
                results: $error->results,
            );
        }

        $result = app(ZeroLearningReporter::class)->report($error);
        ReportZeroLearningJob::noteOnLane($error, $result);

        $status = in_array($result['outcome'], ['filed', 'regressed', 'commented', 'counted', 'already', 'unconfigured'], true) ? 200 : 502;

        return response()->json($result, $status);
    }

    /** One lane's activity after a cursor, for the lane inspector to poll. */
    public function activity(int $id, Request $request): JsonResponse
    {
        $lane = DB::table('lab_lanes')->find($id);

        if ($lane === null) {
            return response()->json(['error' => 'No such lane.'], 404);
        }

        $lab = (string) DB::table('lab_runs')->where('id', $lane->run_id)->value('lab');

        return response()->json([
            'lane' => LabRuns::shapeLane($lane, $lab),
            'activities' => LaneActivity::after($id, (int) $request->query('after', '0')),
        ]);
    }

    /** @param callable(LabRuns):array<string,mixed> $start */
    private function started(callable $start): JsonResponse
    {
        try {
            $run = $start(new LabRuns);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['run' => $run, 'url' => $run['url']]);
    }

    private function reviewPolicy(Request $request): string
    {
        $policy = $request->input('review_policy', 'model');
        if (! is_string($policy) || ! in_array($policy, ['model', 'checks'], true)) {
            throw new RuntimeException('Unknown review policy.');
        }

        return $policy;
    }
}
