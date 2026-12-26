<?php

declare(strict_types=1);

namespace App\Lab\Overseer;

use Illuminate\Support\Facades\DB;

/**
 * The steps of Overseer turns, one row each, read by cursor.
 *
 * A turn has one writer at a time (the web request writes the person's message,
 * then the queued job writes everything after it), so `seq` is simply the next
 * number in the turn.
 */
final class TurnSteps
{
    public const USER = 'user';

    public const REFERENCE = 'reference';

    public const THINKING = 'thinking';

    public const TOOL_CALL = 'tool_call';

    public const TOOL_RESULT = 'tool_result';

    public const TEXT = 'text';

    public const ERROR = 'error';

    /** A tool that needs a person's approval paused the turn. */
    public const APPROVAL_REQUEST = 'approval_request';

    /** A provider-side tool (web search and the like), which never arrives as a tool call. */
    public const PROVIDER_TOOL = 'provider_tool';

    /** How the turn ended: finish reason, tokens, and whether it was cut off. */
    public const END = 'end';

    /**
     * How much of a tool result is kept. A result is evidence of what the
     * Overseer was told, so it is kept rather than summarised — but a list of
     * sixty runs does not need to be stored twice in full to be read.
     *
     * ## Nothing is redacted, and that is a decision about the tools
     *
     * Tool arguments and results are shown to whoever opens the chat. Every tool
     * the Overseer holds reads the lab's own tables and registries (tests, runs,
     * kinds, writers, references); none reads the environment, config or a file
     * path. A tool that could return a secret must not be given to this mode
     * without adding redaction here first.
     */
    public const RESULT_LIMIT = 4000;

    /** @param array<string,mixed>|null $data */
    public function append(string $turnId, string $kind, ?string $body = null, ?array $data = null): array
    {
        $seq = (int) DB::table('overseer_turn_steps')->where('turn_id', $turnId)->max('seq') + 1;

        DB::table('overseer_turn_steps')->insert([
            'turn_id' => $turnId,
            'seq' => $seq,
            'kind' => $kind,
            'body' => $body,
            'data' => $data === null ? null : json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'created_at' => now(),
        ]);

        return ['turn_id' => $turnId, 'seq' => $seq, 'kind' => $kind, 'body' => $body, 'data' => $data];
    }

    /**
     * A turn's steps after a cursor.
     *
     * @return list<array<string,mixed>>
     */
    public function after(string $turnId, int $seq = 0): array
    {
        return DB::table('overseer_turn_steps')
            ->where('turn_id', $turnId)
            ->where('seq', '>', $seq)
            ->orderBy('seq')
            ->get()
            ->map(self::shape(...))
            ->all();
    }

    /**
     * Every step of the current conversation, in order.
     *
     * @return list<array<string,mixed>>
     */
    public function conversation(string $scope): array
    {
        return DB::table('overseer_turn_steps as s')
            ->join('overseer_turns as t', 't.id', '=', 's.turn_id')
            ->where('t.scope', $scope)
            ->whereNull('t.retired_at')
            ->orderBy('t.created_at')
            ->orderBy('s.seq')
            ->select('s.*')
            ->get()
            ->map(self::shape(...))
            ->all();
    }

    /** @return array<string,mixed> */
    private static function shape(object $r): array
    {
        return [
            'turn_id' => $r->turn_id,
            'seq' => (int) $r->seq,
            'kind' => $r->kind,
            'body' => $r->body,
            'data' => $r->data === null ? null : json_decode((string) $r->data, true),
            'at' => $r->created_at,
        ];
    }
}
