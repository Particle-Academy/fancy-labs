<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use App\Lab\Overseer\TurnSteps;
use FancyChat\FancyChat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Which fancy-chat thread is the Overseer's conversation.
 *
 * One current thread per scope. A new conversation RETIRES the current thread
 * and the harness's durable thread with it; nothing is deleted, because the
 * conversation is the record of how a test came to be worded.
 *
 * ## The conversation from before fancy-chat is carried over
 *
 * The first thread imports the live (unretired) conversation from
 * `overseer_turn_steps`, so the switch does not look like a fresh agent: the
 * harness still remembers it, and the person should still be able to read it.
 */
final class OverseerThreads
{
    public const SCOPE = 'overseer';

    public function __construct(private readonly FancyChat $chat) {}

    public function current(): string
    {
        $row = DB::table('overseer_chat_threads')->where('scope', self::SCOPE)->whereNull('retired_at')->orderByDesc('created_at')->first();

        return $row === null ? $this->open(importLegacy: true) : (string) $row->thread_id;
    }

    /** Whether this is one of the Overseer's threads, current or retired. */
    public function exists(string $threadId): bool
    {
        return DB::table('overseer_chat_threads')->where('thread_id', $threadId)->exists();
    }

    public function isCurrent(string $threadId): bool
    {
        return DB::table('overseer_chat_threads')->where('thread_id', $threadId)->whereNull('retired_at')->exists();
    }

    /** Retire the current thread and start another. */
    public function startOver(): string
    {
        DB::table('overseer_chat_threads')->where('scope', self::SCOPE)->whereNull('retired_at')->update(['retired_at' => now(), 'updated_at' => now()]);
        DB::table('overseer_turns')->where('scope', self::SCOPE)->whereNull('retired_at')->update(['retired_at' => now(), 'updated_at' => now()]);

        return $this->open(importLegacy: false);
    }

    private function open(bool $importLegacy): string
    {
        $threadId = 'overseer-'.Str::lower((string) Str::ulid());
        DB::table('overseer_chat_threads')->insert([
            'thread_id' => $threadId,
            'scope' => self::SCOPE,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($importLegacy) {
            $this->importLegacy($threadId);
        }

        return $threadId;
    }

    /**
     * The old step rows, as settled turns in the new log. Server-side appends:
     * the person's messages carry the owner as a human actor, and everything the
     * Overseer did carries the agent.
     */
    private function importLegacy(string $threadId): void
    {
        try {
            $steps = (new TurnSteps)->conversation(self::SCOPE);
        } catch (Throwable) {
            return;
        }

        $owner = LabChatActor::owner();
        $agent = ['kind' => 'agent', 'id' => (string) config('fancy-chat.agent.id', 'overseer')];
        $turn = null;
        $n = 0;

        foreach ($steps as $step) {
            $n++;
            $turnId = 'legacy_'.preg_replace('/[^A-Za-z0-9]/', '', (string) $step['turn_id']);
            $data = $step['data'] ?? [];

            if ($turnId !== $turn) {
                if ($turn !== null) {
                    $this->chat->append($threadId, ['type' => 'turn.settled', 'turnId' => $turn, 'data' => ['turnId' => $turn, 'action' => 'finish']]);
                }
                $turn = $turnId;
                if ($step['kind'] === TurnSteps::USER && $owner !== null) {
                    $parts = [['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => (string) ($step['body'] ?? '')]];
                    foreach ((array) ($data['reference_ids'] ?? []) as $i => $ref) {
                        $parts[] = ['id' => "img{$i}", 'kind' => 'image', 'ref' => OverseerBackend::REFERENCE_REF.(int) $ref, 'alt' => 'Reference #'.(int) $ref];
                    }
                    $this->chat->append($threadId, ['type' => 'message.created', 'actor' => $owner, 'data' => ['message' => [
                        'id' => "m_{$turnId}", 'role' => 'user', 'parts' => $parts, 'delivery' => 'delivered',
                    ]]]);
                }
                $this->chat->append($threadId, ['type' => 'turn.started', 'turnId' => $turnId, 'data' => ['turnId' => $turnId]]);
                $this->chat->append($threadId, ['type' => 'turn.transition', 'turnId' => $turnId, 'data' => ['turnId' => $turnId, 'action' => 'start']]);
                if ($step['kind'] === TurnSteps::USER) {
                    continue;
                }
            }

            $event = match ($step['kind']) {
                TurnSteps::THINKING => [
                    ['type' => 'thinking.delta', 'runId' => "{$turnId}:t{$n}", 'data' => ['text' => (string) $step['body']]],
                    ['type' => 'thinking.completed', 'runId' => "{$turnId}:t{$n}", 'data' => []],
                ],
                TurnSteps::TEXT, TurnSteps::REFERENCE, TurnSteps::ERROR => [['type' => 'message.created', 'data' => ['message' => [
                    'id' => "a_{$turnId}_{$n}", 'role' => 'assistant',
                    'parts' => [['id' => 'p', 'kind' => 'text', 'format' => $step['kind'] === TurnSteps::ERROR ? 'plain' : 'markdown', 'text' => match ($step['kind']) {
                        TurnSteps::REFERENCE => 'Reference #'.(int) ($data['reference_id'] ?? 0)." described:\n\n".$step['body'],
                        default => (string) $step['body'],
                    }]],
                ]]]],
                TurnSteps::TOOL_CALL => [['type' => 'tool.called', 'data' => [
                    'toolCallId' => "legacy:{$data['id']}", 'name' => (string) ($data['name'] ?? 'tool'), 'args' => (array) ($data['arguments'] ?? []) ?: new \stdClass,
                ]]],
                TurnSteps::TOOL_RESULT => (function () use ($threadId, $data): array {
                    $id = 'legacy:'.($data['tool_call_id'] ?? '');
                    $this->storeLegacyOutput($threadId, $id, $data);

                    return [['type' => 'tool.result', 'data' => [
                        'toolCallId' => $id, 'outcome' => ($data['success'] ?? true) === false ? 'failure' : 'ok',
                        'outputRef' => ToolOutputs::REF_PREFIX.$id, 'truncated' => (bool) ($data['truncated'] ?? false),
                    ]]];
                })(),
                default => [],
            };

            foreach ($event as $e) {
                try {
                    $this->chat->append($threadId, [...$e, 'actor' => $agent, 'turnId' => $turnId]);
                } catch (Throwable) {
                    // A step the contract refuses is skipped, never the whole history.
                }
            }
        }

        if ($turn !== null) {
            $this->chat->append($threadId, ['type' => 'turn.settled', 'turnId' => $turn, 'data' => ['turnId' => $turn, 'action' => 'finish']]);
        }
    }

    /** @param  array<string, mixed>  $data */
    private function storeLegacyOutput(string $threadId, string $id, array $data): void
    {
        DB::table('overseer_tool_outputs')->updateOrInsert(['thread_id' => $threadId, 'tool_call_id' => $id], [
            'output' => (string) ($data['error'] ?? $data['result'] ?? ''),
            'original_length' => (int) ($data['original_length'] ?? mb_strlen((string) ($data['result'] ?? ''))),
            'truncated' => (bool) ($data['truncated'] ?? false),
            'created_at' => now(),
        ]);
    }
}
