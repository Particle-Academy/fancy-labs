<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** A run's definition is an exact identity, never a guess from its display label. */
final class RunLaneLinks
{
    private const IDENTITY = ['runtime', 'builder', 'model', 'reference'];

    /** Resolve or configure a requested lane through the same API the test page uses. */
    public function definedLane(int $testId, array $config): array
    {
        return DB::transaction(function () use ($testId, $config): array {
            // Serialize new definitions for this test, including repeated calibration lanes.
            DB::table('lab_tests')->where('id', $testId)->lockForUpdate()->first();
            if (isset($config['id'])) {
                DB::table('lab_test_lanes')->where('id', $config['id'])->lockForUpdate()->first();
                $lane = (new TestLanes)->find((int) $config['id']);
                if ($lane['test_id'] !== $testId) {
                    throw new RuntimeException('A configured lane belongs to another test.');
                }
                foreach (self::IDENTITY as $field) {
                    if ($lane[$field] !== ($config[$field] ?? null)) {
                        throw new RuntimeException('A configured lane changed; reload it before running.');
                    }
                }

                return $lane;
            }
            $ids = $this->matches($testId, $config)->lockForUpdate()->pluck('id')->all();
            if (count($ids) > 1) {
                throw new RuntimeException('The requested lane is ambiguous; select its defined lane ID.');
            }

            return $ids === [] ? (new TestLanes)->add($testId, $config) : (new TestLanes)->find((int) $ids[0]);
        });
    }

    /** Dry by default. Applying updates only the missing FK, including no timestamp changes. */
    public function backfill(bool $apply = false, ?int $testId = null, ?string $expectedPlan = null): array
    {
        return DB::transaction(function () use ($apply, $testId, $expectedPlan): array {
            $query = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                ->whereNull('lab_lanes.test_lane_id')->orderBy('lab_lanes.id')
                ->select('lab_lanes.*', 'lab_runs.test_id');
            if ($testId !== null) {
                $query->where('lab_runs.test_id', $testId);
            }
            if ($apply) {
                $query->lockForUpdate();
            }
            $plan = [];
            foreach ($query->get() as $row) {
                $identity = array_intersect_key((array) $row, array_flip(self::IDENTITY));
                $matches = $this->matches((int) $row->test_id, $identity)->orderBy('id');
                if ($apply) {
                    $matches->lockForUpdate();
                }
                $ids = $matches->pluck('id')->map(fn ($id): int => (int) $id)->all();
                $plan[] = ['laneId' => (int) $row->id, 'runId' => (int) $row->run_id, 'testId' => (int) $row->test_id,
                    ...$identity, 'candidateIds' => $ids, 'match' => count($ids) === 1 ? 'matched' : ($ids === [] ? 'unmatched' : 'ambiguous')];
            }
            $hash = hash('sha256', json_encode($plan, JSON_THROW_ON_ERROR));
            if ($expectedPlan !== null && ! hash_equals($expectedPlan, $hash)) {
                throw new RuntimeException('The backfill plan changed; inspect a fresh dry run.');
            }
            $linked = 0;
            if ($apply) {
                foreach ($plan as $row) {
                    if ($row['match'] !== 'matched') {
                        continue;
                    }
                    $update = DB::table('lab_lanes')->where('id', $row['laneId'])->where('run_id', $row['runId'])->whereNull('test_lane_id');
                    foreach (self::IDENTITY as $field) {
                        $update->where($field, $row[$field]);
                    }
                    if ($update->update(['test_lane_id' => $row['candidateIds'][0]]) !== 1) {
                        throw new RuntimeException('A backfill lane changed; no partial repair is allowed.');
                    }
                    $linked++;
                }
            }

            return ['dryRun' => ! $apply, 'planHash' => $hash, 'total' => count($plan), 'matched' => count(array_filter($plan, fn ($r): bool => $r['match'] === 'matched')),
                'linked' => $linked, 'ambiguous' => count(array_filter($plan, fn ($r): bool => $r['match'] === 'ambiguous')),
                'unmatched' => count(array_filter($plan, fn ($r): bool => $r['match'] === 'unmatched')), 'left' => count($plan) - $linked, 'lanes' => $plan];
        });
    }

    private function matches(int $testId, array $config): Builder
    {
        $query = DB::table('lab_test_lanes')->where('test_id', $testId);
        foreach (self::IDENTITY as $field) {
            $query->where($field, $config[$field] ?? null);
        }

        return $query;
    }
}
