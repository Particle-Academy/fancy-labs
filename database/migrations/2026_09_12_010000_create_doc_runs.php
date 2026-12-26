<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every run a brief has ever had, with the STACK it ran against.
 *
 * ## Why the stack is the point of this table
 *
 * A verdict with no record of which package versions produced it is
 * unattributable. "holy-sheet renders money as a raw decimal" is a finding;
 * "holy-sheet 2.1.1 renders money as a raw decimal, and 2.2.0 does not" is a
 * fix and a regression test. Without the versions, a history of outcomes is a
 * list of moods — you cannot tell a package that improved from a model that
 * got luckier, and you cannot tell either from a lab that changed underneath
 * both.
 *
 * ## It is captured at RUN time, and never authored
 *
 * The stack is not part of a brief and cannot be set when one is composed. A
 * brief says what to test; the stack records what was actually installed at the
 * moment it ran. Letting anyone type it would make it a claim rather than an
 * observation, and the whole reason to keep it is that it is not a claim.
 *
 * The Overseer can READ this and cannot write it, for the same reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('doc_runs', function (Blueprint $table): void {
            $table->id();

            // The brief this ran, by its addressable key: an authored id like
            // `quarterly-revenue-workbook`, or `draft-<n>` for a composed one.
            // Kept as a string so both kinds live in one history rather than
            // two that have to be merged at read time.
            $table->string('brief_key')->index();

            // Set only for a composed brief, and the reason deletion can
            // cascade. An authored brief lives in code and cannot be deleted.
            $table->unsignedBigInteger('draft_id')->nullable()->index();

            $table->string('run_id')->unique();
            $table->string('title');
            $table->string('kind');

            $table->string('state')->default('running');
            $table->string('structural_outcome')->nullable();
            $table->text('structural_reasoning')->nullable();
            $table->string('semantic_outcome')->nullable();
            $table->text('semantic_reasoning')->nullable();

            $table->json('observations')->nullable();
            $table->boolean('read_as_plain')->default(false);
            $table->text('read_back_error')->nullable();

            // Addressed by run + filename, matching the download route. Kept so
            // deleting a brief can delete the FILES it produced, not just the
            // rows that mention them.
            $table->string('artifact_run')->nullable();
            $table->string('artifact_name')->nullable();

            /**
             * What was installed when this ran. See the class docblock.
             */
            $table->json('stack')->nullable();

            // The steer, if a person added one. A steered run and an unsteered
            // one are different measurements and the history has to say which.
            $table->text('guidance')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doc_runs');
    }
};
