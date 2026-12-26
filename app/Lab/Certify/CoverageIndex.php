<?php

declare(strict_types=1);

namespace App\Lab\Certify;

use Illuminate\Support\Facades\DB;

/** Compact observations for one reader, never a cache shared across requests. */
final class CoverageIndex
{
    /** @var array<int, array<string, ?string>> one ecosystem per revision/package, not per lane */
    private array $uses = [];

    /** @var array<string, true> includes observations excluded by a package's judging policy */
    private array $observed = [];

    private array $removed = [];

    private array $loaded = [];

    public function __construct(PythonCoverageCorrections $corrections)
    {
        foreach ($corrections->records() as $record) {
            $this->removed[$record['lane_id']][] = $record['package'];
        }
    }

    /** @param array<int, array<string,mixed>> $revisions validated roots/predecessors needed by this caller */
    public function includeRevisions(array $revisions): void
    {
        $revisions = array_diff_key($revisions, $this->loaded);
        if ($revisions === []) {
            return;
        }
        $ecosystemOrder = [];

        // Keyset pages bound the PDO result as well as PHP's decoded values.
        // Never select a report: coverage needs package observations and policy
        // metadata, not verdicts, captures or transcripts.
        $rows = DB::table('lab_lanes')
            ->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->whereIn('lab_runs.test_id', array_keys($revisions))
            ->whereNotNull('lab_lanes.test_lane_id')
            ->whereIn('lab_lanes.status', LabCertification::SETTLED)
            ->select('lab_lanes.id as lane_id', 'lab_lanes.run_id', 'lab_runs.test_id', 'lab_runs.digest',
                'lab_lanes.builder', 'lab_lanes.model', 'lab_lanes.runtime', 'lab_lanes.stack', 'lab_lanes.used')
            ->selectSub(DB::table('lab_lanes as first_lane')->selectRaw('MIN(first_lane.id)')
                ->whereColumn('first_lane.run_id', 'lab_lanes.run_id')
                ->whereNotNull('first_lane.test_lane_id')
                ->whereIn('first_lane.status', LabCertification::SETTLED), 'run_order')
            ->lazyById(128, 'lab_lanes.id', 'lane_id');

        foreach ($rows as $row) {
            $id = (int) $row->test_id;
            if ($row->digest !== $revisions[$id]['digest']) {
                continue;
            }
            $order = (int) $row->run_order;
            $stack = $row->stack === null ? [] : (json_decode((string) $row->stack, true) ?: []);
            $used = UsedPackages::ofLane($row->used === null ? null : json_decode((string) $row->used, true), $stack, (string) $row->builder);
            $lane = ['builder' => (string) $row->builder, 'model' => $row->model === null ? null : (string) $row->model];
            foreach ($used as $entry) {
                $package = $entry['repo'] ?? null;
                if (! is_string($package) || $package === '') {
                    continue;
                }
                $this->observed[$package] = true;
                // A headless entrypoint never executes its optional UI peers.
                // Keep raw discovery/history intact; correct only closure-derived claims.
                if (HeadlessFlowPackages::dependencyClaim($entry, $revisions[$id]['lab'], (string) $row->runtime, $stack)) {
                    continue;
                }
                if (! JudgingPolicy::counts($package, $lane) || self::removed($entry, $this->removed[(int) $row->lane_id] ?? [])) {
                    continue;
                }
                // null means observed without an ecosystem. A later complete
                // observation supplies it; the first complete one still wins.
                $this->uses[$id][$package] ??= null;
                if (is_string($entry['ecosystem'] ?? null) && $entry['ecosystem'] !== ''
                    && ($this->uses[$id][$package] === null || $order < $ecosystemOrder[$id][$package])) {
                    // The former reader grouped lanes by each run's first lane.
                    // Interleaved run completion must retain that same order.
                    $this->uses[$id][$package] = $entry['ecosystem'];
                    $ecosystemOrder[$id][$package] = $order;
                }
            }
        }
        $this->loaded += array_fill_keys(array_keys($revisions), true);
    }

    public function observedPackages(): array
    {
        return array_keys($this->observed);
    }

    /** Consume only AFTER plan() has asserted this package's correction bindings. */
    public function historicalUse(int $testId, string $package): ?string
    {
        return array_key_exists($package, $this->uses[$testId] ?? []) ? ($this->uses[$testId][$package] ?? 'unknown') : null;
    }

    /**
     * The reviewed correction removes exactly one five-field string/null tuple.
     * Strict values and exact keys have the same equality here as canonical
     * JSON, without reading/decoding the lane's report for every package. A
     * missing/changed binding still refuses in plan(), before this is consumed;
     * unrelated packages and discovery remain usable during a refusal.
     */
    private static function removed(array $entry, array $tuples): bool
    {
        foreach ($tuples as $tuple) {
            if (count($entry) !== count($tuple)) {
                continue;
            }
            foreach ($tuple as $key => $value) {
                if (! array_key_exists($key, $entry) || $entry[$key] !== $value) {
                    continue 2;
                }
            }

            return true;
        }

        return false;
    }
}
