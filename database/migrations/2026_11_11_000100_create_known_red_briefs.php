<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Known-red briefs (owner, 2026-11-11). A brief marked known-red against a
| recorded finding (local deployment findings, cause
| `missing_feature`) never certifies anything, and stops blocking another
| package's certificate only while its failures are that finding's checks.
|
| `lab_known_red` is the current mark, one per test. `lab_known_red_events` is
| the audit: every mark and unmark, by whom (the lab, acting as the owner), why.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_known_red', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')->unique();
            $table->string('finding_id', 16);
            $table->text('reason');
            $table->string('marked_by');
            $table->timestamps();
        });

        Schema::create('lab_known_red_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('test_id')->index();
            $table->string('finding_id', 16);
            $table->string('action', 16);
            $table->string('actor');
            $table->text('reason');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_known_red_events');
        Schema::dropIfExists('lab_known_red');
    }
};
