<?php

declare(strict_types=1);

namespace App\Lab;

use Illuminate\Support\Facades\Log;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * A tool call's arguments, read without crashing on a call the model botched.
 *
 * Since prism 0.152.0 `ToolCall::arguments()` THROWS when the model sent
 * arguments that cannot be used (not JSON, or not a map of named values), and
 * the stream still emits a `ToolCallEvent` for such a call. Every place that
 * narrates a tool call goes through here, so one bad call is recorded as
 * malformed rather than ending a lab run or a chat stream.
 *
 * The raw arguments are never echoed: they are exactly the text that could not
 * be read, and the reason Prism gives names only the tool.
 */
final class ToolCallArguments
{
    /**
     * Why the call's arguments are unusable, or null when they are fine. A
     * malformed call is logged here, once per read.
     */
    public static function failure(ToolCall $call): ?string
    {
        $failure = $call->argumentsFailure();

        if (! $failure instanceof PrismException) {
            return null;
        }

        Log::warning('lab.tool_call.malformed_arguments', [
            'tool' => $call->name,
            'tool_call_id' => $call->id,
            'reason' => $failure->getMessage(),
        ]);

        return $failure->getMessage();
    }

    /**
     * A run-log `tool_call` entry. Unchanged for a well-formed call; a malformed
     * one has no arguments, a flag and the reason.
     *
     * @return array<string, mixed>
     */
    public static function logEntry(ToolCall $call): array
    {
        $failure = self::failure($call);

        if ($failure === null) {
            return ['tool' => $call->name, 'arguments' => $call->arguments()];
        }

        return ['tool' => $call->name, 'arguments' => [], 'arguments_malformed' => true, 'reason' => $failure];
    }
}
