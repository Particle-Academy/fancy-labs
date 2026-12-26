<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Owner, 2026-11-12 (q_75340370-...): one approval for an A/B of two
| calibrations, each with its own cap, recorded on both. An approval may now
| cover several calibrations only as DISTINCT declared arms; the rule "one
| approval, one run" still holds for everything else (PaidApproval enforces
| both: SQL treats NULL arms as distinct, so the code is the guard).
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->dropUnique(['approval_question']);
            $table->string('arm', 32)->nullable();
            $table->unique(['approval_question', 'arm']);
        });
    }

    public function down(): void
    {
        Schema::table('judging_calibrations', function (Blueprint $table): void {
            $table->dropUnique(['approval_question', 'arm']);
            $table->dropColumn('arm');
            $table->unique(['approval_question']);
        });
    }
};
