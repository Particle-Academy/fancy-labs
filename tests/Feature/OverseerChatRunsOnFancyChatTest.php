<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Lab\Overseer\Chat\HarnessEvents;
use App\Lab\Overseer\Chat\OverseerHarness;
use App\Lab\Overseer\Chat\PrismOverseerHarness;
use App\Lab\Overseer\TurnSteps;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Prism\Prism\Enums\Citations\CitationSourceType;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Streaming\Events\CitationEvent;
use Prism\Prism\Streaming\Events\ErrorEvent;
use Prism\Prism\Streaming\Events\StreamEndEvent;
use Prism\Prism\Streaming\Events\TextCompleteEvent;
use Prism\Prism\Streaming\Events\TextDeltaEvent;
use Prism\Prism\Streaming\Events\ThinkingCompleteEvent;
use Prism\Prism\Streaming\Events\ThinkingEvent;
use Prism\Prism\Streaming\Events\ToolApprovalRequestEvent;
use Prism\Prism\Streaming\Events\ToolCallEvent;
use Prism\Prism\Streaming\Events\ToolResultEvent;
use Prism\Prism\Testing\TextResponseFake;
use Prism\Prism\ValueObjects\Citation;
use Prism\Prism\ValueObjects\Media\Image;
use Prism\Prism\ValueObjects\Messages\UserMessage;
use Prism\Prism\ValueObjects\ToolCall;
use Prism\Prism\ValueObjects\ToolResult;
use Prism\Prism\ValueObjects\Usage;
use RuntimeException;
use Tests\TestCase;

/**
 * The Overseer's chat runs on the Fancy agent chat framework: fancy-chat-php's
 * routes, log and turn machine, with the Overseer as its backend.
 *
 * Owner, 2026-11-15: "the overseer agent should be using the fancy chat so we
 * have a real dogfooded test." Every capability the old step-row chat had is
 * pinned here against the new wire: every step posted in order, a cut-off turn
 * said so, the image seen by the Overseer and described for the builders, a
 * crash posted and settled, a fresh conversation that retires the old one --
 * plus the approval path, which only a human can decide.
 *
 * The queue is `sync` in tests, so a send runs its turn inside the request,
 * exactly as fancy-chat's `RunTurn` job does on the worker.
 */
final class OverseerChatRunsOnFancyChatTest extends TestCase
{
    use RefreshDatabase;

    /** A 1x1 PNG. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var list<array{prompt: string, images: list<Image>}> */
    private array $streamed = [];

    /** @var list<array<string, bool>> */
    private array $decided = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['council.owners' => ['owner@example.test'], 'flabs.report_lab_errors' => false]);
    }

    public function test_a_message_streams_every_step_into_the_thread_in_order(): void
    {
        $this->script(fn (): iterable => [
            new ThinkingEvent('e1', time(), 'Which lab ', 'r1'),
            new ThinkingEvent('e2', time(), 'is this for?', 'r1'),
            new ThinkingCompleteEvent('e3', time(), 'r1'),
            new TextDeltaEvent('e4', time(), 'Drafting it now.', 'm1'),
            new ToolCallEvent('e5', time(), new ToolCall('call-1', 'draft_document_test', ['title' => 'A workbook']), 'm1'),
            new ToolResultEvent('e6', time(), new ToolResult('call-1', 'draft_document_test', ['title' => 'A workbook'], str_repeat('x', 4010)), 'm1'),
            new TextDeltaEvent('e7', time(), 'Done, **review it** at /tests/1.', 'm2'),
            new TextCompleteEvent('e8', time(), 'm2'),
            new StreamEndEvent('e9', time(), FinishReason::Stop, new Usage(1200, 340)),
        ]);

        $thread = $this->thread();
        $this->send($thread, 'push the deck writer')->assertCreated()->assertJsonPath('delivery', 'sent');

        $events = $this->events($thread);
        $this->assertNotContains('x-fancy-chat.refused', array_column($events, 'type'), 'The server refused one of the adapter\'s events: '.json_encode(array_values(array_filter($events, fn ($e) => $e['type'] === 'x-fancy-chat.refused'))));

        $state = $this->state($thread);

        // The order the person sees is the order it happened in.
        $this->assertSame(['message', 'thinking', 'message', 'tool', 'message'], array_column($state['order'], 'kind'));
        $this->assertSame('Which lab is this for?', $state['thinking'][0]['text']);
        $this->assertFalse($state['thinking'][0]['live']);

        [$asked, $first, $reply] = $state['messages'];
        $this->assertSame('user', $asked['role']);
        $this->assertSame('human', $asked['author']['kind'], 'The person\'s message is a human\'s.');
        $this->assertSame('Drafting it now.', $first['parts'][0]['text']);
        $this->assertSame('Done, **review it** at /tests/1.', $reply['parts'][0]['text'], 'Markdown is kept as written; the chat renders it.');
        $this->assertSame('markdown', $reply['parts'][0]['format']);

        $tool = $state['tools'][0];
        $this->assertSame(['draft_document_test', ['title' => 'A workbook'], 'ok', true], [$tool['name'], $tool['args'], $tool['outcome'], $tool['truncated']]);

        // The result is evidence of what the Overseer was told: kept, and how
        // much was cut is a measurement rather than a label.
        $this->getJson("/lab/overseer/tool-output/{$thread}/call-1")
            ->assertOk()
            ->assertJsonPath('truncated', true)
            ->assertJsonPath('originalLength', 4010)
            ->assertJsonPath('output', str_repeat('x', 4000));

        $this->assertContains('usage', array_column($events, 'type'));
        $this->assertSame('settled', end($state['turns'])['state']);
        $this->assertSame('completed', end($state['turns'])['outcome']);
    }

    public function test_a_turn_cut_off_at_its_step_limit_says_so(): void
    {
        $this->script(fn (): iterable => [
            new TextDeltaEvent('e1', time(), 'Checking the runs.', 'm1'),
            new StreamEndEvent('e2', time(), FinishReason::ToolCalls),
        ]);

        $thread = $this->thread();
        $this->send($thread, 'what failed?')->assertCreated();

        $texts = $this->texts($thread);
        $this->assertStringContainsString('reached its step limit', end($texts), 'A cut-off turn reads as a short answer unless the chat says so.');
    }

    public function test_a_token_limited_turn_keeps_its_useful_notice_and_fails(): void
    {
        $this->script(fn (): iterable => [
            new TextDeltaEvent('text', time(), 'A partial answer.', 'message'),
            new StreamEndEvent('end', time(), FinishReason::Length, new Usage(100, 10)),
        ]);
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $texts = $this->texts($thread);
        $this->assertSame('A partial answer.', $texts[1], 'The received text stays visible before its failure notice.');
        $this->assertStringContainsString('token limit', end($texts));
        $this->assertStringContainsString('carry on', end($texts));
        $this->assertCount(3, $texts);
        $this->assertSame('failed', end($this->state($thread)['turns'])['outcome']);
    }

    public static function failedProviderStreams(): iterable
    {
        yield 'refused end' => [[new StreamEndEvent('e2', time(), FinishReason::Refusal, new Usage(100, 10))]];
        yield 'final pause' => [[new StreamEndEvent('e2', time(), FinishReason::Pause, new Usage(100, 10))]];
        yield 'other end' => [[new StreamEndEvent('e2', time(), FinishReason::Other, new Usage(100, 10))]];
        yield 'length end' => [[new StreamEndEvent('e2', time(), FinishReason::Length, new Usage(100, 10))]];
        yield 'error end' => [[new StreamEndEvent('e2', time(), FinishReason::Error, new Usage(100, 10))]];
        yield 'unknown end' => [[new StreamEndEvent('e2', time(), FinishReason::Unknown, new Usage(100, 10))]];
        yield 'content filter' => [[new StreamEndEvent('e2', time(), FinishReason::ContentFilter)]];
        yield 'no terminal event' => [[]];
        yield 'error without end' => [[new ErrorEvent('e2', time(), 'incomplete_stream', 'Made-up provider failure', false)]];
        yield 'error followed by end' => [[
            new ErrorEvent('e2', time(), 'incomplete_stream', 'Made-up provider failure', false),
            new StreamEndEvent('e2', time(), FinishReason::Error, new Usage(100, 10)),
        ]];
    }

    public function test_citation_metadata_does_not_interrupt_or_finish_a_live_text_block(): void
    {
        $this->script(fn (): iterable => [
            new TextDeltaEvent('e1', time(), 'An answer ', 'm1'),
            new CitationEvent('cite', time(), new Citation(CitationSourceType::Url, 'https://example.com/source'), 'm1'),
            new TextDeltaEvent('e2', time(), 'with a source.', 'm1'),
            new StreamEndEvent('end', time(), FinishReason::Stop, new Usage(100, 10)),
        ]);
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $this->assertSame(['hello', 'An answer with a source.'], $this->texts($thread));
        $this->assertSame('completed', end($this->state($thread)['turns'])['outcome']);
    }

    public function test_a_pause_that_continues_to_stop_is_completed_without_a_failure_notice(): void
    {
        $this->script(fn (): iterable => [
            new TextDeltaEvent('text', time(), 'Working.', 'message'),
            new StreamEndEvent('pause', time(), FinishReason::Pause, new Usage(100, 10)),
            new TextDeltaEvent('more', time(), ' Done.', 'message'),
            new StreamEndEvent('end', time(), FinishReason::Stop, new Usage(100, 10)),
        ]);
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $this->assertSame('completed', end($this->state($thread)['turns'])['outcome']);
        $this->assertCount(3, $this->texts($thread), 'The intermediate end closes one text block; it adds no failure notice.');
        $this->assertSame('Working. Done.', implode('', array_slice($this->texts($thread), 1)));
    }

    #[DataProvider('failedProviderStreams')]
    public function test_an_error_finish_cannot_settle_a_partial_answer_as_completed(array $terminal): void
    {
        $drained = false;
        $this->script(function () use ($terminal, &$drained): iterable {
            yield new TextDeltaEvent('e1', time(), 'A partial answer.', 'm1');
            yield from $terminal;
            $drained = true;
        });
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $turn = end($this->state($thread)['turns']);
        $this->assertSame(['settled', 'failed'], [$turn['state'], $turn['outcome']]);
        $this->assertTrue($drained, 'The harness must settle after its last event, before the turn fails.');
        $this->assertStringContainsString('error', implode(' ', $this->texts($thread)));
        $this->assertCount(3, $this->texts($thread), 'The partial text and one error notice are kept, without a duplicate failure message.');
    }

    public function test_the_overseer_sees_the_image_and_the_builders_get_its_description(): void
    {
        $this->app->bind(OverseerHarness::class, PrismOverseerHarness::class);
        $prism = Prism::fake([
            TextResponseFake::make()->withText('A dense one-sheet table with money in two decimals.'),
            TextResponseFake::make()->withText('I can see it. Drafting a documents test.'),
        ]);

        $upload = $this->postJson('/lab/overseer/references', ['images' => ['data:image/png;base64,'.self::PNG]])->assertOk();
        $ref = $upload->json('references.0.ref');
        $this->assertStringStartsWith('overseer-reference:', $ref);
        $prism->assertCallCount(0); // Describing is a model call; it waits for the queued turn.

        $thread = $this->thread();
        $this->postJson("/lab/chat/threads/{$thread}/messages", ['parts' => [
            ['id' => 'p1', 'kind' => 'text', 'format' => 'plain', 'text' => 'create a document like this'],
            ['id' => 'img0', 'kind' => 'image', 'ref' => $ref, 'alt' => 'Attached reference'],
        ]])->assertCreated();

        $prism->assertRequest(function (array $requests): void {
            $turn = end($requests);
            $messages = $turn->messages();
            $last = end($messages);
            $this->assertInstanceOf(UserMessage::class, $last);
            $this->assertCount(1, $last->images(), 'The Overseer is sent the image itself.');
            $this->assertSame(self::PNG, $last->images()[0]->base64());
            $this->assertStringContainsString('A dense one-sheet table', $last->content, 'And the description the builders will get.');
            $this->assertSame('adaptive', $turn->providerOptions('thinking.type'));
        });

        $card = collect($this->state($thread)['messages'])->pluck('parts')->flatten(1)->firstWhere('kind', 'card');
        $this->assertNotNull($card, 'The description is posted to the chat.');
        $this->assertSame('Reference #'.substr($ref, strlen('overseer-reference:')).' described', $card['title']);
        $this->assertSame($ref, $card['body'][0]['ref']);
    }

    public function test_a_file_that_is_not_an_image_is_refused(): void
    {
        $this->postJson('/lab/overseer/references', ['images' => [base64_encode('<?php echo "not an image";')]])->assertStatus(422);
        $this->postJson('/lab/overseer/references', ['images' => array_fill(0, 5, 'data:image/png;base64,'.self::PNG)])->assertStatus(422);
        $this->assertSame(0, DB::table('overseer_references')->count());
    }

    public function test_a_crash_is_posted_and_the_turn_settles_as_failed(): void
    {
        $this->script(function (): iterable {
            yield new TextDeltaEvent('e1', time(), 'Starting.', 'm1');

            throw new RuntimeException('the provider is down');
        });

        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();

        $texts = $this->texts($thread);
        $this->assertSame('Starting.', $texts[1]);
        $this->assertStringContainsString('the provider is down', end($texts), 'A crash is named in the chat, not swallowed.');
        $turn = end($this->state($thread)['turns']);
        $this->assertSame(['settled', 'failed'], [$turn['state'], $turn['outcome']]);
    }

    public function test_a_crash_without_an_issue_repository_is_saved_locally_and_said_in_the_chat(): void
    {
        config(['flabs.report_lab_errors' => true, 'flabs.issue_repo' => '']);
        $this->script(function (): iterable {
            throw new RuntimeException('A made-up provider failure');
            yield;
        });
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $texts = $this->texts($thread);
        $this->assertStringContainsString('No issue repository is configured', end($texts));
        $this->assertDatabaseCount('zero_learning_reports', 1);
        $stored = json_decode(DB::table('zero_learning_reports')->sole()->last_context, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('A made-up provider failure', $stored['error']['message']);
    }

    public function test_a_failed_stream_is_reported_once_and_names_the_absent_issue_repository(): void
    {
        config(['flabs.report_lab_errors' => true, 'flabs.issue_repo' => '']);
        $this->script(fn (): iterable => [
            new TextDeltaEvent('text', time(), 'A partial answer.', 'm1'),
            new ErrorEvent('error', time(), 'incomplete_stream', 'A made-up stream failure', false),
            new StreamEndEvent('end', time(), FinishReason::Error, new Usage(100, 10)),
        ]);
        $thread = $this->thread();
        $this->send($thread, 'hello')->assertCreated();
        $texts = $this->texts($thread);
        $this->assertCount(3, $texts);
        $this->assertStringContainsString('No issue repository is configured', end($texts));
        $this->assertDatabaseCount('zero_learning_reports', 1);
        $this->assertSame('failed', end($this->state($thread)['turns'])['outcome']);
    }

    public function test_a_tool_approval_parks_the_turn_and_only_the_human_decision_resumes_it(): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('e1', time(), new ToolCall('call-9', 'delete_test', ['id' => 4]), 'm1', 'hx-1'),
            new StreamEndEvent('e2', time(), FinishReason::ToolCalls),
        ], ['text' => 'Deleted test #4.', 'pending' => [], 'finishReason' => FinishReason::Stop]);

        $thread = $this->thread();
        $this->send($thread, 'remove test 4')->assertCreated();

        $state = $this->state($thread);
        $approval = $state['approvals'][0];
        $this->assertSame(HarnessEvents::APPROVAL_PREFIX.'hx-1', $approval['approvalId']);
        $this->assertSame('pending', $approval['state']);
        $this->assertSame(['allow-once', 'reject-once'], array_column($approval['options'], 'kind'));
        $this->assertSame('awaiting-human', end($state['turns'])['state'], 'Waiting on a person is a parked turn, not a hung one.');
        $this->assertSame([], $this->decided, 'Nothing reaches the harness before a person decides.');
        // An approval pause ends on ToolCalls too, and is not a cut-off.
        $this->assertStringNotContainsString('step limit', implode(' ', $this->texts($thread)));

        $this->postJson("/lab/chat/approvals/{$approval['approvalId']}/decision", ['optionId' => 'allow'])->assertOk();

        $this->assertSame([['hx-1' => true]], $this->decided);
        $state = $this->state($thread);
        $this->assertSame('approved', $state['approvals'][0]['state']);
        $this->assertSame('human', $state['approvals'][0]['decidedBy']['kind']);
        $this->assertSame('Deleted test #4.', collect($state['messages'])->last()['parts'][0]['text']);
        $this->assertSame('settled', end($state['turns'])['state']);
        $this->assertSame('completed', end($state['turns'])['outcome']);
    }

    public function test_a_rejected_approval_tells_the_harness_no(): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('e1', time(), new ToolCall('call-9', 'delete_test', ['id' => 4]), 'm1', 'hx-2'),
            new StreamEndEvent('e2', time(), FinishReason::ToolCalls),
        ], ['text' => 'Left it alone.', 'pending' => [], 'finishReason' => FinishReason::Stop]);

        $thread = $this->thread();
        $this->send($thread, 'remove test 4')->assertCreated();
        $this->postJson('/lab/chat/approvals/'.HarnessEvents::APPROVAL_PREFIX.'hx-2/decision', ['optionId' => 'deny'])->assertOk();

        $this->assertSame([['hx-2' => false]], $this->decided);
    }

    public static function resumedBadEnds(): array
    {
        $reasons = [FinishReason::Refusal, FinishReason::ContentFilter, FinishReason::Length, FinishReason::Pause,
            FinishReason::Error, FinishReason::Other, FinishReason::Unknown];

        return array_combine(array_map(static fn (FinishReason $reason): string => $reason->value, $reasons),
            array_map(static fn (FinishReason $reason): array => [$reason], $reasons));
    }

    #[DataProvider('resumedBadEnds')]
    public function test_an_incomplete_approval_resume_cannot_complete_the_chat_turn(FinishReason $reason): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('approval', time(), new ToolCall('call-resume', 'fixture_action', []), 'm1', 'resume-1'),
            new StreamEndEvent('parked', time(), FinishReason::ToolCalls),
        ], ['text' => 'A partial resumed reply.', 'pending' => [], 'finishReason' => $reason]);
        $thread = $this->thread();
        $this->send($thread, 'Run the fixture action.')->assertCreated();
        $this->assertSame('awaiting-human', end($this->state($thread)['turns'])['state']);

        $this->postJson('/lab/chat/approvals/'.HarnessEvents::APPROVAL_PREFIX.'resume-1/decision', ['optionId' => 'allow'])->assertOk();

        $state = $this->state($thread);
        $this->assertSame([['resume-1' => true]], $this->decided);
        $this->assertSame(['settled', 'failed'], [end($state['turns'])['state'], end($state['turns'])['outcome']]);
        $texts = $this->texts($thread);
        $this->assertCount(3, $texts, 'Keep the partial reply and one clear notice, without a second crash message.');
        $this->assertStringContainsString('A partial resumed reply.', implode(' ', $texts));
        $this->assertStringContainsString($reason->value, end($texts));
        $this->assertStringContainsString('error', end($texts));
    }

    public function test_an_approval_resume_without_an_ending_is_unknown_and_fails(): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('approval', time(), new ToolCall('call-resume', 'fixture_action', []), 'm1', 'resume-missing'),
            new StreamEndEvent('parked', time(), FinishReason::ToolCalls),
        ], ['text' => 'The reply has no ending metadata.', 'pending' => []]);
        $thread = $this->thread();
        $this->send($thread, 'Run the fixture action.')->assertCreated();
        $this->postJson('/lab/chat/approvals/'.HarnessEvents::APPROVAL_PREFIX.'resume-missing/decision', ['optionId' => 'allow'])->assertOk();

        $this->assertSame('failed', end($this->state($thread)['turns'])['outcome']);
        $this->assertStringContainsString('unknown', implode(' ', $this->texts($thread)));
    }

    public function test_a_resumed_tool_step_can_park_on_a_new_approval(): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('approval', time(), new ToolCall('call-first', 'fixture_action', []), 'm1', 'resume-first'),
            new StreamEndEvent('parked', time(), FinishReason::ToolCalls),
        ], ['text' => 'The next action needs approval.', 'finishReason' => FinishReason::ToolCalls,
            'pending' => [['approvalId' => 'resume-next', 'toolCallId' => 'call-next', 'name' => 'fixture_action', 'arguments' => ['value' => 2]]]]);
        $thread = $this->thread();
        $this->send($thread, 'Run the fixture action.')->assertCreated();
        $this->postJson('/lab/chat/approvals/'.HarnessEvents::APPROVAL_PREFIX.'resume-first/decision', ['optionId' => 'allow'])->assertOk();

        $state = $this->state($thread);
        $this->assertSame('awaiting-human', end($state['turns'])['state']);
        $this->assertSame(['approved', 'pending'], array_column($state['approvals'], 'state'));
        $this->assertSame(['resume-first' => true], $this->decided[0]);
        $this->assertStringNotContainsString('error', implode(' ', $this->texts($thread)));
        $this->assertStringNotContainsString('step limit', implode(' ', $this->texts($thread)));
    }

    public function test_a_resumed_tool_step_without_a_pending_approval_reports_its_step_limit(): void
    {
        $this->script(fn (): iterable => [
            new ToolApprovalRequestEvent('approval', time(), new ToolCall('call-resume', 'fixture_action', []), 'm1', 'resume-limit'),
            new StreamEndEvent('parked', time(), FinishReason::ToolCalls),
        ], ['text' => 'A tool step ended.', 'pending' => [], 'finishReason' => FinishReason::ToolCalls]);
        $thread = $this->thread();
        $this->send($thread, 'Run the fixture action.')->assertCreated();
        $this->postJson('/lab/chat/approvals/'.HarnessEvents::APPROVAL_PREFIX.'resume-limit/decision', ['optionId' => 'allow'])->assertOk();

        $this->assertSame('completed', end($this->state($thread)['turns'])['outcome']);
        $this->assertStringContainsString('step limit', implode(' ', $this->texts($thread)));
    }

    public function test_a_new_conversation_retires_the_thread_and_the_old_one_is_read_only(): void
    {
        $this->script(fn (): iterable => [new TextDeltaEvent('e1', time(), 'Hi.', 'm1'), new TextCompleteEvent('e2', time(), 'm1')]);

        $old = $this->thread();
        $this->send($old, 'hello')->assertCreated();

        $new = $this->postJson('/lab/overseer/new-conversation')->assertOk()->json('threadId');
        $this->assertNotSame($old, $new);
        $this->assertSame($new, $this->thread());
        $this->assertTrue($this->harnessRetired);

        // Retired, not deleted: still readable, no longer writable.
        $this->getJson("/lab/chat/threads/{$old}/events/poll?after=0&wait=0")->assertOk();
        $this->send($old, 'still there?')->assertStatus(403);
        $this->getJson('/lab/chat/threads/not-an-overseer-thread/events/poll?after=0&wait=0')->assertStatus(403);
    }

    public function test_the_conversation_from_before_fancy_chat_is_carried_into_the_first_thread(): void
    {
        DB::table('overseer_turns')->insert([
            'id' => 'old-turn', 'scope' => 'overseer', 'state' => 'done', 'message' => 'push the deck writer',
            'reference_ids' => '[]', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $steps = new TurnSteps;
        $steps->append('old-turn', TurnSteps::USER, 'push the deck writer', ['reference_ids' => []]);
        $steps->append('old-turn', TurnSteps::THINKING, 'Which writer?');
        $steps->append('old-turn', TurnSteps::TOOL_CALL, null, ['id' => 'c1', 'name' => 'list_writers', 'arguments' => []]);
        $steps->append('old-turn', TurnSteps::TOOL_RESULT, null, ['tool_call_id' => 'c1', 'name' => 'list_writers', 'result' => 'dark-slide', 'truncated' => false, 'original_length' => 10, 'success' => true, 'error' => null]);
        $steps->append('old-turn', TurnSteps::TEXT, 'I will draft a **deck** test.');
        $steps->append('old-turn', TurnSteps::END, null, ['finish_reason' => 'stop', 'cut_off' => false]);

        $thread = $this->thread();
        $state = $this->state($thread);

        $this->assertSame(['message', 'thinking', 'tool', 'message'], array_column($state['order'], 'kind'));
        $this->assertSame('push the deck writer', $state['messages'][0]['parts'][0]['text']);
        $this->assertSame('I will draft a **deck** test.', $state['messages'][1]['parts'][0]['text']);
        $this->assertSame('settled', $state['turns'][0]['state']);
        $this->assertSame(0, $state['illegal']);
        $this->getJson("/lab/overseer/tool-output/{$thread}/legacy:c1")->assertOk()->assertJsonPath('output', 'dark-slide');
    }

    // ----------------------------------------------------------------- helpers

    private bool $harnessRetired = false;

    /**
     * @param  \Closure(): iterable<mixed>  $stream
     * @param  array{text: string, pending: list<array<string, mixed>>, finishReason?: FinishReason}  $decision
     */
    private function script(\Closure $stream, array $decision = ['text' => '', 'pending' => [], 'finishReason' => FinishReason::Stop]): void
    {
        $test = $this;
        $this->app->bind(OverseerHarness::class, fn () => new class($test, $stream, $decision) implements OverseerHarness
        {
            public function __construct(private $test, private \Closure $stream, private array $decision) {}

            public function stream(string $prompt, array $images): iterable
            {
                $this->test->recordStream($prompt, $images);

                return ($this->stream)();
            }

            public function decide(array $decisions): array
            {
                $this->test->recordDecision($decisions);

                return $this->decision;
            }

            public function newConversation(): void
            {
                $this->test->recordRetire();
            }
        });
    }

    /** @param list<Image> $images */
    public function recordStream(string $prompt, array $images): void
    {
        $this->streamed[] = compact('prompt', 'images');
    }

    /** @param array<string, bool> $decisions */
    public function recordDecision(array $decisions): void
    {
        $this->decided[] = $decisions;
    }

    public function recordRetire(): void
    {
        $this->harnessRetired = true;
    }

    private function thread(): string
    {
        $id = $this->getJson('/lab/overseer/session')->assertOk()->json('threadId');
        $this->assertIsString($id);

        return $id;
    }

    private function send(string $thread, string $text): TestResponse
    {
        return $this->postJson("/lab/chat/threads/{$thread}/messages", ['parts' => [['id' => 'p1', 'kind' => 'text', 'format' => 'plain', 'text' => $text]]]);
    }

    /** @return list<array<string, mixed>> */
    private function events(string $thread): array
    {
        return $this->getJson("/lab/chat/threads/{$thread}/events/poll?after=0&wait=0")->assertOk()->json('events');
    }

    /** @return array<string, mixed> */
    private function state(string $thread): array
    {
        $json = $this->getJson("/lab/chat/threads/{$thread}/snapshot")->assertOk()->json();

        $this->assertIsArray($json['snapshot'] ?? null, 'fancy-chat-php answers a snapshot as {snapshot, seq}.');

        return $json['snapshot'];
    }

    /** @return list<string> every text part, in order */
    private function texts(string $thread): array
    {
        return collect($this->state($thread)['messages'])->pluck('parts')->flatten(1)->where('kind', 'text')->pluck('text')->values()->all();
    }
}
