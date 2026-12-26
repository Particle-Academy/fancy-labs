<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| The website-quality rubric and consensus judging
| (.ai/knowledge/website-quality-benchmarks.md section 7, and the owner's
| "Rubric + two change-request rounds" and "Judging" requirements in
| .ai/plans/lab-full-kit-site-benchmark.md).
|
| Three kinds of record, and the difference matters:
|
| - FROZEN: a rubric version, a brief checklist, a seeded-defect site. Written
|   once; a second write with different content is refused in code, because a
|   score is only comparable to another made against the same instrument.
| - APPEND-ONLY: every judge score. A trigger refuses UPDATE and DELETE, so a
|   score cannot be quietly corrected after somebody has read it. A wrong score
|   is answered by a new pass, never by editing the old one.
| - DERIVED: aggregates, results and round results. Recomputable from the
|   scores; each row stores the parameters it was computed with.
*/
return new class extends Migration
{
    public function up(): void
    {
        // First-seen digest of each rubric version. Editing a version's text in
        // the data file without bumping its number is refused (RubricCatalog).
        Schema::create('judging_rubric_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('rubric_id', 64);
            $table->unsignedInteger('version');
            $table->string('variant', 32);
            $table->string('digest', 64);
            $table->json('definition');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['rubric_id', 'version', 'variant']);
        });

        // The brief turned into an itemised checklist ONCE (research 7.3, C1).
        Schema::create('judging_checklists', function (Blueprint $table): void {
            $table->id();
            $table->string('brief_slug', 128);
            $table->unsignedInteger('version');
            $table->json('items');
            $table->string('digest', 64);
            $table->string('derivation', 64);
            $table->string('reviewed_by', 191)->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['brief_slug', 'version']);
        });

        // A seeded defect applied to a reference site: audited lab data.
        Schema::create('judging_defect_sites', function (Blueprint $table): void {
            $table->id();
            $table->string('brief_slug', 128);
            $table->string('defect_id', 64);
            $table->string('severity', 16);
            $table->string('target_kind', 16); // gate | criterion
            $table->string('target_id', 8);
            $table->string('reference_digest', 64);
            $table->string('site_digest', 64);
            $table->json('site');
            $table->json('change');
            $table->string('created_by', 191);
            $table->text('reason');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['brief_slug', 'defect_id', 'severity', 'reference_digest']);
        });

        // One scoring point: a site's artifacts at one moment (a lane at round
        // 0/1/2, a reference site, or a seeded-defect site).
        Schema::create('judging_points', function (Blueprint $table): void {
            $table->id();
            $table->string('subject_kind', 16); // lane | reference | defect
            $table->foreignId('lane_id')->nullable()->index();
            $table->unsignedTinyInteger('round')->default(0);
            $table->foreignId('defect_site_id')->nullable()->index();
            $table->string('brief_slug', 128);
            $table->string('builder_model', 96)->nullable();
            $table->string('artifact_dir', 500);
            $table->json('artifact_hashes');
            $table->json('gates');
            $table->json('items');
            $table->json('measures');
            $table->string('site_digest', 64);
            $table->timestamp('created_at')->useCurrent();
        });

        // A judging pass: one panel x variants x repeats over one point and target.
        Schema::create('judging_passes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('point_id')->index();
            $table->unsignedTinyInteger('target_round')->default(0);
            $table->string('purpose', 16); // score | calibrate
            $table->foreignId('calibration_id')->nullable()->index();
            $table->string('gateway', 16); // fake | recorded | harness
            $table->json('judges');
            $table->json('variants');
            $table->unsignedTinyInteger('repeats');
            $table->string('checklist_digest', 64);
            $table->string('ledger_session', 64)->nullable();
            // The owner's go-ahead for spending, when the gateway spends.
            $table->string('approval_question', 64)->nullable()->unique();
            $table->string('approval_answer', 64)->nullable();
            $table->decimal('cap_usd', 10, 4)->nullable();
            $table->string('state', 16)->default('running');
            $table->text('error')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
        });

        // Every score, with every field of research 7.7. Append-only.
        Schema::create('judging_scores', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pass_id')->index();
            $table->foreignId('point_id')->index();
            $table->unsignedTinyInteger('target_round');
            $table->string('unit', 191); // route, or "site"
            $table->string('criterion_id', 8);
            $table->string('rubric_id', 64);
            $table->unsignedInteger('rubric_version');
            $table->string('rubric_variant', 32);
            $table->string('rubric_digest', 64);
            $table->string('checklist_digest', 64);
            $table->string('judge_id', 64);
            $table->string('judge_model_id', 96);
            $table->string('judge_provider', 32);
            $table->string('judge_family', 32);
            $table->string('prompt_template_id', 64);
            $table->string('prompt_hash', 64);
            $table->json('input_artifact_hashes');
            $table->decimal('temperature', 4, 2)->nullable();
            $table->decimal('top_p', 4, 3)->nullable();
            $table->unsignedInteger('max_tokens')->nullable();
            $table->unsignedBigInteger('seed')->nullable();
            $table->unsignedTinyInteger('repeat_index');
            $table->decimal('score', 5, 4)->nullable();
            $table->json('scale');
            $table->text('rationale')->nullable();
            $table->json('evidence_refs');
            $table->json('item_verdicts');
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->string('harness_version', 32)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['point_id', 'target_round', 'criterion_id']);
        });

        // The aggregate of a pass: per criterion, and the point's Q.
        Schema::create('judging_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('pass_id')->unique();
            $table->foreignId('point_id')->index();
            $table->unsignedTinyInteger('target_round');
            $table->json('criteria');
            $table->json('items');
            $table->decimal('q', 6, 5)->nullable();
            $table->boolean('gates_pass');
            $table->string('verdict', 16); // DONE | NOT_DONE
            $table->json('params');
            $table->timestamp('created_at')->useCurrent();
        });

        // A tester's change requests on a DONE lane, verbatim. At most 2 rounds.
        Schema::create('judging_change_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lane_id')->index();
            $table->unsignedTinyInteger('round');
            $table->string('tester_kind', 8); // human | agent
            $table->string('tester', 191);
            $table->longText('text');
            $table->string('text_sha256', 64);
            $table->json('items');
            $table->timestamp('created_at')->useCurrent();
            $table->unique(['lane_id', 'round']);
        });

        // Research 7.8 computed for one round, with its formula's parameters.
        Schema::create('judging_round_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lane_id')->index();
            $table->unsignedTinyInteger('round');
            $table->json('result');
            $table->string('verdict', 16); // TOWARD | AWAY | NEUTRAL
            $table->json('params');
            $table->timestamp('created_at')->useCurrent();
        });

        // A variant-matrix run and its selection report.
        Schema::create('judging_calibrations', function (Blueprint $table): void {
            $table->id();
            $table->json('judges');
            $table->json('reference_panel');
            $table->json('variants');
            $table->unsignedTinyInteger('repeats');
            $table->json('point_ids');
            $table->string('gateway', 16);
            $table->string('approval_question', 64)->nullable()->unique();
            $table->string('approval_answer', 64)->nullable();
            $table->decimal('cap_usd', 10, 4)->nullable();
            $table->string('state', 16)->default('running');
            $table->json('metrics')->nullable();
            $table->json('selection')->nullable();
            $table->json('thresholds');
            $table->text('error')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('finished_at')->nullable();
        });

        $this->appendOnly('judging_scores');
        $this->appendOnly('judging_defect_sites');
        $this->appendOnly('judging_change_requests');
    }

    /** Refuse UPDATE and DELETE at the database, not only in the code that writes. */
    private function appendOnly(string $table): void
    {
        $driver = DB::connection()->getDriverName();
        if ($driver === 'sqlite') {
            foreach (['UPDATE', 'DELETE'] as $op) {
                DB::unprepared("CREATE TRIGGER {$table}_no_".strtolower($op)." BEFORE {$op} ON {$table} BEGIN SELECT RAISE(ABORT, '{$table} is append-only'); END;");
            }
        } elseif ($driver === 'pgsql') {
            DB::unprepared("CREATE OR REPLACE FUNCTION {$table}_append_only() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION '{$table} is append-only'; END; \$\$ LANGUAGE plpgsql;");
            DB::unprepared("CREATE TRIGGER {$table}_append_only BEFORE UPDATE OR DELETE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$table}_append_only();");
        }
    }

    public function down(): void
    {
        foreach (['judging_calibrations', 'judging_round_results', 'judging_change_requests', 'judging_results', 'judging_scores',
            'judging_passes', 'judging_points', 'judging_defect_sites', 'judging_checklists', 'judging_rubric_versions'] as $table) {
            if (DB::connection()->getDriverName() === 'pgsql') {
                DB::unprepared("DROP FUNCTION IF EXISTS {$table}_append_only() CASCADE;");
            }
            Schema::dropIfExists($table);
        }
    }
};
