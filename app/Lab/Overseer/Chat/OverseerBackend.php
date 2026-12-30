<?php

declare(strict_types=1);

namespace App\Lab\Overseer\Chat;

use App\Jobs\ReportZeroLearningJob;
use App\Lab\Feedback\GhIssueTracker;
use App\Lab\Feedback\LabError;
use App\Lab\Overseer\ReferenceImages;
use FancyChat\Backend\AgentBackend;
use FancyChat\Backend\CancelOutcome;
use FancyChat\Backend\TurnInput;
use FancyChat\FancyChat;
use Illuminate\Support\Facades\DB;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\ValueObjects\Media\Image;
use Throwable;

/**
 * The Overseer as a fancy-chat agent backend.
 *
 * fancy-chat-php owns the log, the turn machine, the queue (`RunTurn`) and the
 * human-only decision routes. This class owns what the Overseer does with a
 * turn: describe the pasted references, run the harness, and translate its
 * stream ({@see HarnessEvents}).
 *
 * ## Anything that calls a model is on the queue
 *
 * fancy-chat's `RunTurn` job calls `start()`, so describing an image and the
 * turn itself both happen off the one PHP worker this host serves through.
 *
 * ## Approvals reach a person, never the agent
 *
 * A harness tool that needs approval becomes `approval.requested` and the turn
 * parks. fancy-chat-php accepts the decision from a human actor only, then
 * resumes the turn here, and only then is the harness told. No Overseer tool
 * asks for approval today (its mode gates nothing; a person approves tests on
 * the test's page), so this path is latent until one does.
 *
 * ## The Overseer breaking is the lab breaking
 *
 * A crash is posted to the chat as words, settled as a failed turn, and filed
 * as a [0L] -- exactly as the queued job this replaces did.
 */
final class OverseerBackend implements AgentBackend
{
    public const REFERENCE_REF = 'overseer-reference:';

    private OverseerHarness $harness;

    public function __construct(
        private readonly ToolOutputs $outputs = new ToolOutputs,
    ) {}

    public function start(TurnInput $input): iterable
    {
        // Resolved per turn: the queue worker builds it, and a test can rebind it.
        $this->harness = app(OverseerHarness::class);

        $events = new HarnessEvents($input->threadId, $input->turnId, $this->outputs);

        try {
            if ($input->kind === 'resume' && $input->approval !== null) {
                yield from $this->resumeApprovals($input, $events);
            } elseif ($input->kind === 'resume' && $input->question !== null) {
                yield from $this->run($events, $this->answerPrompt($input->question), []);
            } else {
                yield from $this->message($input, $events);
            }
        } catch (Throwable $e) {
            yield from $events->flush();
            if ($events->failure() !== $e) {
                $notice = trim((string) config('flabs.issue_repo', '')) === '' ? ' '.GhIssueTracker::NOT_CONFIGURED : '';
                yield $events->notice('error', 'The Overseer turn crashed: '.$e->getMessage().$notice);
            }
            $this->report($input, $e);
            yield ['type' => 'turn.settled', 'data' => ['action' => 'fail', 'reason' => 'overseer.crashed']];
        }
    }

    /** The harness has no way to stop a run in flight. Said, rather than pretended. */
    public function cancel(string $threadId, string $turnId, string $mode, int $confirmWaitMs): string
    {
        return CancelOutcome::UNSUPPORTED;
    }

    public function capabilities(): array
    {
        return ['steering' => false, 'cancel' => false, 'approvals' => true];
    }

    /** @return iterable<array<string, mixed>> */
    private function message(TurnInput $input, HarnessEvents $events): iterable
    {
        $text = [];
        $ids = [];
        foreach ($input->parts as $part) {
            if (($part['kind'] ?? null) === 'text') {
                $text[] = (string) ($part['text'] ?? '');
            } elseif (($part['kind'] ?? null) === 'image' && str_starts_with((string) ($part['ref'] ?? ''), self::REFERENCE_REF)) {
                $ids[] = (int) substr((string) $part['ref'], strlen(self::REFERENCE_REF));
            }
        }

        $prompt = trim(implode("\n\n", $text));
        $images = [];
        if ($ids !== []) {
            [$words, $images, $posts] = $this->references(array_values(array_unique($ids)), $events);
            yield from $posts;
            $prompt .= $words;
        }

        yield from $this->run($events, $prompt, $images);
    }

    /**
     * @param  list<Image>  $images
     * @return iterable<array<string, mixed>>
     */
    private function run(HarnessEvents $events, string $prompt, array $images): iterable
    {
        foreach ($this->harness->stream($prompt, $images) as $event) {
            yield from $events->map($event);
        }
        yield from $events->finish();

        if ($events->failure() !== null) {
            throw $events->failure();
        }

        if ($events->awaitingApproval()) {
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        }
    }

    /**
     * Every approval this turn parked on is answered together: answering one at
     * a time would let Prism deny the rest before anyone was asked.
     *
     * @return iterable<array<string, mixed>>
     */
    private function resumeApprovals(TurnInput $input, HarnessEvents $events): iterable
    {
        $decisions = [];
        foreach (app(FancyChat::class)->snapshot($input->threadId)['approvals'] as $approval) {
            $id = (string) ($approval['approvalId'] ?? '');
            if (($approval['turnId'] ?? null) !== $input->turnId || ! str_starts_with($id, HarnessEvents::APPROVAL_PREFIX)) {
                continue;
            }
            $state = (string) ($approval['state'] ?? '');
            if (in_array($state, ['approved', 'edited', 'applied'], true)) {
                $decisions[substr($id, strlen(HarnessEvents::APPROVAL_PREFIX))] = true;
            } elseif (in_array($state, ['rejected', 'withdrawn', 'expired', 'apply-failed'], true)) {
                $decisions[substr($id, strlen(HarnessEvents::APPROVAL_PREFIX))] = false;
            }
        }

        if ($decisions === []) {
            return;
        }

        $result = $this->harness->decide($decisions);
        if (trim($result['text']) !== '') {
            yield $events->message([['id' => 'p', 'kind' => 'text', 'format' => 'markdown', 'text' => $result['text']]]);
        }
        foreach ($result['pending'] as $p) {
            yield $events->approval($p['approvalId'], $p['toolCallId'], $p['name'], $p['arguments'], (bool) ($p['argumentsMalformed'] ?? false));
        }
        // send() has already drained. Reuse the streamed ending, failure and
        // cut-off notices instead of treating every resumed reply as success.
        yield from $events->map(new StreamEndEvent('approval-resume', time(), $result['finishReason'] ?? FinishReason::Unknown));
        yield from $events->finish();
        if ($events->failure() !== null) {
            throw $events->failure();
        }
        if ($events->awaitingApproval()) {
            yield ['type' => 'turn.transition', 'data' => ['action' => 'park']];
        }
    }

    /** @param  array<string, mixed>  $question */
    private function answerPrompt(array $question): string
    {
        $lines = ['[The person answered your question: '.($question['prompt'] ?? '').']'];
        foreach ((array) ($question['values'] ?? []) as $field => $value) {
            $lines[] = "{$field}: ".(is_scalar($value) ? (string) $value : (string) json_encode($value));
        }
        foreach ((array) ($question['notes'] ?? []) as $field => $note) {
            $lines[] = "note on {$field}: {$note}";
        }

        return implode("\n", $lines);
    }

    /**
     * Describe each attached image, post each description, and return the words
     * and the images the Overseer receives.
     *
     * The owner's ruling, unchanged: the Overseer SEES the image; builders get
     * the words. An image whose description failed is still attached, and the
     * chat says the builders have nothing for it.
     *
     * @param  list<int>  $ids
     * @return array{0: string, 1: list<Image>, 2: list<array<string, mixed>>}
     */
    private function references(array $ids, HarnessEvents $events): array
    {
        $references = new ReferenceImages;
        $described = [];
        $images = [];
        $posts = [];

        foreach ($ids as $id) {
            $row = DB::table('overseer_references')->find($id);
            if ($row === null) {
                $posts[] = $events->notice("ref{$id}", "Reference #{$id} does not exist, so it was not sent.");

                continue;
            }

            $references->describe($id);
            $row = DB::table('overseer_references')->find($id);
            $bytes = is_file((string) $row->path) ? (string) file_get_contents((string) $row->path) : '';
            if ($bytes !== '') {
                // Base64, not a path: the harness refuses media by reference.
                $images[] = Image::fromBase64(base64_encode($bytes), (string) $row->mime);
            }

            $image = ['id' => 'img', 'kind' => 'image', 'ref' => self::REFERENCE_REF.$id, 'alt' => "Reference #{$id}"];
            if ($row->description === null) {
                $posts[] = $events->message([[
                    'id' => 'card', 'kind' => 'card', 'cardType' => 'x-flabs.reference', 'title' => "Reference #{$id} could not be described",
                    'body' => [$image, ['id' => 'why', 'kind' => 'text', 'format' => 'plain', 'text' => 'The builders have nothing for this image: '.($row->description_error ?? 'unknown')]],
                ]], "_ref{$id}");

                continue;
            }

            $posts[] = $events->message([[
                'id' => 'card', 'kind' => 'card', 'cardType' => 'x-flabs.reference', 'title' => "Reference #{$id} described",
                'body' => [
                    $image,
                    ['id' => 'note', 'kind' => 'text', 'format' => 'plain', 'text' => 'The builders receive these words, never the image.'],
                    ['id' => 'words', 'kind' => 'text', 'format' => 'markdown', 'text' => (string) $row->description],
                ],
            ]], "_ref{$id}");
            $described[] = "Reference #{$id}:\n".$row->description;
        }

        if ($described === [] && $images === []) {
            return ['', [], $posts];
        }

        $words = "\n\n[The person attached ".count($images).' reference image(s); they are attached to this message. '
            .'Below is the DESCRIPTION of each: the words a builder is given, because builders never see the image. '
            .'Check each description against its image before you rely on it, and cite references by id in reference_ids.]';

        return [$described === [] ? $words : $words."\n\n".implode("\n\n", $described), $images, $posts];
    }

    private function report(TurnInput $input, Throwable $e): void
    {
        if (! config('flabs.report_lab_errors', true)) {
            return;
        }

        try {
            $asked = trim(implode(' ', array_map(static fn (array $p): string => (string) ($p['text'] ?? ''), $input->parts)));
            ReportZeroLearningJob::dispatch(LabError::fromThrowable(LabError::SOURCE_OVERSEER, 'An Overseer turn crashed', $e, array_filter([
                'thread_id' => $input->threadId,
                'turn_id' => $input->turnId,
                'asked' => $asked === '' ? null : mb_substr($asked, 0, 300),
            ], static fn (mixed $v): bool => $v !== null)));
        } catch (Throwable) {
            // Nothing left to tell; the thread carries the error.
        }
    }
}
