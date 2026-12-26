<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| From the first paid calibration (2026-11-12):
|
| - judging_scores.raw_answer: a judge's answer that the parser REJECTED was
|   thrown away, so a rejection could not be audited or understood afterwards.
|   It is kept now (only on rejected calls; accepted ones are fully stored in
|   their own columns).
| - judging_calibrations.resumes_id + ledger_session: a calibration stopped
|   for a fault of the lab's own can be rerun under the SAME owner approval,
|   sharing the original's ledger session, so the approved cap holds for
|   everything spent under that approval together.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('judging_scores', function (Blueprint $table): void {
            $table->json('raw_answer')->nullable();
        });
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->foreignId('resumes_id')->nullable();
            $table->string('ledger_session', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->dropColumn(['resumes_id', 'ledger_session']);
        });
        Schema::table('judging_scores', function (Blueprint $table): void {
            $table->dropColumn('raw_answer');
        });
    }
};
