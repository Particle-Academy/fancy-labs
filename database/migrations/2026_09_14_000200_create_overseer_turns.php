<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Every step of an Overseer turn, as a row.
 *
 * ## Why rows, and not the run log
 *
 * The chat showed only the final reply: no thinking, no tool calls, nothing for
 * the seconds the turn took. The turn wrote its reply into a cache entry with an
 * hour's life, so there was nowhere to put the steps even if it had kept them.
 *
 * A row per step, polled by `seq`, survives a reload and costs one indexed read
 * per tick. Prism's run room works the same way for the same reason: a transient
 * channel shows the steps to whoever is watching and loses them for everyone
 * else, and this host's single PHP worker cannot hold a stream open anyway.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overseer_turns', function (Blueprint $table): void {
            $table->string('id', 40)->primary();
            $table->string('scope');
            // queued | running | done | failed
            $table->string('state')->default('queued');
            $table->text('message');
            $table->json('reference_ids')->nullable();
            $table->text('error')->nullable();
            // Set when a person starts a new conversation. The steps stay; they
            // are just no longer the current thread.
            $table->timestamp('retired_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['scope', 'retired_at']);
        });

        Schema::create('overseer_turn_steps', function (Blueprint $table): void {
            $table->id();
            $table->string('turn_id', 40);
            $table->unsignedInteger('seq');
            // user | reference | thinking | tool_call | tool_result | text | error
            $table->string('kind');
            $table->longText('body')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->unique(['turn_id', 'seq']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overseer_turn_steps');
        Schema::dropIfExists('overseer_turns');
    }
};
