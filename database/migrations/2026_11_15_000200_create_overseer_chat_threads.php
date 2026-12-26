<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Overseer's conversation now lives in fancy-chat-php's thread log (owner,
 * 2026-11-15: "the overseer agent should be using the fancy chat so we have a
 * real dogfooded test"). Two lab tables sit beside it.
 *
 * - `overseer_chat_threads`: which fancy-chat thread is the Overseer's current
 *   conversation. A new conversation RETIRES the old thread rather than deleting
 *   it, because a thread is the record of how a test came to be worded.
 * - `overseer_tool_outputs`: what each tool call answered. The pinned
 *   fancy-chat-js carries only an `outputRef` on `tool.result`, so the output
 *   itself is kept here and the tool row fetches it on demand.
 *
 * The old `overseer_turns` / `overseer_turn_steps` tables stay: the live
 * conversation in them is imported into the first thread, and retired ones are
 * still the audit trail they always were.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overseer_chat_threads', function (Blueprint $table): void {
            $table->string('thread_id', 128)->primary();
            $table->string('scope');
            $table->timestamp('retired_at')->nullable();
            $table->timestamps();

            $table->index(['scope', 'retired_at']);
        });

        Schema::create('overseer_tool_outputs', function (Blueprint $table): void {
            $table->id();
            $table->string('thread_id', 128);
            $table->string('tool_call_id');
            $table->longText('output');
            $table->unsignedInteger('original_length');
            $table->boolean('truncated')->default(false);
            $table->timestamp('created_at')->nullable();

            $table->unique(['thread_id', 'tool_call_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overseer_tool_outputs');
        Schema::dropIfExists('overseer_chat_threads');
    }
};
