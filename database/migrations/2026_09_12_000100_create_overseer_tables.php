<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Overseer's two tables: drafted briefs, and the images that inspired them.
 *
 * ## Why a draft is frozen rather than edited
 *
 * A spec that can change after a trial started cannot be the thing the trial
 * was measured against. So an approved draft is immutable and a change becomes
 * a NEW REVISION that supersedes it — the digest is over the canonical spec,
 * and a run records the digest it ran against. A lane cannot be judged against
 * a spec that moved underneath it.
 *
 * ## Why the image and its description are stored together
 *
 * The builder agents never see the image. They are handed the Overseer's
 * DESCRIPTION of it, which puts that description squarely in the trust path: a
 * poor description produces a poor document, and without the original beside it
 * that failure reads as a defect in the writer package. Keeping both lets a
 * human check the description was fair before approving anything built on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overseer_references', function (Blueprint $table): void {
            $table->id();
            $table->string('path');
            $table->string('mime');
            $table->unsignedInteger('bytes');

            // Null until the description call returns; a paste is useful on the
            // page the instant it lands, and the description takes a model call.
            $table->text('description')->nullable();
            $table->text('description_error')->nullable();

            $table->timestamps();
        });

        Schema::create('overseer_drafts', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('kind');
            $table->text('brief');
            $table->text('structural');
            $table->text('semantic');

            // The reference descriptions folded into this draft, by id. Kept as
            // ids rather than copied text so the page can always show the image
            // a description came from.
            $table->json('reference_ids')->nullable();

            $table->string('status')->default('draft');
            $table->unsignedInteger('revision')->default(1);

            // sha256 over the canonical spec. An approved draft is immutable;
            // this is what a run echoes back to prove which spec it ran.
            $table->string('digest', 64);

            $table->foreignId('supersedes_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        // Where a bounded context window puts what leaves it.
        //
        // A window with nowhere to evict TO is what the harness calls the worst
        // available configuration: cheap window, agent blind to its own earlier
        // work. Bound in the same breath as `keep_recent`, never after.
        Schema::create('evicted_messages', function (Blueprint $table): void {
            $table->id();
            $table->string('scope')->index();
            $table->string('role');
            $table->longText('body');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('evicted_messages');
        Schema::dropIfExists('overseer_drafts');
        Schema::dropIfExists('overseer_references');
    }
};
