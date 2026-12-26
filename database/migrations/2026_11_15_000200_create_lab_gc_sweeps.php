<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| lab_gc_sweeps (owner, 2026-11-15: "build in a reliable garbage clean up in
| the labs", the day the C: drive filled to 0 bytes). One row per `lab:gc`:
| a dry run's report, or a sweep's audit with every path it removed or kept.
| Written by App\Lab\Gc\LabGc, read by Records > Storage and the "Needs you?"
| banner.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lab_gc_sweeps', function (Blueprint $table): void {
            $table->id();
            // dry-run | daily | manual | urgent
            $table->string('mode', 16)->index();
            // running | ok | partial | failed
            $table->string('status', 16);
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('disk_free_before')->nullable();
            $table->unsignedBigInteger('disk_free_after')->nullable();
            $table->unsignedBigInteger('disk_total')->nullable();
            $table->unsignedBigInteger('freed_bytes')->default(0);
            $table->string('actor', 191)->nullable();
            $table->longText('report');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_gc_sweeps');
    }
};
