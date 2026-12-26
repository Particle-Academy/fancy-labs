<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Records\ArtifactDirectory;
use App\Lab\Records\JudgingRecords;
use App\Lab\Records\KitRunArtifacts;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Run artifacts, read-only: a kit lane's run directory and a scoring point's
 * artifact directory. A file is served only when its path is EXACTLY one the
 * directory listing classified (ArtifactDirectory::resolve), so a request
 * cannot name anything else.
 */
final class ArtifactFileController extends Controller
{
    /** Everything a kit lane wrote, for its run page. */
    public function kitLane(int $laneId): JsonResponse
    {
        $artifacts = KitRunArtifacts::forLane($laneId);

        return $artifacts === null
            ? response()->json(['error' => 'Not a kit lane, or no such lane.'], 404)
            : response()->json($artifacts);
    }

    public function kitLaneFile(int $laneId, Request $request): BinaryFileResponse
    {
        abort_unless(DB::table('lab_lanes')->where('id', $laneId)->exists(), 404);

        return $this->serve(KitRunArtifacts::dir($laneId), $request);
    }

    public function pointFile(int $pointId, Request $request): BinaryFileResponse
    {
        $point = DB::table('judging_points')->find($pointId);
        abort_if($point === null, 404);

        return $this->serve(JudgingRecords::dir($point), $request);
    }

    private function serve(ArtifactDirectory $dir, Request $request): BinaryFileResponse
    {
        $relative = $request->query('f');
        abort_unless(is_string($relative) && $relative !== '', 404);
        $path = $dir->resolve($relative);
        abort_if($path === null, 404);

        return response()->file($path, ArtifactDirectory::headers($relative));
    }
}
