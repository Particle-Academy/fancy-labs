<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per distinct lab error, and the [0L] issue it was filed as.
 *
 * Keyed by a FINGERPRINT of the error rather than by occurrence, so the same
 * failure across fifty lanes is one issue with a count, not fifty issues.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zero_learning_reports', function (Blueprint $table): void {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('source', 32);
            $table->string('title', 250);
            $table->unsignedInteger('issue_number')->nullable();
            $table->string('issue_url')->nullable();
            // filed | unfiled -- unfiled means GitHub refused or was unreachable,
            // and the DM carried the error instead.
            $table->string('state', 16);
            $table->text('filing_error')->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->unsignedInteger('uncommented')->default(0);
            $table->json('last_context')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at');
            $table->timestamp('last_commented_at')->nullable();
            $table->text('notify_result')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zero_learning_reports');
    }
};
