<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lanes: one frozen test, run once per {runtime, harness, provider, model}.
 *
 * Adapted from Prism's parity lab, which the owner asked flabs to follow: a spec
 * carries a list of lane tuples; launching shuffles them and creates one lane row
 * per tuple; each lane records an activity row at every step; the run room shows
 * the lanes side by side, judged by a reviewer that never sees the lane.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lab_tests', function (Blueprint $table): void {
            // The lane tuples this test runs across. Null for a test written
            // before lanes existed: it runs the lab's default lanes, and its
            // digest (which predates the column) is left exactly as approved.
            $table->json('lanes')->nullable()->after('reference_ids');
        });

        Schema::create('lab_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')->index();
            $table->string('lab');
            // The digest the run was launched against. A verdict that cannot
            // name the words it judged is a verdict about nothing in particular.
            $table->string('digest', 64);
            // The shuffled order the lanes were launched in, as lane ids.
            $table->json('lane_order');
            // running | done
            $table->string('state')->default('running');
            $table->text('guidance')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lab_lanes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->index();
            $table->unsignedInteger('position');
            $table->string('runtime');
            $table->string('harness');
            $table->string('provider');
            $table->string('model');
            // queued | running | clean | failed
            $table->string('status')->default('queued');
            $table->string('structural_outcome')->nullable();
            $table->text('structural_reasoning')->nullable();
            $table->string('semantic_outcome')->nullable();
            $table->text('semantic_reasoning')->nullable();
            // What the lane produced, for the run room: observations, the
            // read-back document, artifact names, kinds used.
            $table->json('report')->nullable();
            $table->json('stack')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('lab_lane_activities', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('lane_id')->index();
            $table->string('kind');
            $table->text('summary');
            $table->json('detail')->nullable();
            // info | good | bad
            $table->string('level')->default('info');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_lane_activities');
        Schema::dropIfExists('lab_lanes');
        Schema::dropIfExists('lab_runs');

        Schema::table('lab_tests', function (Blueprint $table): void {
            $table->dropColumn('lanes');
        });
    }
};
