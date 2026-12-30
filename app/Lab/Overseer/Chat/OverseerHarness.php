<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\ValueObjects\Media\Image;

/**
 * The one seam between the Overseer's chat and Prism Harness.
 *
 * The backend never names the harness directly, so a test can script the
 * stream (including an approval pause, which no real Overseer tool asks for
 * today) without a model, and so the lab's adapter is one class to delete when
 * particle-academy/fancy-chat-prism-php ships.
 */
interface OverseerHarness
{
    /**
     * Run one Overseer turn and yield Prism's core stream events as they happen.
     *
     * @param  list<Image>  $images
     * @return iterable<StreamEvent>
     */
    public function stream(string $prompt, array $images): iterable;

    /**
     * Answer the harness's pending tool approvals together (Prism denies any
     * call it has no answer for), then continue the run.
     *
     * The resumed reply's ending is required just as it is on a stream. A
     * consumer must treat missing ending metadata as Unknown, never success.
     *
     * @param  array<string, bool>  $decisions  harness approval id => approved
     * @return array{text: string, finishReason: FinishReason, pending: list<array{approvalId: string, toolCallId: string, name: string, arguments: array<string, mixed>, argumentsMalformed?: bool}>}
     */
    public function decide(array $decisions): array;

    /** Retire the harness's durable thread, so a new chat thread starts a fresh agent. */
    public function newConversation(): void;
}
