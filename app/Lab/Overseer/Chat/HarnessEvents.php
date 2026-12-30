<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use App\Lab\Feedback\GhIssueTracker;
use App\Lab\Feedback\LabBuildError;
use App\Lab\ProviderFinish;
use App\Lab\ToolCallArguments;
use Closure;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\CitationEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\ProviderToolEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\StreamEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\ValueObjects\ToolCall;

/**
 * Prism Harness's core stream events, as fancy-chat's neutral events.
 *
 * ## The lab's stand-in for fancy-chat-prism-php
 *
 * This is the adapter that particle-academy/fancy-chat-prism-php will own. It is
 * kept small and in one file so that swapping it out is deleting it.
 *
 * ## What maps to what
 *
 * | Prism                        | fancy-chat                                              |
 * |------------------------------|---------------------------------------------------------|
 * | ThinkingEvent / Complete     | thinking.started / delta / completed, one run per block |
 * | TextDeltaEvent / Complete    | message.created + part.started / delta / completed      |
 * | ToolCallEvent                | tool.called                                             |
 * | ToolResultEvent              | tool.result, output kept in overseer_tool_outputs       |
 * | ProviderToolEvent            | tool.called, then tool.result once it settles           |
 * | ToolApprovalRequestEvent     | approval.requested (the turn parks when the stream ends)|
 * | ErrorEvent                   | an assistant message naming the error                   |
 * | StreamEndEvent               | usage, plus failure/cut-off notices                     |
 * | CitationEvent                | metadata only; text remains in its current block        |
 *
 * ## One block per thinking step, not one per turn
 *
 * The projection merges thinking by run. The old chat showed each thinking step
 * in order between the tool calls, so each block gets its own run id.
 *
 * ## Deltas are coalesced
 *
 * A delta per token is a database write per token on a host with one PHP worker,
 * for a chat that polls every few seconds. Deltas are held and written when
 * enough text has gathered, a little time has passed, or anything else happens
 * first (so the order in the thread is the order it happened in).
 */
final class HarnessEvents
{
    /** How much text, or how long, a delta is held before it is written. */
    public const FLUSH_CHARS = 400;

    public const FLUSH_MS = 750;

    /** A harness approval id, prefixed so it cannot collide with another backend's. */
    public const APPROVAL_PREFIX = 'ovs_';

    private int $blocks = 0;

    private ?LabBuildError $streamFailure = null;

    private FinishReason $lastFinish = FinishReason::Unknown;

    /** @var array<string, array{runId: string, held: string, at: int}> thinking by Prism reasoning id */
    private array $thinking = [];

    /** @var array<string, array{messageId: string, held: string, at: int, started: bool}> text by Prism message id */
    private array $text = [];

    /** @var array<string, string> provider-tool item id => tool call id, still running */
    private array $providerTools = [];

    /** @var list<string> */
    private array $approvals = [];

    private Closure $clock;

    public function __construct(
        private readonly string $threadId,
        private readonly string $turnId,
        private readonly ToolOutputs $outputs = new ToolOutputs,
        ?Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): int => (int) (microtime(true) * 1000);
    }

    /** Whether the stream asked a person to approve something, so the turn must park. */
    public function awaitingApproval(): bool
    {
        return $this->approvals !== [];
    }

    /** Surfaced after draining so the SDK settles usage before the turn fails. */
    public function failure(): ?LabBuildError
    {
        return $this->streamFailure;
    }

    /** Resolve the final end only after the runtime has finished continuing. */
    public function finish(): array
    {
        $out = $this->flush();
        if (! ProviderFinish::canJudge($this->lastFinish)) {
            array_push($out, ...$this->error('finish_reason', $this->lastFinish->value));
        }

        return $out;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function map(StreamEvent $event): array
    {
        return match (true) {
            $event instanceof ThinkingEvent => $this->thinkingDelta($event->reasoningId, $event->delta),
            $event instanceof ThinkingCompleteEvent => $this->closeThinking($event->reasoningId, $event->summary),
            $event instanceof TextDeltaEvent => $this->textDelta($event->messageId, $event->delta),
            $event instanceof TextCompleteEvent => $this->closeText($event->messageId),
            $event instanceof ToolCallEvent => [...$this->flush(), $this->toolCalledEvent($event->toolCall)],
            $event instanceof ToolResultEvent => [...$this->flush(), $this->toolResult($event)],
            $event instanceof ProviderToolEvent => [...$this->flush(), ...$this->providerTool($event)],
            $event instanceof ToolApprovalRequestEvent => [...$this->flush(), $this->approvalEvent($event)],
            $event instanceof ErrorEvent => [...$this->flush(), ...$this->error($event->errorType, $event->message)],
            $event instanceof StreamEndEvent => [...$this->flush(), ...$this->end($event)],
            $event instanceof CitationEvent => [],
            default => [],
        };
    }

    /**
     * Everything still held. A stream can end without its complete events.
     *
     * @return list<array<string, mixed>>
     */
    public function flush(): array
    {
        $out = [];
        foreach (array_keys($this->thinking) as $id) {
            array_push($out, ...$this->closeThinking($id, null));
        }
        foreach (array_keys($this->text) as $id) {
            array_push($out, ...$this->closeText($id));
        }

        return $out;
    }

    /**
     * A whole message, for text that did not stream (an approval resume, a reference description).
     *
     * @param  list<array<string, mixed>>  $parts
     * @return array<string, mixed>
     */
    public function message(array $parts, string $suffix = ''): array
    {
        $this->blocks++;

        return ['type' => 'message.created', 'runId' => $this->runId(), 'data' => ['message' => [
            'id' => "a_{$this->turnId}_{$this->blocks}{$suffix}",
            'role' => 'assistant',
            'parts' => $parts,
        ]]];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    public function approval(string $harnessId, string $toolCallId, string $name, array $arguments, bool $argumentsMalformed = false): array
    {
        $this->approvals[] = $harnessId;

        $summary = 'The Overseer stopped before this call and is waiting for you. Nothing runs until you decide.';
        if ($argumentsMalformed) {
            $summary .= ' The model sent arguments that could not be read, so none are shown.';
        }

        return ['type' => 'approval.requested', 'runId' => $this->runId(), 'data' => ['approval' => [
            'approvalId' => self::APPROVAL_PREFIX.$harnessId,
            'toolCallId' => $toolCallId,
            'title' => "Let the Overseer run {$name}?",
            'summary' => $summary,
            'preview' => [[
                'id' => 'args',
                'kind' => 'code',
                'language' => 'json',
                'code' => (string) json_encode($arguments, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ]],
            'options' => [
                ['id' => 'allow', 'kind' => 'allow-once', 'label' => 'Run it'],
                ['id' => 'deny', 'kind' => 'reject-once', 'label' => 'Do not run it'],
            ],
            ...$argumentsMalformed ? ['argsMalformed' => true] : [],
        ]]];
    }

    /**
     * A tool call, recorded as malformed rather than crashing the stream when
     * the model's arguments cannot be read (prism 0.152.0 throws on them).
     *
     * @return array<string, mixed>
     */
    private function toolCalledEvent(ToolCall $call): array
    {
        if (ToolCallArguments::failure($call) === null) {
            return $this->toolCalled($call->id, $call->name, $call->arguments());
        }

        $event = $this->toolCalled($call->id, $call->name, []);
        $event['data']['argsMalformed'] = true;

        return $event;
    }

    /** @return array<string, mixed> */
    private function approvalEvent(ToolApprovalRequestEvent $event): array
    {
        $call = $event->toolCall;
        $malformed = ToolCallArguments::failure($call) !== null;

        return $this->approval($event->approvalId, $call->id, $call->name, $malformed ? [] : $call->arguments(), $malformed);
    }

    /** @return list<array<string, mixed>> */
    private function thinkingDelta(string $id, string $delta): array
    {
        $out = [];
        if (! isset($this->thinking[$id])) {
            // Text written before this block belongs before it in the thread.
            $out = $this->flushText();
            $this->blocks++;
            $this->thinking[$id] = ['runId' => "{$this->turnId}:t{$this->blocks}", 'held' => '', 'at' => ($this->clock)()];
            $out[] = ['type' => 'thinking.started', 'runId' => $this->thinking[$id]['runId']];
        }
        $this->thinking[$id]['held'] .= $delta;
        if ($this->due($this->thinking[$id]['held'], $this->thinking[$id]['at'])) {
            array_push($out, ...$this->writeThinking($id));
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function writeThinking(string $id): array
    {
        $held = $this->thinking[$id]['held'];
        $this->thinking[$id]['held'] = '';
        $this->thinking[$id]['at'] = ($this->clock)();

        return $held === '' ? [] : [['type' => 'thinking.delta', 'runId' => $this->thinking[$id]['runId'], 'data' => ['text' => $held]]];
    }

    /**
     * @param  array<mixed>|null  $summary
     * @return list<array<string, mixed>>
     */
    private function closeThinking(string $id, ?array $summary): array
    {
        if (! isset($this->thinking[$id])) {
            // A provider that returns only a summary still gets its thinking shown.
            $text = $summary === null ? '' : trim(implode("\n\n", array_filter(array_map(
                static fn (mixed $part): string => is_array($part) ? (string) ($part['text'] ?? '') : (string) $part,
                $summary,
            ))));
            if ($text === '') {
                return [];
            }
            $out = $this->thinkingDelta($id, $text);
        } else {
            $out = [];
        }
        array_push($out, ...$this->writeThinking($id));
        $out[] = ['type' => 'thinking.completed', 'runId' => $this->thinking[$id]['runId']];
        unset($this->thinking[$id]);

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function textDelta(string $id, string $delta): array
    {
        $out = [];
        if (! isset($this->text[$id])) {
            $this->blocks++;
            $this->text[$id] = ['messageId' => "a_{$this->turnId}_{$this->blocks}", 'held' => '', 'at' => ($this->clock)(), 'started' => false];
            $out[] = ['type' => 'message.created', 'runId' => $this->runId(), 'data' => ['message' => [
                'id' => $this->text[$id]['messageId'], 'role' => 'assistant', 'parts' => [],
            ]]];
        }
        $this->text[$id]['held'] .= $delta;
        if ($this->due($this->text[$id]['held'], $this->text[$id]['at'])) {
            array_push($out, ...$this->writeText($id));
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function writeText(string $id): array
    {
        $entry = $this->text[$id];
        $this->text[$id]['held'] = '';
        $this->text[$id]['at'] = ($this->clock)();
        if (! $entry['started']) {
            $this->text[$id]['started'] = true;

            return [['type' => 'part.started', 'runId' => $this->runId(), 'data' => ['messageId' => $entry['messageId'], 'part' => [
                'id' => 'p', 'kind' => 'text', 'format' => 'markdown', 'text' => $entry['held'],
            ]]]];
        }

        return $entry['held'] === '' ? [] : [['type' => 'part.delta', 'runId' => $this->runId(), 'data' => [
            'messageId' => $entry['messageId'], 'partId' => 'p', 'text' => $entry['held'],
        ]]];
    }

    /** @return list<array<string, mixed>> */
    private function closeText(string $id): array
    {
        if (! isset($this->text[$id])) {
            return [];
        }
        $out = $this->writeText($id);
        $out[] = ['type' => 'part.completed', 'runId' => $this->runId(), 'data' => ['messageId' => $this->text[$id]['messageId'], 'partId' => 'p']];
        unset($this->text[$id]);

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function flushText(): array
    {
        $out = [];
        foreach (array_keys($this->text) as $id) {
            array_push($out, ...$this->closeText($id));
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function toolCalled(string $id, string $name, array $arguments): array
    {
        return ['type' => 'tool.called', 'runId' => $this->runId(), 'data' => [
            'toolCallId' => $id, 'name' => $name, 'args' => $arguments === [] ? new \stdClass : $arguments,
        ]];
    }

    /** @return array<string, mixed> */
    private function toolResult(ToolResultEvent $event): array
    {
        $result = $event->toolResult->result;
        $text = $event->success
            ? (is_string($result) ? $result : (string) json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))
            : (string) ($event->error ?? $result);
        $ref = $this->outputs->store($this->threadId, $event->toolResult->toolCallId, $text);

        return ['type' => 'tool.result', 'runId' => $this->runId(), 'data' => [
            'toolCallId' => $event->toolResult->toolCallId,
            'outcome' => $event->success ? 'ok' : 'failure',
            'outputRef' => $ref['ref'],
            // Said, not implied: a cut-off result read as the whole answer
            // misrepresents what the Overseer was told.
            'truncated' => $ref['truncated'],
        ]];
    }

    /** @return list<array<string, mixed>> A provider-side tool never arrives as a ToolCall/ToolResult pair. */
    private function providerTool(ProviderToolEvent $event): array
    {
        $out = [];
        $id = $this->providerTools[$event->itemId] ?? null;
        if ($id === null) {
            $id = "provider_{$this->turnId}_{$event->itemId}";
            $this->providerTools[$event->itemId] = $id;
            $out[] = $this->toolCalled($id, $event->toolType, is_array($event->data) ? $event->data : []);
        }
        $settled = match (strtolower($event->status)) {
            'completed', 'complete', 'done', 'succeeded' => 'ok',
            'failed', 'error' => 'failure',
            default => null,
        };
        if ($settled !== null) {
            $ref = $this->outputs->store($this->threadId, $id, (string) json_encode($event->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            $out[] = ['type' => 'tool.result', 'runId' => $this->runId(), 'data' => [
                'toolCallId' => $id, 'outcome' => $settled, 'outputRef' => $ref['ref'], 'truncated' => $ref['truncated'],
            ]];
            unset($this->providerTools[$event->itemId]);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function end(StreamEndEvent $event): array
    {
        $out = [];
        $this->lastFinish = $event->finishReason;
        if ($event->usage !== null) {
            $out[] = ['type' => 'usage', 'runId' => $this->runId(), 'data' => [
                'inputTokens' => $event->usage->promptTokens,
                'outputTokens' => $event->usage->completionTokens,
            ]];
        }
        if ($event->finishReason === FinishReason::Pause) {
            return $out;
        }
        if (! ProviderFinish::canJudge($event->finishReason)) {
            $reason = $event->finishReason === FinishReason::Length
                ? 'length (reached its token limit; ask it to carry on)'
                : $event->finishReason->value;

            return [...$out, ...$this->error('finish_reason', $reason)];
        }
        // A turn that stopped at its step ceiling while still calling tools, or
        // reads like a short answer unless the chat says so.
        // An approval pause also ends on ToolCalls, and is not a cut-off.
        $cutOff = $event->finishReason === FinishReason::ToolCalls && $this->approvals === [];
        if ($cutOff) {
            $out[] = $this->notice('cut-off', 'The Overseer stopped before it finished: it reached its step limit. Ask it to carry on.');
        }

        return $out;
    }

    /** Keep the first terminal failure and show one notice, even when an error also has an end event. */
    private function error(string $type, string $message): array
    {
        if ($this->streamFailure !== null) {
            return [];
        }
        $this->streamFailure = LabBuildError::fromStream($type, $message);
        $repositoryNotice = trim((string) config('flabs.issue_repo', '')) === '' ? ' '.GhIssueTracker::NOT_CONFIGURED : '';

        return [$this->notice('error', 'The Overseer hit an error: '.$message.$repositoryNotice)];
    }

    /** @return array<string, mixed> */
    public function notice(string $kind, string $text): array
    {
        return $this->message([['id' => 'p', 'kind' => 'text', 'format' => 'plain', 'text' => $text]], "_{$kind}");
    }

    private function due(string $held, int $since): bool
    {
        return mb_strlen($held) >= self::FLUSH_CHARS || (($this->clock)() - $since) >= self::FLUSH_MS;
    }

    private function runId(): string
    {
        return "r_{$this->turnId}";
    }
}
