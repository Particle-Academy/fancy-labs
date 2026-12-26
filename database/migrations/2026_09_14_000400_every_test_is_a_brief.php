<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every test is a brief, and lanes are rows a person configures.
 *
 * ## What this replaces
 *
 * Three spec shapes for one thing: seven hardcoded flow `Scenario`s and three
 * hardcoded documents `DocScenario`s ran with no gate, no digest and no lanes,
 * while `lab_tests` (what a person or the Overseer drafts) had a gate, a digest
 * and lanes but no input payload. A brief is the spec of a test, so the built-ins
 * become tests -- approved, `author = builtin`, addressable by `slug` -- carrying
 * the input and reference graph only they had.
 *
 * Lanes stop being a matrix frozen into the approved digest and launched all at
 * once. They become `lab_test_lanes` rows, added, changed, reordered and removed
 * freely, and run one at a time or as a queue. A lane says HOW a test is run, not
 * what it asks, so it is no longer part of what approval freezes.
 *
 * And one run history. Single runs of the documents lab lived in `doc_runs`; they
 * become one-lane runs in `lab_runs` / `lab_lanes`, where every lane run already
 * lived. The `doc_runs` rows a lane wrote as well (`run_id = lane-<id>`) were
 * duplicates of a lane row and are dropped.
 *
 * ## The digest, frozen here on purpose
 *
 * The canonical form is copied into this file rather than read from `TestSpec`,
 * so this migration keeps computing what it computed today whatever that class
 * becomes. It must equal `TestSpec::canonical()` as of this change: the spec's
 * words, `input` only when non-empty, never lanes.
 */
return new class extends Migration
{
    private const MODELS = ['claude-opus-5', 'claude-sonnet-5', 'claude-haiku-4-5-20251001'];

    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table): void {
            // A built-in's stable handle (`intake-triage`), so a CLI invocation
            // and a reference still name it after it became a numbered row.
            $table->string('slug')->nullable()->unique()->after('lab');
            // The payload a flow run STARTS with, seeded onto the graph's entry
            // points. Part of the spec: the same brief with a different input is
            // a different test.
            $table->json('input')->nullable()->after('expects_pause');
            // A known-good graph for this flow test: the CONTROL a reference
            // lane replays. Not part of the spec, and not in the digest.
            $table->json('reference_graph')->nullable()->after('reference_ids');
        });

        Schema::create('lab_test_lanes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')->index();
            $table->unsignedInteger('position');
            $table->string('runtime');
            // `model`: a model builds. `reference`: a control -- the test's
            // reference graph (flow) or the kind's reference document (docs).
            $table->string('builder')->default('model');
            $table->string('model')->nullable();
            $table->string('reference')->nullable();
            $table->timestamps();
        });

        Schema::table('lab_runs', function (Blueprint $table): void {
            // `lane`: one lane, started on its own. `queue`: lanes that run one
            // after another, each dispatched only when the previous one settles.
            $table->string('mode')->default('queue')->after('lab');
        });

        Schema::table('lab_lanes', function (Blueprint $table): void {
            $table->foreignId('test_lane_id')->nullable()->index()->after('run_id');
            $table->string('builder')->default('model')->after('runtime');
            $table->string('reference')->nullable()->after('model');
            // When a queue handed this lane to a worker. Set inside the run's lock,
            // so two lanes settling at once cannot both dispatch the next one.
            $table->timestamp('dispatched_at')->nullable()->after('status');
            // Stored and hashed on every lane and never used to select anything.
            $table->string('harness')->nullable()->change();
            $table->string('provider')->nullable()->change();
            // A control lane has no model.
            $table->string('model')->nullable()->change();
        });

        $this->insertBuiltins();
        $this->lanesToRows();
        $this->linkLaneRuns();
        $this->docRunsToLanes();

        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->dropColumn('lanes');
        });

        Schema::dropIfExists('doc_runs');
    }

    public function down(): void
    {
        // The data moved and cannot be split back out faithfully: a migrated
        // built-in may have runs, and a lane row does not know which of two
        // histories it came from. Restoring the old schema would read as a
        // restore and not be one.
        throw new RuntimeException('every_test_is_a_brief is not reversible; restore from a backup.');
    }

    private function insertBuiltins(): void
    {
        $builtins = require database_path('data/builtin_tests.php');

        foreach ($builtins as $b) {
            if (DB::table('lab_tests')->where('slug', $b['slug'])->exists()) {
                continue;
            }

            $id = DB::table('lab_tests')->insertGetId([
                'lab' => $b['lab'],
                'slug' => $b['slug'],
                'title' => $b['title'],
                'kind' => $b['kind'],
                'brief' => $b['brief'],
                'structural' => $b['structural'],
                'semantic' => $b['semantic'],
                'must_use_kinds' => json_encode(array_values($b['must_use_kinds'])),
                'expects_pause' => $b['expects_pause'],
                'input' => $b['input'] === [] ? null : json_encode($b['input']),
                'reference_ids' => json_encode([]),
                'reference_graph' => $b['reference_graph'] === null ? null : json_encode($b['reference_graph']),
                'status' => 'approved',
                'revision' => 1,
                'digest' => self::digest($b['lab'], $b['title'], $b['brief'], $b['structural'], $b['semantic'], $b['kind'], $b['must_use_kinds'], $b['expects_pause'], [], $b['input']),
                'author' => 'builtin',
                'approval_requested_at' => now(),
                'approved_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->insertLane($id, 1, 'php', $this->defaultModel());
        }
    }

    /**
     * The lanes a test named become its lane rows. A test that named none ran
     * its lab's whole matrix; it gets ONE lane now, and a person adds the rest.
     */
    private function lanesToRows(): void
    {
        foreach (DB::table('lab_tests')->whereNull('slug')->get() as $test) {
            $lanes = $test->lanes === null ? null : json_decode((string) $test->lanes, true);

            if (! is_array($lanes) || $lanes === []) {
                // It ran the matrix of its day. Keep the lanes it ACTUALLY ran,
                // in the order they first appeared, so the person finds the setup
                // they used rather than one default they never chose.
                $lanes = DB::table('lab_lanes')
                    ->join('lab_runs', 'lab_runs.id', '=', 'lab_lanes.run_id')
                    ->where('lab_runs.test_id', $test->id)
                    ->orderBy('lab_lanes.id')
                    ->get(['lab_lanes.runtime', 'lab_lanes.model'])
                    ->map(static fn (object $l): array => ['runtime' => (string) $l->runtime, 'model' => (string) $l->model])
                    ->unique(static fn (array $l): string => $l['runtime'].':'.$l['model'])
                    ->values()
                    ->all();
            }

            if ($lanes === []) {
                $lanes = [['runtime' => 'php', 'model' => $this->defaultModel()]];
            }

            foreach (array_values($lanes) as $i => $lane) {
                $this->insertLane((int) $test->id, $i + 1, (string) $lane['runtime'], (string) $lane['model']);
            }

            // The lanes were IN this test's digest. The words that were approved
            // have not changed; recompute from them without the lanes, so an
            // approved test still verifies.
            if ($test->lanes !== null) {
                DB::table('lab_tests')->where('id', $test->id)->update([
                    'digest' => self::digest(
                        (string) $test->lab,
                        (string) $test->title,
                        (string) $test->brief,
                        (string) $test->structural,
                        (string) $test->semantic,
                        $test->kind === null ? null : (string) $test->kind,
                        json_decode((string) ($test->must_use_kinds ?? '[]'), true) ?: [],
                        (bool) $test->expects_pause,
                        json_decode((string) ($test->reference_ids ?? '[]'), true) ?: [],
                        [],
                    ),
                ]);
            }
        }
    }

    /** Point every past lane run at the configured lane it matches. */
    private function linkLaneRuns(): void
    {
        foreach (DB::table('lab_lanes')->get() as $laneRun) {
            $run = DB::table('lab_runs')->find($laneRun->run_id);

            if ($run === null) {
                continue;
            }

            $match = DB::table('lab_test_lanes')
                ->where('test_id', $run->test_id)
                ->where('runtime', $laneRun->runtime)
                ->where('model', $laneRun->model)
                ->value('id');

            DB::table('lab_lanes')->where('id', $laneRun->id)->update([
                'test_lane_id' => $match,
                'builder' => 'model',
            ]);
        }
    }

    /** Single documents runs become one-lane runs; lane duplicates go. */
    private function docRunsToLanes(): void
    {
        if (! Schema::hasTable('doc_runs')) {
            return;
        }

        foreach (DB::table('doc_runs')->orderBy('id')->get() as $doc) {
            if (str_starts_with((string) $doc->run_id, 'lane-')) {
                continue;
            }

            $testId = $doc->test_id !== null
                ? (int) $doc->test_id
                : DB::table('lab_tests')->where('slug', $doc->brief_key)->value('id');

            if ($testId === null || ! DB::table('lab_tests')->where('id', $testId)->exists()) {
                continue;
            }

            $test = DB::table('lab_tests')->find($testId);
            $stack = $doc->stack === null ? [] : (json_decode((string) $doc->stack, true) ?: []);
            $model = (string) ($stack['model'] ?? $this->defaultModel());

            $runId = DB::table('lab_runs')->insertGetId([
                'test_id' => $testId,
                'lab' => 'documents',
                'mode' => 'lane',
                'digest' => (string) $test->digest,
                'lane_order' => '[]',
                'state' => 'done',
                'guidance' => $doc->guidance,
                'started_at' => $doc->started_at,
                'finished_at' => $doc->finished_at,
                'created_at' => $doc->created_at,
                'updated_at' => $doc->updated_at,
            ]);

            $structural = ['outcome' => $doc->structural_outcome, 'reasoning' => $doc->structural_reasoning, 'evidence' => []];
            $semantic = ['outcome' => $doc->semantic_outcome, 'reasoning' => $doc->semantic_reasoning, 'evidence' => []];
            $status = match (true) {
                $doc->state === 'clean' => 'clean',
                in_array('fail', [$doc->structural_outcome, $doc->semantic_outcome], true) => 'failed',
                $doc->state === 'running' => 'failed',
                default => 'unjudged',
            };

            $laneId = DB::table('lab_lanes')->insertGetId([
                'run_id' => $runId,
                'test_lane_id' => DB::table('lab_test_lanes')->where('test_id', $testId)->where('runtime', 'php')->where('model', $model)->value('id'),
                'position' => 1,
                'runtime' => 'php',
                'builder' => 'model',
                'model' => $model,
                'status' => $status,
                'structural_outcome' => $doc->structural_outcome,
                'structural_reasoning' => $doc->structural_reasoning,
                'semantic_outcome' => $doc->semantic_outcome,
                'semantic_reasoning' => $doc->semantic_reasoning,
                'report' => json_encode([
                    'scenario' => 'test-'.$testId,
                    'title' => $doc->title,
                    'kind' => $doc->kind,
                    'structural' => $structural,
                    'semantic' => $semantic,
                    'observations' => $doc->observations === null ? [] : (json_decode((string) $doc->observations, true) ?: []),
                    'read_as_plain' => (bool) $doc->read_as_plain,
                    'artifact' => $doc->artifact_name,
                    'artifact_run' => $doc->artifact_run,
                    'read_back' => null,
                    'read_back_error' => $doc->read_back_error,
                    'clean' => $doc->state === 'clean',
                    'filed_at' => $doc->finished_at,
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'stack' => $doc->stack,
                'error' => $doc->state === 'running' ? 'The run never finished (recorded before lanes replaced single runs).' : null,
                'started_at' => $doc->started_at,
                'finished_at' => $doc->finished_at,
                'created_at' => $doc->created_at,
                'updated_at' => $doc->updated_at,
            ]);

            DB::table('lab_runs')->where('id', $runId)->update(['lane_order' => json_encode([$laneId])]);
        }
    }

    private function insertLane(int $testId, int $position, string $runtime, string $model): void
    {
        DB::table('lab_test_lanes')->insert([
            'test_id' => $testId,
            'position' => $position,
            'runtime' => $runtime,
            'builder' => 'model',
            'model' => $model,
            'reference' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function defaultModel(): string
    {
        $model = (string) config('lab.model', 'claude-sonnet-5');

        return in_array($model, self::MODELS, true) ? $model : 'claude-sonnet-5';
    }

    /**
     * @param  list<string>  $mustUseKinds
     * @param  list<int>  $referenceIds
     * @param  array<string,mixed>  $input
     */
    private static function digest(
        string $lab,
        string $title,
        string $brief,
        string $structural,
        string $semantic,
        ?string $kind,
        array $mustUseKinds,
        bool $expectsPause,
        array $referenceIds,
        array $input,
    ): string {
        $ids = array_map('intval', $referenceIds);
        sort($ids);
        $kinds = array_map('strval', $mustUseKinds);
        sort($kinds);

        $spec = [
            'brief' => $brief,
            'expects_pause' => $expectsPause,
            'kind' => $kind,
            'lab' => $lab,
            'must_use_kinds' => $kinds,
            'reference_ids' => $ids,
            'semantic' => $semantic,
            'structural' => $structural,
            'title' => $title,
        ];

        if ($input !== []) {
            $spec['input'] = $input;
        }

        ksort($spec);

        return hash('sha256', json_encode($spec, JSON_THROW_ON_ERROR));
    }
};
