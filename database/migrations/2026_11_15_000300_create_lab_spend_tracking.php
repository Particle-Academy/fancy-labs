<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One spend tracker for every paid model call the lab makes, named budgets with
 * a cap and a period, and alert levels on them (owner, 2026-11-15: "put a budget
 * manager and spend tracker in the lab with an ability for me (or you) to add
 * alert levels").
 *
 * The tracker is `spend_ledger`, extended rather than replaced: every site,
 * judging and calibration call already settles into it, so a second table would
 * be a second account that could disagree with the first. Each row now says what
 * it was for (lab, kind, test, run, lane, provider), the approval it ran under,
 * the budget it was linked to, and what was RESERVED beside what it cost.
 * `source` says whether a row was booked live or recovered by `lab:spend backfill`;
 * `backfill_key` makes a backfill idempotent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spend_ledger', function (Blueprint $table): void {
            $table->string('provider', 32)->nullable();
            // sites | documents | flow | judging | tools
            $table->string('lab', 16)->nullable()->index();
            // charlotte | critic | document | deck | workbook | judging | calibration | flow | draft | doc_skills | reviewer_proof | other
            $table->string('kind', 24)->nullable()->index();
            $table->unsignedBigInteger('test_id')->nullable();
            $table->unsignedBigInteger('run_id')->nullable()->index();
            $table->unsignedBigInteger('lane_id')->nullable();
            // The ForceTheQuestion id (q_...) the call ran under, when there was one.
            $table->string('approval', 96)->nullable();
            $table->unsignedBigInteger('budget_id')->nullable();
            // What was held for the call before it ran; NULL = no reservation was made.
            $table->decimal('reserved_usd', 12, 6)->nullable();
            $table->string('source', 16)->default('live');
            $table->string('backfill_key', 191)->nullable()->unique();
            $table->index('created_at');
        });

        Schema::create('lab_budgets', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 96)->unique();
            $table->decimal('cap_usd', 12, 6);
            // one_off | daily | monthly
            $table->string('period', 16);
            // {labs?, kinds?, purposes?, models?}: empty = every paid call (a lab total).
            $table->json('match');
            $table->string('approval', 96)->nullable();
            $table->string('note', 500)->nullable();
            $table->string('created_by', 96);
            $table->string('created_via', 16);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->string('archived_by', 96)->nullable();
        });

        Schema::create('lab_spend_alerts', function (Blueprint $table): void {
            $table->id();
            // NULL = total spend across the lab.
            $table->unsignedBigInteger('budget_id')->nullable()->index();
            // Only for a total-spend alert; a budget alert uses its budget's period.
            $table->string('period', 16)->nullable();
            // percent | amount
            $table->string('mode', 16);
            $table->decimal('threshold', 12, 6);
            $table->string('note', 500)->nullable();
            $table->string('created_by', 96);
            $table->string('created_via', 16);
            $table->timestamp('created_at')->useCurrent();
            $table->timestamp('removed_at')->nullable();
            $table->string('removed_by', 96)->nullable();
            $table->string('removed_via', 16)->nullable();
        });

        Schema::create('lab_spend_alert_firings', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('alert_id');
            // The period it fired in (all | 2026-11-15 | 2026-11): once per alert per period.
            $table->string('period_key', 16);
            $table->decimal('spent_usd', 12, 6);
            $table->decimal('limit_usd', 12, 6);
            $table->timestamp('fired_at')->useCurrent();
            $table->timestamp('acknowledged_at')->nullable();
            $table->string('acknowledged_by', 96)->nullable();
            $table->unique(['alert_id', 'period_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_spend_alert_firings');
        Schema::dropIfExists('lab_spend_alerts');
        Schema::dropIfExists('lab_budgets');
        Schema::table('spend_ledger', function (Blueprint $table): void {
            $table->dropUnique(['backfill_key']);
            $table->dropIndex(['created_at']);
            $table->dropIndex(['lab']);
            $table->dropIndex(['kind']);
            $table->dropIndex(['run_id']);
            $table->dropColumn(['provider', 'lab', 'kind', 'test_id', 'run_id', 'lane_id', 'approval', 'budget_id', 'reserved_usd', 'source', 'backfill_key']);
        });
    }
};
