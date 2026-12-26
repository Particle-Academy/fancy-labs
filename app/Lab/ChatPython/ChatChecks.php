<?php

declare(strict_types=1);

namespace App\Lab\ChatPython;

use App\Lab\LaravelHost\StepBook;

final class ChatChecks
{
    public const STEPS = ['host', 'access', 'stream', 'granted', 'refused', 'expired', 'stop', 'reload'];

    private const THREADS = ['talk', 'granted', 'refused', 'expired', 'stop', 'stop-late'];

    /** What the person hears of a streamed turn, in order. */
    private const STREAM = ['message.created user', 'turn.started', 'turn.transition start', 'delivery.changed deliver', 'message.created assistant',
        'part.started', 'part.delta', 'part.delta', 'part.completed', 'turn.settled finish'];

    public static function evaluate(array $capture, int $exit): array
    {
        $book = new StepBook(self::STEPS, []);
        foreach (self::STEPS as $step) {
            $book->look($step);
        }
        foreach (['schema' => 'flabs.chat-python.v1', 'errors' => [], 'host_errors' => [], 'host_stopped' => true] as $key => $want) {
            $book->is('host', $key, $capture[$key] ?? null, $want, 'the finite real Python HTTP hosts must finish without an error and stop');
        }
        $book->is('host', 'exit', $exit, 0, 'partial or crashed consumers cannot pass');

        $call = static function (string $step, string $label, int $status, array $body = []) use ($book, $capture): void {
            $got = (array) ($capture['calls'][$label] ?? []);
            $book->is($step, $label.' status', $got['status'] ?? null, $status, 'judge the real HTTP response');
            foreach ($body as $path => $want) {
                $book->is($step, $label.' '.$path, data_get($got, 'body.'.$path), $want, 'judge the real HTTP response');
            }
        };
        $call('access', 'nobody', 401, ['error' => 'chat.actor']);
        $call('access', 'not-allowed', 403, ['error' => 'chat.access']);

        $threads = array_map(static fn (string $thread): array => (array) ($capture['reload']['before'][$thread] ?? []), array_combine(self::THREADS, self::THREADS));

        $call('stream', 'talk', 201, ['delivery' => 'sent']);
        $events = (array) ($capture['stream'] ?? []);
        $book->is('stream', 'events', array_map(self::event(...), $events), self::STREAM, 'the turn arrives as its events, in order');
        $book->is('stream', 'numbers', array_column($events, 'seq'), range(1, 10), 'no event is missing or repeated');
        $book->is('stream', 'heard while running', $capture['heard_while_running'] ?? null, 'files ', 'the first words arrive before the agent has finished');
        self::thread($book, 'stream', $threads['talk'], ['user: What changed?', 'assistant: Two files changed.'], 'completed');

        foreach (['granted' => 'granted', 'refused' => 'refused', 'expired' => 'expired'] as $step => $thread) {
            $call($step, $thread, 201, ['delivery' => 'sent']);
            $waiting = (array) ($capture['waiting'][$thread] ?? []);
            $book->is($step, 'sent while waiting', $waiting['sent'] ?? null, 0, 'nothing is sent before the person decides');
            $book->is($step, 'turn while waiting', data_get($waiting, 'thread.turns.0.state'), 'awaiting-human', 'the turn waits for the person');
            $book->is($step, 'approval while waiting', data_get($waiting, 'thread.approvals.0.state'), 'pending', 'the turn waits for the person');
            $book->is($step, 'preview', data_get($waiting, 'thread.approvals.0.preview.0.text'), 'To ann', 'the person sees what would be sent');
        }
        $sent = static fn (string $approval): array => array_values(array_filter((array) ($capture['sent'] ?? []), static fn ($letter): bool => ($letter[0] ?? null) === $approval));
        $resumed = static fn (string $thread): array => array_column(array_filter((array) ($capture['turns'] ?? []),
            static fn ($turn): bool => ($turn['thread'] ?? null) === $thread && ($turn['kind'] ?? null) === 'resume'), 'decision');

        $call('granted', 'grant', 200, ['approval.state' => 'applied', 'approval.decidedBy' => ['kind' => 'human', 'id' => 'ann']]);
        $call('granted', 'grant-again', 409, ['error' => 'approval.state']);
        $book->is('granted', 'sent', $sent('ap_granted'), [['ap_granted', 'approve']], 'a granted change is made once');
        $book->is('granted', 'agent told', $resumed('granted'), ['applied'], 'the agent carries on once, knowing the decision');
        self::thread($book, 'granted', $threads['granted'], ['user: Write to Ann.', 'assistant: Carried on.'], 'completed', approval: 'applied');

        $call('refused', 'refuse', 200, ['approval.state' => 'rejected', 'approval.decidedBy' => ['kind' => 'human', 'id' => 'ann']]);
        $book->is('refused', 'sent', $sent('ap_refused'), [], 'a refused change is never made');
        $book->is('refused', 'agent told', $resumed('refused'), ['rejected'], 'the agent carries on once, knowing the decision');
        self::thread($book, 'refused', $threads['refused'], ['user: Write to Ann.', 'assistant: Carried on.'], 'completed', approval: 'rejected');

        $call('expired', 'too-late', 409, ['error' => 'approval.expired']);
        $book->is('expired', 'sent', $sent('ap_expired'), [], 'a change decided too late is never made');
        $book->is('expired', 'agent told', $resumed('expired'), [], 'an expired turn is over');
        self::thread($book, 'expired', $threads['expired'], ['user: Write to Ann.'], 'failed', 'approval.expired', 'expired');

        foreach (['stop' => 'ok', 'stop-late' => 'uncertain'] as $thread => $outcome) {
            $call('stop', $thread, 201, ['delivery' => 'sent']);
            $call('stop', 'cancel-'.$thread, 200, ['outcome' => $outcome]);
            self::thread($book, 'stop', $threads[$thread], ['user: Take your time.', 'assistant: Working'], 'cancelled');
        }
        $book->is('stop', 'agent asked', $capture['cancels'] ?? null, [['stop', 'stop'], ['stop-late', 'stop']], 'each agent is asked to stop once');

        foreach ($threads as $thread => $before) {
            $after = $capture['reload']['after'][$thread] ?? null;
            $book->is('reload', $thread, $before !== [] && $after === $before, true, 'a new app on the same file reads the same thread');
            $book->is('reload', $thread.' stored', $capture['reload']['stored_events'][$thread] ?? 0, $before['lastSeq'] ?? null, 'the file holds every event of the thread');
        }
        $call('reload', 'again', 201, ['delivery' => 'sent']);
        $continued = (array) ($capture['reload']['continued'] ?? []);
        $book->is('reload', 'continued', self::said($continued), [...self::said($threads['granted']), 'user: And now?', 'assistant: Still here.'], 'the next turn continues the same thread');
        $book->is('reload', 'continued approvals', $continued['approvals'] ?? null, $threads['granted']['approvals'] ?? [], 'the decision is kept');
        $book->is('reload', 'continued turns', count($continued['turns'] ?? []), count($threads['granted']['turns'] ?? []) + 1, 'the next turn continues the same thread');

        return $book->result((array) ($capture['errors'] ?? []));
    }

    private static function thread(StepBook $book, string $step, array $thread, array $said, string $outcome, ?string $reason = null, ?string $approval = null): void
    {
        $book->is($step, 'said', self::said($thread), $said, 'the thread keeps exactly what was said');
        $book->is($step, 'turns', array_map(static fn ($turn): array => [$turn['state'] ?? null, $turn['outcome'] ?? null, $turn['reason'] ?? null], (array) ($thread['turns'] ?? [])),
            [['settled', $outcome, $reason]], 'the turn ends once, the right way');
        $book->is($step, 'approvals', array_column((array) ($thread['approvals'] ?? []), 'state'), $approval === null ? [] : [$approval], 'the thread keeps the decision');
        $book->is($step, 'refused events', $thread['illegal'] ?? null, 0, 'every stored event is a legal one');
    }

    /** @return list<string> */
    private static function said(array $thread): array
    {
        return array_map(static fn ($message): string => ($message['role'] ?? '').': '.implode('', array_column((array) ($message['parts'] ?? []), 'text')), (array) ($thread['messages'] ?? []));
    }

    private static function event(mixed $event): string
    {
        return trim(($event['type'] ?? '').' '.($event['data']['action'] ?? $event['data']['message']['role'] ?? ''));
    }
}
