<?php

declare(strict_types=1);

namespace App\Lab\Feedback;

use Prism\Prism\Enums\FinishReason;
use RuntimeException;

/**
 * A build the provider ENDED with an error or output truncation.
 *
 * Prism can report a failure inside the stream -- an overloaded provider, a
 * rate limit it will not retry -- and end it there. The runners used to log
 * that event and carry on to judge an empty build, which read as "the agent did
 * not produce a workflow" and "no document was written": verdicts about the
 * tools, for a run the provider never let happen. Raised instead, it takes the
 * same path as any build that threw -- the lane fails with the error, and the
 * lab reports itself.
 */
final class LabBuildError extends RuntimeException
{
    /** Harness returns failed responses and emits RunFailed; it need not throw. */
    public static function assertProviderFinished(FinishReason $finish, ?int $maxOutputTokens = null, ?string $stopReason = null): void
    {
        if ($finish === FinishReason::Length) {
            $cap = $maxOutputTokens === null ? 'unknown' : (string) $maxOutputTokens;
            $reason = in_array($stopReason, ['max_tokens', 'model_context_window_exceeded'], true) ? '; stop_reason='.$stopReason : '';
            throw new self("Lab infrastructure failure: model output was truncated (finish_reason=length{$reason}; output cap={$cap} tokens per call, thinking included). No build verdict was produced.");
        }
        if (in_array($finish, [FinishReason::Error, FinishReason::Unknown, FinishReason::ContentFilter], true)) {
            throw self::fromStream('finish_reason', $finish->value);
        }
    }

    public static function fromStream(string $type, string $message): self
    {
        return new self("The model provider ended the build with an error ({$type}): {$message}");
    }

    public static function observer(string $reason): self
    {
        return new self('Lab infrastructure failure: flow tool observer: '.$reason.'. No build verdict was produced.');
    }
}
