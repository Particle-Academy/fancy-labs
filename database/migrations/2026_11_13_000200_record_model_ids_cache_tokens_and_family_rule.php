<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Before the first paid calibration (Prism's answers, 2026-11-12):
|
| - Log BOTH model ids: the one requested (the comparable identity) and the one
|   the provider returned in meta->model (not normalised by Prism).
| - Record cache-read and cache-write tokens per call.
| - Record the family rule (owner, q_cff09788-...) on every pass and calibration,
|   so a later second provider is a configuration change, visible in the data.
|
| Adding columns does not touch existing rows, so the append-only triggers on
| judging_scores stay as they are.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('judging_scores', function (Blueprint $table): void {
            $table->string('judge_model_returned', 128)->nullable();
            $table->unsignedInteger('cache_read_tokens')->nullable();
            $table->unsignedInteger('cache_write_tokens')->nullable();
        });
        Schema::table('judging_passes', function (Blueprint $table): void {
            $table->json('family_rule')->nullable();
        });
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->json('family_rule')->nullable();
            $table->json('criteria')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->dropColumn(['family_rule', 'criteria']);
        });
        Schema::table('judging_passes', function (Blueprint $table): void {
            $table->dropColumn('family_rule');
        });
        Schema::table('judging_scores', function (Blueprint $table): void {
            $table->dropColumn(['judge_model_returned', 'cache_read_tokens', 'cache_write_tokens']);
        });
    }
};
