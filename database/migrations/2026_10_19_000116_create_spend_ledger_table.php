<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every model call the document-builder project makes, with what it cost.
 *
 * The owner set a hard budget ($15 a session, <= $1 per document on sonnet), so
 * spend is a recorded fact, not an estimate: the cost is computed from the tokens
 * the provider reported and STORED at the time, so a later price change never
 * rewrites what a run cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('spend_ledger', function (Blueprint $table): void {
            $table->id();
            $table->string('session', 64)->index();
            // build | preview | review | improve | probe
            $table->string('purpose', 32);
            $table->string('model', 96);
            // What it was for: a test slug, an artifact name, a pass id.
            $table->string('subject', 191)->nullable();
            $table->json('usage');
            // NULL = the model had no price: unpriced, never free.
            $table->decimal('cost_usd', 12, 6)->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spend_ledger');
    }
};
