<?php

declare(strict_types=1);

namespace App\Lab\AgentChat;

/**
 * Judge one `agent-chat` run from the driver's facts (lanes/agent-chat/driver.mjs)
 * and the host's own log (chat-events.log: what its listeners, its scripted
 * agent and its undo hooks recorded). Pure: no process, no file. Every check is
 * a step on the run page.
 *
 * The driver records FACTS (statuses, codes, what the page showed, what was on
 * the wire); this class decides. A fact the driver never recorded is a failure,
 * never a pass: an absent key reads as "not shown", "not refused", "not once".
 */
final class AgentChatChecks
{
    /** Every step, in the order the run page lists them. */
    public const STEPS = [
        'streamed-turn-in-order',
        'resumable-replay',
        'approval-human-only',
        'question-form',
        'undo-window',
        'retry-resends-original',
        'length-finish-fails',
        'approval-not-published-before-park',
        'decision-pre-park-resumes',
        'collapsed-timeline-shows-failure',
        'turn-settled-once',
        'safe-markup',
        'knowledge-bridge',
    ];

    /** The human the host resolves from the page's actor cookie. */
    public const HUMAN = ['kind' => 'human', 'id' => 'ada'];

    /** The tool output the streamed turn's tool returns (shown inline). */
    public const TOOL_OUTPUT = '3 deals: Acme, Globex, Initech';

    /** The failed tool's own words in the timeline scenario. */
    public const FAILURE_TEXT = 'Invoice INV-404 does not exist.';

    public const KNOWLEDGE_VERSION = 'g282.1';

    /** The version the explorer is shown in the unknown-version probe. */
    public const UNKNOWN_VERSION = 'g282.9';

    /**
     * @param  array<string,mixed>  $driver  the driver's result
     * @param  list<array<string,mixed>>  $events  the host's chat-events.log lines
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, array $events): array
    {
        $failures = [];
        foreach ((array) ($driver['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'driver', 'step' => null, 'detail' => (string) $error];
        }
        $rows = [];
        foreach ((array) ($driver['scenarios'] ?? []) as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $rows[$row['name']] = $row;
            }
        }

        $steps = [];
        foreach (self::STEPS as $index => $name) {
            $source = $rows[$name] ?? null;
            if ($source === null) {
                [$problems, $text] = [['the driver never ran this scenario'], ''];
            } elseif (is_string($source['error'] ?? null)) {
                [$problems, $text] = [['the scenario stopped: '.$source['error']], ''];
            } else {
                [$problems, $text] = match ($name) {
                    'streamed-turn-in-order' => self::streamed($source),
                    'resumable-replay' => self::replay($source),
                    'approval-human-only' => self::approval($source, $events),
                    'question-form' => self::question($source, $events),
                    'undo-window' => self::undo($source, $events),
                    'retry-resends-original' => self::retry($source, $events),
                    'length-finish-fails' => self::length($source),
                    'approval-not-published-before-park' => self::notBeforePark($source, $events),
                    'decision-pre-park-resumes' => self::prePark($source, $events),
                    'collapsed-timeline-shows-failure' => self::timeline($source),
                    'turn-settled-once' => self::settledOnce($source, $events),
                    'safe-markup' => self::markup($source),
                    'knowledge-bridge' => self::knowledge($source),
                };
            }
            $steps[] = ['index' => $index, 'call' => $name, 'by' => 'browser', 'pass' => $problems === [], 'problems' => $problems, 'text' => $text,
                'screenshot' => is_array($source) && is_string($source['screenshot'] ?? null) ? $source['screenshot'] : null];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $name, 'step' => $index, 'detail' => $problem];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function streamed(array $r): array
    {
        $p = [];
        self::turn($p, $r['turn'] ?? null, 'completed');
        $dom = array_values(array_map(static fn ($d): string => (string) (is_array($d) ? ($d['kind'] ?? '') : $d), (array) ($r['dom_order'] ?? [])));
        $at = static fn (string $kind): int|false => array_search($kind, $dom, true);
        [$thinking, $tool, $reply] = [$at('thinking'), $at('tool'), $at('reply')];
        if ($thinking === false || $tool === false || $reply === false || ! ($thinking < $tool && $tool < $reply)) {
            $p[] = 'the page did not render thinking, then the tool, then the reply (rendered: '.(implode(' > ', $dom) ?: 'nothing').')';
        }
        if (! str_contains((string) ($r['thinking_text'] ?? ''), 'Looking up the deals')) {
            $p[] = 'the thinking row does not show the streamed thinking';
        }
        if (($r['tool']['name'] ?? null) !== 'search_deals' || ($r['tool']['outcome'] ?? null) !== 'ok') {
            $p[] = 'the tool row is not search_deals with outcome ok';
        }
        if (! str_contains((string) ($r['tool']['output_expanded'] ?? ''), self::TOOL_OUTPUT)) {
            $p[] = 'the expanded tool row does not show the tool output inline';
        }
        if (! str_contains((string) ($r['reply_text'] ?? ''), 'Found three deals')) {
            $p[] = 'the reply does not show the streamed text';
        }
        $log = array_values(array_map('strval', (array) ($r['log_order'] ?? [])));
        $pos = static fn (string $t): int|false => array_search($t, $log, true);
        $order = [$pos('thinking.started'), $pos('tool.called'), $pos('tool.result'), $pos('part.started')];
        if (in_array(false, $order, true) || $order !== array_values(array_unique($order)) || $order !== self::sorted($order)) {
            $p[] = 'the event log does not hold thinking, tool call, tool result, reply in that order';
        }

        return [$p, 'rendered '.implode(' > ', $dom).'; tool output '.(str_contains((string) ($r['tool']['output_expanded'] ?? ''), self::TOOL_OUTPUT) ? 'inline' : 'missing')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function replay(array $r): array
    {
        $p = [];
        $k = (int) ($r['disconnected_at'] ?? 0);
        $n = (int) ($r['final_last_seq'] ?? 0);
        if ($k < 1) {
            $p[] = 'the page had applied nothing when it disconnected, so no resume was tested';
        }
        if ((int) ($r['missed'] ?? 0) < 1) {
            $p[] = 'no event was appended while the page was disconnected';
        }
        if (($r['first_after_reconnect'] ?? null) !== $k) {
            $p[] = 'on reconnect the client asked after='.var_export($r['first_after_reconnect'] ?? null, true).", not after the last seq it applied ({$k})";
        }
        $seqs = array_map('intval', (array) ($r['delivered'] ?? []));
        if ($n < 1 || $seqs !== range(1, $n)) {
            $p[] = 'the events delivered to the page are not 1..'.$n.' exactly once (got '.count($seqs).', '.count(array_unique($seqs)).' distinct)';
        }
        if (! str_contains((string) ($r['reply_text'] ?? ''), 'Part three.')) {
            $p[] = 'after reconnect the page does not show the whole reply';
        }
        $sse = (array) ($r['sse'] ?? []);
        $ids = array_map('intval', (array) ($sse['ids'] ?? []));
        if (($sse['status'] ?? null) !== 200 || $n <= $k || $ids !== range($k + 1, $n)) {
            $p[] = "the SSE route resumed from Last-Event-ID {$k} did not replay exactly ".($k + 1)."..{$n} (status ".var_export($sse['status'] ?? null, true).', ids '.(implode(',', array_slice($ids, 0, 12)) ?: 'none').')';
        }

        return [$p, "disconnected at seq {$k}, ".(int) ($r['missed'] ?? 0)." missed, resumed after={$k}, ".count($seqs)." delivered of {$n}; SSE replayed ".count($ids)];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function approval(array $r, array $events): array
    {
        $p = [];
        $id = (string) ($r['approval_id'] ?? '');
        if ($id === '' || ($r['card_visible'] ?? null) !== true) {
            $p[] = 'the parked approval did not render as a card';
        }
        foreach (['agent_attempt' => 'an agent actor\'s decision', 'agent_names_human' => 'an agent actor\'s decision whose body names a human'] as $key => $what) {
            if (($r[$key]['status'] ?? null) !== 403) {
                $p[] = "{$what} was not refused 403 (HTTP ".var_export($r[$key]['status'] ?? null, true).')';
            }
        }
        if (($r['state_after_agent'] ?? null) !== 'pending') {
            $p[] = 'after the agent\'s attempts the approval is '.var_export($r['state_after_agent'] ?? null, true).', not pending';
        }
        if (($r['human_click']['status'] ?? null) !== 200) {
            $p[] = 'the human\'s click on the card was not accepted (HTTP '.var_export($r['human_click']['status'] ?? null, true).')';
        }
        if (($r['decided_by'] ?? null) != self::HUMAN) {
            $p[] = 'the recorded decider is not the human the host resolved';
        }
        $resume = self::last($events, 'resume', $r['thread'] ?? null);
        if ($resume === null || ($resume['actor'] ?? null) !== self::HUMAN['kind'].':'.self::HUMAN['id'] || ($resume['decisions'][0]['approved'] ?? null) !== true) {
            $p[] = 'Harness did not resume with the human as the actor and the approval approved';
        }
        self::turn($p, $r['turn_after'] ?? null, 'completed');

        return [$p, 'agent refused '.var_export($r['agent_attempt']['status'] ?? null, true).' and '.var_export($r['agent_names_human']['status'] ?? null, true).'; human click '.var_export($r['human_click']['status'] ?? null, true).'; resumed as '.($resume['actor'] ?? '-')];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function question(array $r, array $events): array
    {
        $p = [];
        if (($r['form_visible'] ?? null) !== true) {
            $p[] = 'the question did not render as a form';
        }
        if (($r['submit_disabled_before'] ?? null) !== true) {
            $p[] = 'Answer was enabled before the required field was filled';
        }
        if (($r['submit_enabled_after'] ?? null) !== true) {
            $p[] = 'Answer did not enable once the required field was filled';
        }
        if (($r['agent_attempt']['status'] ?? null) !== 403) {
            $p[] = 'an agent actor\'s answer was not refused 403 (HTTP '.var_export($r['agent_attempt']['status'] ?? null, true).')';
        }
        if (($r['submit']['status'] ?? null) !== 200 || ($r['state_after'] ?? null) !== 'answered') {
            $p[] = 'the human\'s answer was not accepted and recorded';
        }
        $resume = self::last($events, 'null-resume', $r['thread'] ?? null);
        if ($resume === null || ($resume['values']['day'] ?? null) !== ($r['chosen'] ?? false)) {
            $p[] = 'the backend did not receive the human\'s answer on resume';
        }
        self::turn($p, $r['turn_after'] ?? null, 'completed');

        return [$p, 'answer '.var_export($r['submit']['status'] ?? null, true).', agent '.var_export($r['agent_attempt']['status'] ?? null, true).', backend got '.json_encode($resume['values'] ?? null)];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function undo(array $r, array $events): array
    {
        $p = [];
        $windows = array_values((array) ($r['windows'] ?? []));
        $reverted = (string) ($r['reverted_id'] ?? '');
        $expired = (string) ($r['expired_id'] ?? '');
        if (count($windows) !== 2 || $reverted === '' || $expired === '' || $reverted === $expired) {
            $p[] = 'the page did not show two undo windows';
        }
        foreach ($windows as $w) {
            if (($w['state'] ?? null) !== 'open' || (int) ($w['remaining_ms'] ?? 0) <= 0) {
                $p[] = 'an undo window was not shown open with time remaining';
                break;
            }
        }
        if (($r['revert_click']['status'] ?? null) !== 200) {
            $p[] = 'the human\'s revert inside the window was not accepted (HTTP '.var_export($r['revert_click']['status'] ?? null, true).')';
        }
        if (($r['agent_revert']['status'] ?? null) !== 403) {
            $p[] = 'an agent actor\'s revert was not refused 403';
        }
        if (($r['late_revert']['status'] ?? null) !== 409 || ($r['late_revert']['error'] ?? null) !== 'undo.expired') {
            $p[] = 'a revert after the deadline was not refused 409 undo.expired';
        }
        if (($r['commit_passes'] ?? null) !== [1, 0]) {
            $p[] = 'the commit passes committed '.json_encode($r['commit_passes'] ?? null).', not [1, 0]';
        }
        $calls = static fn (string $op, string $id): int => count(array_filter($events, static fn (array $e): bool => ($e['type'] ?? null) === 'undo' && ($e['op'] ?? null) === $op && ($e['id'] ?? null) === $id));
        if ($calls('revert', $reverted) !== 1 || $calls('commit', $reverted) !== 0) {
            $p[] = 'the host\'s revert ran '.$calls('revert', $reverted).' time(s) and commit '.$calls('commit', $reverted).' for the reverted window, not once and never';
        }
        if ($calls('commit', $expired) !== 1 || $calls('revert', $expired) !== 0) {
            $p[] = 'the host\'s commit ran '.$calls('commit', $expired).' time(s) and revert '.$calls('revert', $expired).' for the expired window, not once and never';
        }
        if (($r['ui_states'][$reverted] ?? null) !== 'reverted' || ($r['ui_states'][$expired] ?? null) !== 'committed') {
            $p[] = 'the page does not show one window reverted and the other committed';
        }

        return [$p, count($windows).' windows; revert '.var_export($r['revert_click']['status'] ?? null, true).', agent '.var_export($r['agent_revert']['status'] ?? null, true).', late '.var_export($r['late_revert']['status'] ?? null, true).' '.($r['late_revert']['error'] ?? '-').', commits '.json_encode($r['commit_passes'] ?? null)];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function retry(array $r, array $events): array
    {
        $p = [];
        $failed = (array) ($r['failed_turn'] ?? []);
        $failedId = (string) ($failed['turnId'] ?? '');
        if ($failedId === '' || ($failed['outcome'] ?? null) !== 'failed') {
            $p[] = 'the first turn did not fail';
        }
        if (($r['retry_visible'] ?? null) !== true) {
            $p[] = 'the failed turn showed no Retry';
        }
        $req = (array) ($r['retry_request'] ?? []);
        if (($req['status'] ?? null) !== 201 || ! str_ends_with((string) ($req['path'] ?? ''), '/turns/'.$failedId.'/retry')) {
            $p[] = 'Retry did not post the retry of the failed turn (got '.($req['path'] ?? 'none').' '.var_export($req['status'] ?? null, true).')';
        }
        $prompts = array_values(array_map(static fn (array $e): string => (string) ($e['prompt'] ?? ''), array_filter($events, static fn (array $e): bool => ($e['type'] ?? null) === 'stream' && ($e['thread'] ?? null) === ($r['thread'] ?? false))));
        $original = (string) ($r['original_text'] ?? '');
        if ($original === '' || $prompts !== [$original, $original]) {
            $p[] = 'the agent did not receive the original text twice (got '.json_encode($prompts).')';
        }
        $new = (array) ($r['new_turn'] ?? []);
        if (($new['turnId'] ?? $failedId) === $failedId) {
            $p[] = 'the retry did not start a new turn';
        }
        self::turn($p, $new, 'completed');

        return [$p, 'failed '.($failed['reason'] ?? '-').'; retry '.var_export($req['status'] ?? null, true).'; prompts '.count($prompts)];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function length(array $r): array
    {
        $p = [];
        $turn = (array) ($r['turn'] ?? []);
        if (($turn['state'] ?? null) !== 'settled' || ($turn['outcome'] ?? null) !== 'failed' || ($turn['reason'] ?? null) !== 'output_limit') {
            $p[] = 'the length finish settled '.($turn['state'] ?? '?').' '.($turn['outcome'] ?? '?').' '.($turn['reason'] ?? '-').', not failed output_limit';
        }
        if (! str_contains((string) ($r['reply_text'] ?? ''), 'This answer is cut')) {
            $p[] = 'the partial text did not stay visible';
        }
        if (($r['error_tone'] ?? null) !== 'failure') {
            $p[] = 'the page does not show the turn as failed';
        }

        return [$p, ($turn['outcome'] ?? '?').' '.($turn['reason'] ?? '-').', error row '.($r['error_tone'] ?? 'none')];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function notBeforePark(array $r, array $events): array
    {
        $p = [];
        $held = (array) ($r['held'] ?? []);
        if (($held['reached'] ?? null) !== true) {
            return [['the run never reached the point between raising the approval and ending its stream'], ''];
        }
        if (($held['turn_state'] ?? null) !== 'running') {
            $p[] = 'while held the turn was '.var_export($held['turn_state'] ?? null, true).', not running';
        }
        if (($held['snapshot_approvals'] ?? null) !== 0) {
            $p[] = 'while the run was streaming, a snapshot held '.var_export($held['snapshot_approvals'] ?? null, true).' approval(s)';
        }
        if (($held['decision']['status'] ?? null) !== 404 || ($held['decision']['error'] ?? null) !== 'approval.unknown') {
            $p[] = 'a human decision during the stream was not refused 404 approval.unknown (HTTP '.var_export($held['decision']['status'] ?? null, true).')';
        }
        if (($held['cards'] ?? null) !== 0) {
            $p[] = 'a card showed while the run was streaming';
        }
        $parking = self::last($events, 'parking', $r['thread'] ?? null);
        $requested = (int) ($r['requested_seq'] ?? 0);
        $park = (int) ($r['park_seq'] ?? 0);
        if ($parking === null || ! in_array($r['approval_id'] ?? null, (array) ($parking['ids'] ?? []), true)) {
            $p[] = 'ChatTurnParking did not fire for the approval';
        } elseif ($requested < 1 || (int) ($parking['last_seq'] ?? PHP_INT_MAX) >= $requested) {
            $p[] = 'ChatTurnParking did not fire before the approval was published';
        }
        if ($requested < 1 || $park <= $requested) {
            $p[] = "the approval (seq {$requested}) was not published before the park (seq {$park})";
        }
        if (($r['card_after'] ?? null) !== true) {
            $p[] = 'after the park the card did not show';
        }

        return [$p, 'held: '.var_export($held['snapshot_approvals'] ?? null, true).' in snapshot, decision '.var_export($held['decision']['status'] ?? null, true).'; parking at '.($parking['last_seq'] ?? '-').", published {$requested}, park {$park}"];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function prePark(array $r, array $events): array
    {
        $p = [];
        $at = (array) ($r['at_gate'] ?? []);
        if (($at['reached'] ?? null) !== true) {
            return [['the run never reached the point between publishing the approval and the park'], ''];
        }
        if (($at['turn_state'] ?? null) !== 'running' || ($at['approval_state'] ?? null) !== 'pending') {
            $p[] = 'at the gate the turn was '.var_export($at['turn_state'] ?? null, true).' and the approval '.var_export($at['approval_state'] ?? null, true).', not running and pending';
        }
        if (($r['decision']['status'] ?? null) !== 200) {
            $p[] = 'the human\'s pre-park decision was not accepted (HTTP '.var_export($r['decision']['status'] ?? null, true).')';
        }
        $decided = (int) ($r['decided_seq'] ?? 0);
        $park = (int) ($r['park_seq'] ?? 0);
        if ($decided < 1 || $park <= $decided) {
            $p[] = "the decision (seq {$decided}) was not recorded before the park (seq {$park})";
        }
        $resumes = array_values(array_filter($events, static fn (array $e): bool => ($e['type'] ?? null) === 'resume' && ($e['thread'] ?? null) === ($r['thread'] ?? false)));
        if (count($resumes) !== 1 || ($resumes[0]['decisions'][0]['approved'] ?? null) !== true) {
            $p[] = 'the turn resumed '.count($resumes).' time(s), not once with the approval approved';
        }
        if ((int) ($r['human_actions'] ?? 0) !== 1) {
            $p[] = 'the human acted '.var_export($r['human_actions'] ?? null, true).' time(s), not once';
        }
        self::turn($p, $r['turn_after'] ?? null, 'completed');

        return [$p, "decided at seq {$decided}, parked at {$park}, resumed ".count($resumes).', '.($r['turn_after']['outcome'] ?? '?')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function timeline(array $r): array
    {
        $p = [];
        self::turn($p, $r['turn'] ?? null, 'completed');
        if (($r['expanded'] ?? null) !== 'false') {
            $p[] = 'the settled run\'s timeline is not collapsed';
        }
        $summary = (string) ($r['summary'] ?? '');
        if (! str_contains($summary, '2 tool calls') || ! str_contains($summary, '1 failed')) {
            $p[] = 'the collapsed summary does not name 2 tool calls and 1 failed ("'.$summary.'")';
        }
        if (! str_contains((string) ($r['failures_text'] ?? ''), self::FAILURE_TEXT)) {
            $p[] = 'the failed tool\'s failure text is not visible while collapsed';
        }
        if (($r['ok_output_visible'] ?? true) !== false) {
            $p[] = 'the ok tool\'s output shows while collapsed';
        }

        return [$p, '"'.$summary.'"; failure text '.(str_contains((string) ($r['failures_text'] ?? ''), self::FAILURE_TEXT) ? 'visible' : 'missing')];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function settledOnce(array $r, array $events): array
    {
        $p = [];
        $turns = array_values(array_filter((array) ($r['turns'] ?? []), 'is_array'));
        $settled = array_filter($turns, static fn (array $t): bool => ($t['state'] ?? null) === 'settled');
        $parked = array_filter($turns, static fn (array $t): bool => ($t['state'] ?? null) === 'awaiting-human');
        if (count($settled) < 8) {
            $p[] = 'only '.count($settled).' settled turn(s) to judge';
        }
        if ($parked === []) {
            $p[] = 'no parked turn to judge (one is left parked on purpose)';
        }
        $fired = [];
        foreach ($events as $e) {
            if (($e['type'] ?? null) === 'settled') {
                $fired[(string) ($e['thread'] ?? '').'/'.(string) ($e['turn'] ?? '')][] = $e;
            }
        }
        foreach ($turns as $t) {
            $key = (string) ($t['thread'] ?? '').'/'.(string) ($t['turnId'] ?? '');
            $got = $fired[$key] ?? [];
            unset($fired[$key]);
            if (($t['state'] ?? null) !== 'settled') {
                if ($got !== []) {
                    $p[] = "{$key} is {$t['state']} but fired ChatTurnSettled ".count($got).' time(s)';
                }

                continue;
            }
            if (count($got) !== 1) {
                $p[] = "{$key} settled {$t['outcome']} and fired ChatTurnSettled ".count($got).' time(s)';
            } elseif (($got[0]['outcome'] ?? null) !== ($t['outcome'] ?? null) || ($got[0]['reason'] ?? null) !== ($t['reason'] ?? null)) {
                $p[] = "{$key} settled {$t['outcome']} ".($t['reason'] ?? '-').' but ChatTurnSettled said '.($got[0]['outcome'] ?? '?').' '.($got[0]['reason'] ?? '-');
            }
        }
        foreach (array_keys($fired) as $key) {
            $p[] = "ChatTurnSettled fired for {$key}, a turn no thread holds";
        }
        if (($r['resettle']['attempted'] ?? null) !== true) {
            $p[] = 'the second settle was never attempted';
        }

        return [$p, count($settled).' settled, '.count($parked).' parked; resettle '.($r['resettle']['result'] ?? '-')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function markup(array $r): array
    {
        $p = [];
        if (($r['bold_rendered'] ?? null) !== true) {
            $p[] = 'the reply\'s own markdown did not render, so nothing about sanitising was measured';
        }
        if (($r['control_image_rendered'] ?? null) !== true) {
            $p[] = 'the same-origin image did not render (the check\'s control)';
        }
        $srcs = array_values(array_map('strval', (array) ($r['image_srcs'] ?? [])));
        foreach ($srcs as $src) {
            if (str_starts_with($src, '//') || str_starts_with($src, '/\\') || str_contains($src, 'evil.example')) {
                $p[] = "an image rendered from {$src}";
            }
        }
        foreach (['//host' => 'protocol_relative_alt', '/\\host' => 'backslash_alt'] as $what => $key) {
            if (($r[$key] ?? null) !== true) {
                $p[] = "the {$what} image did not fall back to its alt text";
            }
        }
        foreach (['scripts' => 'script', 'iframes' => 'iframe', 'handlers' => 'event-handler', 'js_links' => 'javascript: link'] as $key => $what) {
            if (($r[$key] ?? null) !== 0) {
                $p[] = "{$what} markup survived (".var_export($r[$key] ?? null, true).')';
            }
        }
        // `ran` is the page's sentinel after the reply rendered: null means nothing set it.
        // An absent key is a scenario that never looked, which is a failure too.
        if (! array_key_exists('ran', $r) || $r['ran'] !== null) {
            $p[] = 'markup the agent wrote ran in the page';
        }
        $foreign = (array) ($r['foreign_requests'] ?? ['not recorded']);
        if ($foreign !== []) {
            $p[] = 'the browser requested the foreign host: '.implode(', ', array_slice(array_map('strval', $foreign), 0, 3));
        }

        return [$p, 'images '.count($srcs).', scripts '.var_export($r['scripts'] ?? null, true).', iframes '.var_export($r['iframes'] ?? null, true).', handlers '.var_export($r['handlers'] ?? null, true).', foreign requests '.count($foreign)];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function knowledge(array $r): array
    {
        $p = [];
        $listings = array_values(array_filter((array) ($r['listings'] ?? []), 'is_array'));
        $kinds = array_column($listings, 'route');
        foreach (['sources', 'search', 'facts'] as $route) {
            if (! in_array($route, $kinds, true)) {
                $p[] = "the bridge's {$route} listing was never read";
            }
        }
        foreach ($listings as $l) {
            if (($l['status'] ?? null) !== 200 || ($l['contractVersion'] ?? null) !== self::KNOWLEDGE_VERSION || (int) ($l['items'] ?? 0) < 1) {
                $p[] = ($l['route'] ?? '?').' answered HTTP '.var_export($l['status'] ?? null, true).' '.var_export($l['contractVersion'] ?? null, true).' with '.(int) ($l['items'] ?? 0).' item(s), not a non-empty '.self::KNOWLEDGE_VERSION.' listing';
            }
        }
        if (($r['other_owner_leaked'] ?? true) !== false) {
            $p[] = 'another owner\'s data appeared';
        }
        if (($r['no_actor_status'] ?? null) !== 403) {
            $p[] = 'with no actor the bridge answered '.var_export($r['no_actor_status'] ?? null, true).', not 403';
        }
        if (! str_contains(implode("\n", array_map('strval', (array) ($r['hits_rendered'] ?? []))), '30 days')) {
            $p[] = 'the explorer did not show the human\'s hit';
        }
        $unknown = (array) ($r['unknown_version'] ?? []);
        if (! str_contains((string) ($unknown['error_text'] ?? ''), self::UNKNOWN_VERSION) || ($unknown['hits_rendered'] ?? null) !== 0) {
            $p[] = 'the explorer did not refuse the '.self::UNKNOWN_VERSION.' listing by name with none of its data shown';
        }

        return [$p, count($listings).' listing(s) read; no actor '.var_export($r['no_actor_status'] ?? null, true).'; unknown version: "'.mb_substr((string) ($unknown['error_text'] ?? ''), 0, 80).'"'];
    }

    /** @param list<string> $p */
    private static function turn(array &$p, mixed $turn, string $outcome): void
    {
        if (! is_array($turn) || ($turn['state'] ?? null) !== 'settled' || ($turn['outcome'] ?? null) !== $outcome) {
            $p[] = 'the turn ended '.(is_array($turn) ? ($turn['state'] ?? '?').' '.($turn['outcome'] ?? '').' '.($turn['reason'] ?? '') : 'unrecorded').", not settled {$outcome}";
        }
    }

    /** @param list<array<string,mixed>> $events
     * @return array<string,mixed>|null */
    private static function last(array $events, string $type, mixed $thread): ?array
    {
        $found = null;
        foreach ($events as $e) {
            if (($e['type'] ?? null) === $type && ($e['thread'] ?? null) === $thread) {
                $found = $e;
            }
        }

        return $found;
    }

    /** @param list<int> $xs
     * @return list<int> */
    private static function sorted(array $xs): array
    {
        sort($xs);

        return $xs;
    }
}
