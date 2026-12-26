<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Lab\Lanes\TestLanes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * A test's lanes, configured by a person: add, change, reorder, remove.
 *
 * Every response carries the test's lanes in order, so the page redraws from
 * what was stored rather than from what it optimistically assumed.
 */
final class TestLaneController extends Controller
{
    public function store(int $testId, Request $request): JsonResponse
    {
        return $this->respond(static function (TestLanes $lanes) use ($testId, $request): int {
            $lanes->add($testId, $request->only(['runtime', 'builder', 'model', 'reference', 'page_limit_usd']));

            return $testId;
        });
    }

    public function update(int $laneId, Request $request): JsonResponse
    {
        return $this->respond(static fn (TestLanes $lanes): int => (int) $lanes->update($laneId, $request->only(['runtime', 'builder', 'model', 'reference', 'page_limit_usd']))['test_id']);
    }

    public function destroy(int $laneId): JsonResponse
    {
        return $this->respond(static function (TestLanes $lanes) use ($laneId): int {
            $testId = (int) $lanes->find($laneId)['test_id'];
            $lanes->remove($laneId);

            return $testId;
        });
    }

    public function move(int $laneId, Request $request): JsonResponse
    {
        return $this->respond(static function (TestLanes $lanes) use ($laneId, $request): int {
            $lanes->move($laneId, (int) $request->input('position', 1));

            return (int) $lanes->find($laneId)['test_id'];
        });
    }

    /** @param callable(TestLanes):int $change returns the test id whose lanes to send back */
    private function respond(callable $change): JsonResponse
    {
        $lanes = new TestLanes;

        try {
            $testId = $change($lanes);
        } catch (RuntimeException $e) {
            return response()->json(['error' => $e->getMessage()], 422);
        }

        return response()->json(['lanes' => $lanes->forTest($testId)]);
    }
}
