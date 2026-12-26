<?php

declare(strict_types=1);

namespace App\Lab\Lanes;

use App\Jobs\RunLaneJob;
use App\Lab\Advisor\AdvisorCandidates;
use App\Lab\Advisor\AdvisorPlan;
use App\Lab\FlowUx\FlowUxReference;
use App\Lab\Sites\CritiqueAb;
use App\Lab\Sites\ReferenceTarget;
use App\Lab\Sites\SiteConfigs;
use App\Lab\Sites\SiteReservationCharges;
use App\Lab\Sites\SiteRsiProgress;
use App\Lab\Sites\SiteRsiScope;
use App\Lab\Sites\SiteRunContext;
use App\Lab\Tests\LabTests;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Running a test: one lane on its own, or a queue of lanes one after another.
 *
 * ## A queue is enforced here, not by how many workers exist
 *
 * Lanes used to be launched all at once, one job each, and "one after another"
 * was true only while a single queue worker happened to be running. A second
 * worker quietly turned a queue into a race for the same rate limit. Starting a
 * queue now dispatches its FIRST lane; when a lane settles, {@see advance()}
 * dispatches the next queued one, and only when nothing in that run is still
 * running. The order is the order a person set, recorded on the run.
 *
 * ## The gate is checked when every lane STARTS
 *
 * Only an approved test whose stored words still hash to its digest runs. It is
 * checked when a lane is started, not only when a queue is created: a queue
 * can outlive a revision, and a lane that ran against words nobody approved
 * would be a verdict about nothing in particular.
 *
 * ## One run history
 *
 * Every run of every test is a row here with its lanes, whichever page, CLI or
 * lab it came from. Single runs used to live in a cache and a second table, with
 * their own shape; a person reading a test's history had two to reconcile.
 */
final class LabRuns
{
    public const MODE_LANE = 'lane';

    public const MODE_QUEUE = 'queue';

    public function __construct(
        private readonly LaneCatalog $catalog = new LaneCatalog,
    ) {}

    /**
     * The kinds a test's graph must use: what a flow lane's engine has to execute.
     *
     * @param  array<string,mixed>  $test
     * @return list<string>
     */
    public static function requiredKinds(array $test): array
    {
        return array_values(array_map('strval', (array) ($test['must_use_kinds'] ?? [])));
    }

    /**
     * Run one configured lane now.
     *
     * @return array<string,mixed> the run, with its lane
     */
    public function runLane(int $testLaneId, string $guidance = '', string $reviewPolicy = 'model', array $advisorCandidates = []): array
    {
        $lane = (new TestLanes)->find($testLaneId);

        return $this->start((int) $lane['test_id'], [$lane], self::MODE_LANE, $guidance, reviewPolicy: $reviewPolicy, advisorCandidates: $advisorCandidates);
    }

    /**
     * Queue a test's lanes: the ones named, in the order named, or all of them
     * in their configured order.
     *
     * @param  list<int>|null  $testLaneIds
     * @return array<string,mixed> the run, with its lanes
     */
    public function queue(int $testId, ?array $testLaneIds = null, string $guidance = '', string $reviewPolicy = 'model', array $advisorCandidates = []): array
    {
        $configured = (new TestLanes)->forTest($testId);
        $byId = [];
        foreach ($configured as $lane) {
            $byId[$lane['id']] = $lane;
        }

        if ($testLaneIds === null) {
            $lanes = $configured;
        } else {
            $lanes = [];
            foreach ($testLaneIds as $id) {
                if (! isset($byId[(int) $id])) {
                    throw new RuntimeException("Lane #{$id} is not one of test #{$testId}'s lanes.");
                }
                $lanes[] = $byId[(int) $id];
            }
        }

        if ($lanes === []) {
            throw new RuntimeException("Test #{$testId} has no lanes to queue.");
        }

        return $this->start($testId, $lanes, self::MODE_QUEUE, $guidance, reviewPolicy: $reviewPolicy, advisorCandidates: $advisorCandidates);
    }

    /**
     * Queue requested configurations -- for the CLI and for a one-off control.
     * Requested configurations become real test lanes, so the
     * result is visible on the same page as a run from the UI.
     *
     * @param  list<array<string,mixed>>  $configs  `runtime`, `builder`, `model`, `reference`
     * @return array<string,mixed>
     */
    public function adhoc(int $testId, array $configs, string $guidance = '', ?SiteRunContext $siteContext = null, string $reviewPolicy = 'model'): array
    {
        return $this->queueConfigurations($testId, $configs, $guidance, $siteContext, $reviewPolicy);
    }

    public function queueConfigurations(int $testId, array $configs, string $guidance = '', ?SiteRunContext $siteContext = null, string $reviewPolicy = 'model', array $advisorCandidates = []): array
    {
        $lab = (string) (new LabTests)->find($testId)['lab'];

        $lanes = array_map(static function (array $c) use ($lab): array {
            $lane = [
                'id' => null,
                'runtime' => (string) ($c['runtime'] ?? ''),
                'builder' => (string) ($c['builder'] ?? LaneCatalog::BUILDER_MODEL),
                'model' => $c['model'] ?? null,
                'reference' => $c['reference'] ?? null,
                'page_limit_usd' => $c['page_limit_usd'] ?? null,
            ];

            return $lane + ['label' => LaneCatalog::label($lane, $lab)];
        }, $configs);

        if ($lanes === []) {
            throw new RuntimeException('Name at least one lane.');
        }

        return $this->start($testId, $lanes, self::MODE_QUEUE, $guidance, $siteContext, $reviewPolicy, $advisorCandidates);
    }

    /**
     * Dispatch the next queued lane of a run, if nothing in it is running.
     *
     * Called when a lane settles, and safe to call at any time: it takes the
     * run's row lock, so two lanes settling together cannot both dispatch.
     */
    public static function advance(int $runId): void
    {
        $next = DB::transaction(static function () use ($runId): ?int {
            $run = DB::table('lab_runs')->where('id', $runId)->lockForUpdate()->first();

            if ($run === null || $run->state !== 'running') {
                return null;
            }

            // In flight means RUNNING, or handed to a worker that has not picked
            // it up yet. Checking only `running` let a second settle, arriving
            // in that gap, dispatch the lane after next -- two lanes of a queue
            // at once, the thing a queue exists to prevent.
            $inFlight = DB::table('lab_lanes')
                ->where('run_id', $runId)
                ->where(static fn ($q) => $q->where('status', 'running')
                    ->orWhere(static fn ($q) => $q->where('status', 'queued')->whereNotNull('dispatched_at')))
                ->exists();

            if ($inFlight) {
                return null;
            }

            $lane = DB::table('lab_lanes')
                ->where('run_id', $runId)
                ->where('status', 'queued')
                ->whereNull('dispatched_at')
                ->orderBy('position')
                ->first();

            if ($lane === null) {
                return null;
            }

            // Marked before dispatch, inside the lock: the second caller finds
            // nothing undispatched and stops.
            DB::table('lab_lanes')->where('id', $lane->id)->update(['dispatched_at' => now(), 'updated_at' => now()]);

            return (int) $lane->id;
        });

        if ($next !== null) {
            RunLaneJob::dispatch($next);
        }

        self::settle($runId);
        SiteRsiProgress::settled($runId);
    }

    /**
     * Stop a run: every lane not yet started is cancelled. A lane already
     * running finishes -- it is a model conversation, and killing it mid-build
     * would bill for a result nobody can read.
     */
    public function cancel(int $runId): array
    {
        $run = $this->find($runId);

        DB::table('lab_lanes')->where('run_id', $runId)->where('status', 'queued')->get()->each(static function (object $lane): void {
            DB::table('lab_lanes')->where('id', $lane->id)->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
            LaneActivity::record((int) $lane->id, 'lane.cancelled', 'Cancelled before it started.', null, 'info');
        });

        if ($run['state'] === 'running' && ! DB::table('lab_lanes')->where('run_id', $runId)->where('status', 'running')->exists()) {
            DB::table('lab_runs')->where('id', $runId)->update(['state' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
        }

        SiteRsiProgress::settled($runId);

        return $this->find($runId);
    }

    /**
     * Cancel ONE lane that is queued or stuck running (its worker died: lane 758
     * after an interrupted run). The only way out for a running lane, which
     * {@see cancel()} deliberately leaves to finish. Audited as lane activity
     * (reason, via, previous status); deletes nothing: report, activity and
     * spend stay. A worker that is in fact alive cannot overwrite it, because
     * RunLaneJob only settles a lane still marked running. The run settles as
     * cancelled once nothing in it is queued or running.
     *
     * @param  'cli'|'ui'  $via
     * @return array<string,mixed> the run
     *
     * @throws \InvalidArgumentException no reason
     * @throws RuntimeException no such lane
     * @throws LaneNotCancellable the lane has already settled
     */
    public function cancelLane(int $laneId, string $reason, string $via): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new \InvalidArgumentException('A reason is required to cancel a lane.');
        }
        $reason = mb_substr($reason, 0, 1000);

        $runId = DB::transaction(static function () use ($laneId, $reason, $via): int {
            $lane = DB::table('lab_lanes')->where('id', $laneId)->lockForUpdate()->first();
            if ($lane === null) {
                throw new RuntimeException("No such lane: {$laneId}");
            }
            if (! in_array($lane->status, ['queued', 'running'], true)) {
                throw new LaneNotCancellable("Lane {$laneId} has already settled ({$lane->status}).");
            }
            DB::table('lab_lanes')->where('id', $laneId)->whereIn('status', ['queued', 'running'])
                ->update(['status' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
            LaneActivity::record($laneId, 'lane.cancelled', 'Cancelled by hand ('.$via.'): '.$reason, [
                'reason' => $reason, 'via' => $via, 'previous_status' => $lane->status, 'started_at' => $lane->started_at,
            ], 'warning');
            $open = DB::table('lab_lanes')->where('run_id', $lane->run_id)->whereIn('status', ['queued', 'running'])->exists();
            if (! $open) {
                DB::table('lab_runs')->where('id', $lane->run_id)->where('state', 'running')
                    ->update(['state' => 'cancelled', 'finished_at' => now(), 'updated_at' => now()]);
            }

            return (int) $lane->run_id;
        });
        SiteRsiProgress::settled($runId);

        return $this->find($runId);
    }

    /** @return array<string,mixed> */
    public function find(int $runId): array
    {
        $run = DB::table('lab_runs')->find($runId);

        if ($run === null) {
            throw new RuntimeException("No such run: {$runId}");
        }

        $lanes = DB::table('lab_lanes')->where('run_id', $runId)->orderBy('position')->get()->map(fn (object $l): array => self::shapeLane($l, (string) $run->lab))->all();

        // The design-critique A/B: the run page and `lab:critique-ab` both read THIS.
        return self::shapeRun($run) + ['lanes' => $lanes, 'critique_ab' => CritiqueAb::summarize($lanes)];
    }

    /** @return list<array<string,mixed>> */
    public function forTest(int $testId): array
    {
        return DB::table('lab_runs')
            ->where('test_id', $testId)
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $r): array => $this->find((int) $r->id))
            ->all();
    }

    /**
     * The latest settled result of each configured lane, keyed by lane id.
     *
     * @return array<int, array<string,mixed>>
     */
    public function latestByTestLane(int $testId): array
    {
        $latest = [];

        $rows = DB::table('lab_lanes')
            ->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_runs.test_id', $testId)
            ->whereNotNull('lab_lanes.test_lane_id')
            ->orderByDesc('lab_lanes.id')
            ->select('lab_lanes.*', 'lab_runs.lab as run_lab')
            ->get();

        foreach ($rows as $row) {
            $id = (int) $row->test_lane_id;
            $latest[$id] ??= self::shapeLane($row, (string) $row->run_lab);
        }

        return $latest;
    }

    /** Existing runs remain visible even when their historical relationship is missing. */
    public function history(int $testId): array
    {
        $runs = DB::table('lab_runs')->where('test_id', $testId);
        $latestId = (clone $runs)->max('id');
        $unlinked = DB::table('lab_lanes')->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
            ->where('lab_runs.test_id', $testId)->whereNull('lab_lanes.test_lane_id');

        return ['totalRuns' => $runs->count(), 'unlinkedRuns' => (clone $unlinked)->distinct()->count('lab_runs.id'),
            'unlinkedLanes' => $unlinked->count(), 'latest' => $latestId === null ? null : $this->find((int) $latestId)];
    }

    /** Close the run once no lane is still queued or running. */
    public static function settle(int $runId): void
    {
        $open = DB::table('lab_lanes')->where('run_id', $runId)->whereIn('status', ['queued', 'running'])->exists();

        if (! $open) {
            DB::table('lab_runs')->where('id', $runId)->where('state', 'running')->update([
                'state' => 'done',
                'finished_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Refuse unless the test may run: approved, and its stored words still hash
     * to the digest that was approved.
     *
     * @return array<string,mixed> the test
     */
    public static function assertRunnable(int $testId): array
    {
        $test = (new LabTests)->find($testId);

        if ($test['status'] !== LabTests::STATUS_APPROVED) {
            throw new RuntimeException("Test #{$testId} is {$test['status']}; only an approved test can run.");
        }

        if (! hash_equals((string) $test['digest'], LabTests::specOf($test)->digest())) {
            throw new RuntimeException("Test #{$testId} no longer matches its digest; draft a new revision instead of running it.");
        }

        return $test;
    }

    /**
     * @param  list<array<string,mixed>>  $lanes  configured lanes, in run order
     * @return array<string,mixed>
     */
    private function start(int $testId, array $lanes, string $mode, string $guidance, ?SiteRunContext $siteContext = null, string $reviewPolicy = 'model', array $advisorCandidates = []): array
    {
        $test = self::assertRunnable($testId);

        if ($advisorCandidates !== [] && ($test['kind'] ?? null) !== AdvisorPlan::KIND) {
            throw new RuntimeException('Explicit --candidate selection is supported only for advisor tests.');
        }
        $selection = array_map(static fn (array $entry): string => $entry['commit'], AdvisorCandidates::selected($advisorCandidates));

        if (! in_array($reviewPolicy, ['model', 'checks'], true)) {
            throw new RuntimeException('Unknown review policy.');
        }
        if ($reviewPolicy !== 'checks' && array_any($lanes, static fn (array $lane): bool => ($lane['reference'] ?? null) === FlowUxReference::NAME)) {
            throw new RuntimeException('The Flow UX reference requires checks-only policy; it cannot call a reviewer.');
        }
        foreach ($lanes as $lane) {
            if (($lane['reference'] ?? null) === FlowUxReference::NAME && ($why = FlowUxReference::refusal($test, $lane)) !== null) {
                throw new RuntimeException($why);
            }
        }
        if ($reviewPolicy === 'checks' && ! ($lanes !== [] && array_all($lanes, static fn (array $lane): bool => FlowUxReference::accepts($test, $lane))) && ($test['lab'] !== 'sites'
            || $siteContext !== null
            || array_filter($lanes, static fn (array $lane): bool => $lane['builder'] !== 'reference') !== [])) {
            throw new RuntimeException('Checks and captures only requires website reference lanes without an RSI context.');
        }

        $refusals = [];
        foreach ($lanes as $lane) {
            $why = $this->catalog->refusal((string) $test['lab'], $lane, self::requiredKinds($test));
            if ($why !== null) {
                $refusals[] = "{$lane['label']}: {$why}";
            }

            $errors = LaneCatalog::errors($lane, $test);
            if ($errors !== []) {
                $refusals[] = "{$lane['label']}: ".implode(' ', $errors);
            }
        }

        // All or nothing for what was ASKED. A queue that started the lanes it
        // could and dropped the rest would report fewer lanes than requested
        // and look complete.
        if ($refusals !== []) {
            throw new RuntimeException("Refused before anything ran:\n- ".implode("\n- ", array_values(array_unique($refusals))));
        }

        $runId = DB::transaction(function () use ($test, $testId, $lanes, $mode, $guidance, $siteContext, $reviewPolicy, $selection): int {
            DB::table('lab_tests')->where('id', $testId)->lockForUpdate()->first();
            $current = self::assertRunnable($testId);
            foreach ($lanes as $lane) {
                if (($lane['reference'] ?? null) === FlowUxReference::NAME && ($why = FlowUxReference::refusal($current, $lane)) !== null) {
                    throw new RuntimeException($why);
                }
            }
            $links = new RunLaneLinks;
            $lanes = array_map(fn (array $lane): array => array_replace($lane, ['id' => $links->definedLane($testId, $lane)['id']]), $lanes);
            $runId = DB::table('lab_runs')->insertGetId([
                'test_id' => $testId,
                'lab' => $test['lab'],
                'mode' => $mode,
                'digest' => $test['digest'],
                'lane_order' => '[]',
                'state' => 'running',
                'guidance' => $guidance === '' ? null : $guidance,
                'review_policy' => $reviewPolicy,
                'advisor_candidates' => $selection === [] ? null : json_encode($selection, JSON_THROW_ON_ERROR),
                'started_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $ids = [];
            foreach (array_values($lanes) as $position => $lane) {
                $laneId = DB::table('lab_lanes')->insertGetId([
                    'run_id' => $runId,
                    'test_lane_id' => $lane['id'],
                    'position' => $position + 1,
                    'runtime' => $lane['runtime'],
                    'builder' => $lane['builder'],
                    'model' => $lane['model'],
                    'reference' => $lane['reference'],
                    // What THIS lane runs under, recorded now: a later edit of the
                    // definition never rewrites what a past run was allowed.
                    'page_limit_usd' => LaneCatalog::pageLimit($lane['page_limit_usd'] ?? null),
                    'status' => 'queued',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                LaneActivity::record($laneId, 'lane.queued', count($lanes) === 1
                    ? 'Queued.'
                    : 'Queued, '.($position + 1).' of '.count($lanes).'.');
                $ids[] = $laneId;
            }

            DB::table('lab_runs')->where('id', $runId)->update(['lane_order' => json_encode($ids)]);
            $siteContext?->attach($runId, $test, $lanes);

            return $runId;
        });

        self::advance($runId);

        return $this->find($runId);
    }

    /** @return array<string,mixed> */
    private static function shapeRun(object $r): array
    {
        return [
            'id' => (int) $r->id,
            'test_id' => (int) $r->test_id,
            'lab' => $r->lab,
            'mode' => $r->mode,
            'digest' => $r->digest,
            'lane_order' => json_decode((string) $r->lane_order, true) ?: [],
            'state' => $r->state,
            'guidance' => $r->guidance,
            'review_policy' => $r->review_policy,
            'advisor_candidates' => json_decode($r->advisor_candidates ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            'started_at' => $r->started_at,
            'finished_at' => $r->finished_at,
            'url' => '/runs/'.$r->id,
        ];
    }

    /** @return array<string,mixed> */
    public static function shapeLane(object $l, string $lab): array
    {
        $config = ['runtime' => (string) $l->runtime, 'builder' => (string) $l->builder, 'model' => $l->model, 'reference' => $l->reference,
            'page_limit_usd' => LaneCatalog::pageLimit($l->page_limit_usd ?? null)];

        return [
            'id' => (int) $l->id,
            'run_id' => (int) $l->run_id,
            'test_lane_id' => $l->test_lane_id === null ? null : (int) $l->test_lane_id,
            'position' => (int) $l->position,
            'runtime' => $l->runtime,
            'builder' => $l->builder,
            'model' => $l->model,
            'reference' => $l->reference,
            'page_limit_usd' => $config['page_limit_usd'],
            'label' => LaneCatalog::label($config, $lab),
            'status' => $l->status,
            'structural' => $l->structural_outcome,
            'structural_reasoning' => $l->structural_reasoning,
            'semantic' => $l->semantic_outcome,
            'semantic_reasoning' => $l->semantic_reasoning,
            'report' => self::withReferenceTarget($l, $lab),
            // Available even when a provider failure prevented a report.
            'reservation_charges' => $lab === 'sites' ? SiteReservationCharges::forSession(
                SiteRsiScope::forRun((int) $l->run_id)?->budgetSession ?? 'sites-run:'.$l->run_id, 'lane-'.$l->id,
            ) : null,
            'stack' => $l->stack === null ? null : json_decode((string) $l->stack, true),
            // What the lane exercised, by package and commit (lab-run certificates).
            'used' => isset($l->used) ? json_decode((string) $l->used, true) : null,
            'error' => $l->error,
            // The site the lane left, saved as fancy-cms configuration (SiteConfigs), when it has one.
            // Never breaks a run read: a failed lookup reads as none (SiteConfigs::urlFor).
            'saved_site_url' => $lab === 'sites' ? SiteConfigs::urlFor((int) $l->id) : null,
            'started_at' => $l->started_at,
            'finished_at' => $l->finished_at,
        ];
    }

    /**
     * A judged builder page, shown against the premium-reference target (owner
     * ruling q_940013cf). A report filed after the ruling carries the target it
     * was decided by; an earlier one is compared with today's, read now and
     * never written back: the stored lane status stays what it was.
     */
    private static function withReferenceTarget(object $l, string $lab): ?array
    {
        $report = $l->report === null ? null : json_decode((string) $l->report, true);
        $site = ReferenceTarget::site($report);
        if ($lab !== 'sites' || $l->builder !== LaneCatalog::BUILDER_MODEL || $site === null || isset($site['reference_target'])) {
            return $report;
        }
        $target = ReferenceTarget::forStoredSite($site);
        if ($target !== null) {
            $report['site'] = [...$site, 'reference_target' => [...$target, 'read_now' => true]];
        }

        return $report;
    }
}
