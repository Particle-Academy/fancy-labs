<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use Illuminate\Support\Facades\DB;

/**
 * What each Overseer tool call answered, kept beside the chat log.
 *
 * A result is evidence of what the Overseer was told, so it is kept rather than
 * summarised, and a tool row shows it on demand. The pinned fancy-chat-js
 * carries only an `outputRef` on `tool.result`, which is why it lives here.
 *
 * ## Nothing is redacted, and that is a decision about the tools
 *
 * Every tool the Overseer holds reads the lab's own tables and registries
 * (tests, runs, kinds, writers, references); none reads the environment, config
 * or a file path. A tool that could return a secret must not be given to the
 * `overseer` mode without adding redaction here first.
 */
final class ToolOutputs
{
    /** A list of sixty runs does not need to be stored twice in full to be read. */
    public const LIMIT = 4000;

    public const REF_PREFIX = 'overseer-tool:';

    /** @return array{ref: string, truncated: bool} */
    public function store(string $threadId, string $toolCallId, string $output): array
    {
        $length = mb_strlen($output);
        $truncated = $length > self::LIMIT;

        DB::table('overseer_tool_outputs')->updateOrInsert(
            ['thread_id' => $threadId, 'tool_call_id' => $toolCallId],
            [
                'output' => $truncated ? mb_substr($output, 0, self::LIMIT) : $output,
                'original_length' => $length,
                'truncated' => $truncated,
                'created_at' => now(),
            ],
        );

        return ['ref' => self::REF_PREFIX.$toolCallId, 'truncated' => $truncated];
    }

    /** @return array{output: string, truncated: bool, originalLength: int}|null */
    public function find(string $threadId, string $toolCallId): ?array
    {
        $row = DB::table('overseer_tool_outputs')->where('thread_id', $threadId)->where('tool_call_id', $toolCallId)->first();

        return $row === null ? null : [
            'output' => (string) $row->output,
            'truncated' => (bool) $row->truncated,
            'originalLength' => (int) $row->original_length,
        ];
    }
}
