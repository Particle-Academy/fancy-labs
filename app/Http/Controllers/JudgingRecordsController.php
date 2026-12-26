<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Judging\JudgingPresenter;
use App\Lab\Records\JudgingRecords;
use Illuminate\Http\JsonResponse;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

/**
 * Every scoring point, each point's artifacts, passes and scores, each score's
 * transcript, and the judging catalog. Read-only; scoring is a command.
 */
final class JudgingRecordsController extends Controller
{
    public function points(JudgingRecords $records): Response
    {
        return Inertia::render('Judging/Points', ['points' => $records->points(), 'labels' => JudgingPresenter::labels()]);
    }

    public function point(int $id, JudgingRecords $records): Response
    {
        try {
            return Inertia::render('Judging/Point', $records->point($id));
        } catch (RuntimeException) {
            abort(404);
        }
    }

    public function score(int $id, JudgingRecords $records): Response
    {
        try {
            return Inertia::render('Judging/Score', ['score' => $records->score($id)]);
        } catch (RuntimeException) {
            abort(404);
        }
    }

    public function scoreJson(int $id, JudgingRecords $records): JsonResponse
    {
        try {
            return response()->json($records->score($id));
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 404);
        }
    }

    public function catalog(JudgingRecords $records): Response
    {
        return Inertia::render('Judging/Catalog', $records->catalog());
    }
}
