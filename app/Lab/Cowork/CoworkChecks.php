<?php

declare(strict_types=1);

namespace App\Lab\Cowork;

/**
 * Judge one `cowork` run from the driver's facts (lanes/cowork/driver.mjs).
 * Pure: no process, no file. Every check is a step on the run page.
 *
 * The driver records what each headless peer SAW (its DOM, its session
 * snapshot, every websocket frame and every /cowork request body it sent or
 * received) and what the server ANSWERED; this decides what that means.
 *
 * Reasons and statuses are the shared wire contract's
 * (.ai/plans/human-cobrowse-and-chat.md section 11).
 */
final class CoworkChecks
{
    /** Every step, in the order the run page lists them. */
    public const STEPS = [
        'nothing-until-configured',
        'consent-none',
        'consent-notify',
        'consent-accept',
        'ranked-precedence',
        'follow-leader',
        'drive-needs-control',
        'independent-views',
        'masked-fields',
        'middleware-denials',
        // Mirrored co-work (draft amendment of cowork-laravel-v2, 2026-11-15).
        'mutual-follow-same-route',
        'shared-field-textarea',
        'shared-field-contenteditable',
        'session-scope-ranking',
        'inline-objects-stable',
        'early-joined-channel',
        'late-join-seen',
        'starter-leaves-session-expires',
    ];

    /** The driver row each mirrored step is judged from (one browser pair carries several). */
    private const ROW_OF = [
        'mutual-follow-same-route' => 'mirrored-textarea',
        'shared-field-textarea' => 'mirrored-textarea',
        'shared-field-contenteditable' => 'mirrored-contenteditable',
        'session-scope-ranking' => 'mirrored-textarea',
        'inline-objects-stable' => 'mirrored-textarea',
        'early-joined-channel' => 'mirrored-textarea',
        'late-join-seen' => 'mirrored-textarea',
        'starter-leaves-session-expires' => 'mirrored-expiry',
    ];

    /**
     * How long a shared-field value may take to reach the other page: each report
     * is one serial publish, and the 2026-11-15 reproduction measured a 16-character
     * burst draining over about 16 s (1 to 2 s per publish on this host).
     */
    public const MIRRORED_APPLY_MS = 40000;

    /** The spec's presence idle, configured short for the expiry check, and the client heartbeat under it. */
    public const MIRRORED_PRESENCE_IDLE_MS = 6000;

    public const MIRRORED_HEARTBEAT_MS = 2000;

    /** A late join must be seen by both pages within this, with no reload. */
    public const LATE_JOIN_MS = 10000;

    /** How far either side of the hand-back the driver probes, in ms (see the brief). */
    public const HAND_BACK_MARGIN_MS = 400;

    /** cowork-latency-start */
    /**
     * How long the driver waits for one cursor or activity to arrive, and the p95
     * a run must meet over CURSOR_SAMPLES single moves. Server-routed presence
     * pays one publish per cursor; on the lab host (PHP's built-in server, one
     * request at a time, a new TLS handshake to the socket service per publish)
     * that publish is the cost. Measured on run 715 (20 single moves): p50 1751 ms, p95 1846 ms. CURSOR_P95_MS is that p95 plus about 35 percent; CURSOR_WAIT_MS covers a three-move wiggle queued at that p95 (about 5.6 s) with margin.
     */
    public const CURSOR_WAIT_MS = 8000;

    public const CURSOR_P95_MS = 2500;

    public const CURSOR_SAMPLES = 20;
    /** cowork-latency-end */

    /**
     * How long the masked-field scenario lets the sender's queue drain before it
     * judges the wire. Every keystroke in a masked field is one `activity` intent and
     * every unmasked one a `field` intent, each one serial publish: run 715 measured
     * 29 activity intents spanning 36.6 s. This run sends about 48 (17 + 15 + 16), so
     * about 60 s at 1.25 s each; twice that, so a slow publish cannot cut the capture short.
     */
    public const MASKED_DRAIN_MS = 120000;

    private const UNBOUND = ['identify', 'members', 'authorize', 'config'];

    /**
     * @param  array<string,mixed>  $driver  the driver's result
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver): array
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
            $row = $rows[self::ROW_OF[$name] ?? $name] ?? null;
            if ($row === null) {
                $problems = ['the driver never ran this scenario'];
            } elseif (is_string($row['error'] ?? null)) {
                $problems = ['the scenario stopped: '.$row['error']];
            } else {
                $problems = match ($name) {
                    'nothing-until-configured' => self::unconfigured($row),
                    'consent-none' => self::consent($row, 'none'),
                    'consent-notify' => self::consent($row, 'notify'),
                    'consent-accept' => self::consent($row, 'accept'),
                    'ranked-precedence' => self::ranked($row),
                    'follow-leader' => self::follow($row),
                    'drive-needs-control' => self::drive($row),
                    'independent-views' => self::independent($row),
                    'masked-fields' => self::masked($row),
                    'middleware-denials' => self::denials($row),
                    'mutual-follow-same-route' => self::mutualFollow((array) ($row['mutual'] ?? [])),
                    'shared-field-textarea', 'shared-field-contenteditable' => self::sharedField((array) ($row['shared'] ?? [])),
                    'session-scope-ranking' => self::sessionRanking((array) ($row['ranking'] ?? [])),
                    'inline-objects-stable' => self::inlineObjects((array) ($row['inline'] ?? [])),
                    'early-joined-channel' => self::earlyChannel((array) ($row['early'] ?? [])),
                    'late-join-seen' => self::lateJoin((array) ($row['late'] ?? [])),
                    'starter-leaves-session-expires' => self::expiry($row),
                };
            }
            $steps[] = ['call' => $name, 'pass' => $problems === [], 'problems' => $problems, 'facts' => $row];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $name, 'step' => $index + 1, 'detail' => $problem];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @param array<string,mixed>|null $answer
     * @return list<string> */
    private static function refused(?array $answer, int $status, string $reason, string $what): array
    {
        if (! is_array($answer)) {
            return ["{$what}: no answer was recorded"];
        }
        $got = (int) ($answer['status'] ?? 0);
        $why = $answer['reason'] ?? null;

        return $got === $status && $why === $reason ? [] : ["{$what}: expected {$status} {$reason}, got {$got} ".json_encode($why)];
    }

    /** @param array<string,mixed>|null $answer */
    private static function ok(?array $answer): bool
    {
        $status = (int) ($answer['status'] ?? 0);

        return $status >= 200 && $status < 300;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function unconfigured(array $r): array
    {
        $problems = [
            ...self::refused($r['start'] ?? null, 403, 'cowork.unconfigured.identity', 'start'),
            ...self::refused($r['join'] ?? null, 403, 'cowork.unconfigured.identity', 'join'),
            ...self::refused($r['intent'] ?? null, 403, 'cowork.unconfigured.identity', 'intent'),
            ...self::refused($r['channel'] ?? null, 403, 'cowork.unconfigured.identity', 'channel auth'),
        ];
        $doctor = (array) ($r['doctor'] ?? []);
        if ((int) ($doctor['exit'] ?? 0) === 0) {
            $problems[] = 'cowork:doctor exited 0 on a host with nothing bound';
        }
        foreach (self::UNBOUND as $contract) {
            if (! str_contains(strtolower((string) ($doctor['output'] ?? '')), $contract)) {
                $problems[] = "cowork:doctor did not name the unbound {$contract} contract";
            }
        }
        if (($r['session_created'] ?? false) === true) {
            $problems[] = 'a session was created with nothing bound';
        }

        return $problems;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function consent(array $r, string $mode): array
    {
        $problems = [];
        if (! self::ok($r['start'] ?? null)) {
            $problems[] = 'the subject could not start a session';
        }
        if ($mode === 'accept') {
            $problems = [...$problems, ...self::refused($r['join_before'] ?? null, 403, 'cowork.consent.pending', 'a join before consent')];
            if (! self::ok($r['consent'] ?? null)) {
                $problems[] = 'the subject could not consent';
            }
        }
        if (! self::ok($r['join'] ?? null)) {
            $problems[] = 'the second peer could not join'.($mode === 'accept' ? ' after consent' : '');
        }
        $indicator = (array) ($r['indicator'] ?? []);
        $want = $mode !== 'none';
        foreach (['subject', 'peer'] as $who) {
            if (($indicator[$who] ?? null) !== $want) {
                $problems[] = "the {$who}'s session indicator was ".(($indicator[$who] ?? null) ? 'shown' : 'not shown').' under consent '.$mode;
            }
        }
        if ((int) ($r['peers_seen'] ?? 0) < 2) {
            $problems[] = 'the subject never saw the second peer in the session (presence over the channel)';
        }

        return $problems;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function ranked(array $r): array
    {
        $p = [];
        if (($r['landed'] ?? null) !== true) {
            $p[] = "the admin's field write did not land in the user's page";
        }
        if (($r['attribute'] ?? null) !== 'ranked') {
            $p[] = 'the user page did not carry data-cowork-blocked="ranked" while blocked (got '.json_encode($r['attribute'] ?? null).')';
        }
        $blocked = (array) ($r['while_blocked'] ?? []);
        if (($blocked['typed_landed'] ?? true) !== false) {
            $p[] = "the user's real keystrokes reached the page while the admin had control";
        }
        if (($blocked['click_landed'] ?? true) !== false) {
            $p[] = "the user's real click reached the page while the admin had control";
        }
        if (($blocked['moved'] ?? false) !== true) {
            $p[] = "the user's pointer movement was blocked; it must stay free";
        }
        if ((int) ($blocked['user_intents_sent'] ?? 1) !== 0) {
            $p[] = 'the user sent '.(int) ($blocked['user_intents_sent'] ?? 0).' intent(s) to the server while blocked';
        }
        $before = (array) ($r['just_before'] ?? []);
        if (($before['typed_landed'] ?? true) !== false) {
            $p[] = 'typing '.self::HAND_BACK_MARGIN_MS.' ms before the hand-back reached the page';
        }
        $after = (array) ($r['just_after'] ?? []);
        if (($after['typed_landed'] ?? false) !== true) {
            $p[] = 'typing '.self::HAND_BACK_MARGIN_MS.' ms after the hand-back did not reach the page';
        }
        if (! array_key_exists('attribute', $after) || $after['attribute'] !== null) {
            $p[] = 'data-cowork-blocked was still set after the hand-back';
        }
        // From when the admin's write reached the user's page: idleMs counts from
        // the receiver's commit, which a remote socket service delivers late.
        $idle = (int) ($r['idle_ms'] ?? 0);
        $span = (int) ($r['blocked_until'] ?? 0) - (int) ($r['landed_at'] ?? 0);
        if ($idle <= 0 || abs($span - $idle) > 250) {
            $p[] = "the block ran {$span} ms from the admin's write landing in the user's page; the configured idleMs is {$idle}";
        }
        if ((($r['reblock'] ?? [])['typed_landed'] ?? true) !== false) {
            $p[] = "the admin's next action did not block the user again";
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function follow(array $r): array
    {
        $p = [];
        if (! self::ok($r['follow'] ?? null)) {
            $p[] = 'the follower could not follow the leader';
        }
        if (($r['leader_route'] ?? null) !== ($r['visited'] ?? '?')) {
            $p[] = "the leader's own page did not navigate";
        }
        if (($r['follower_route'] ?? null) !== ($r['visited'] ?? '?')) {
            $p[] = "the follower did not track the leader's visit: it is on ".json_encode($r['follower_route'] ?? null);
        }
        if (($r['unfollowed_route'] ?? null) === ($r['visited_after_unfollow'] ?? '?')) {
            $p[] = 'the follower still tracked the leader after unfollowing';
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function drive(array $r): array
    {
        $p = self::refused($r['before_grant'] ?? null, 409, 'cowork.denied.control', 'driving before the owner granted control');
        if (($r['landed_before_grant'] ?? true) !== false) {
            $p[] = "the driver's write landed in the owner's page before any grant";
        }
        $p = [...$p, ...self::refused($r['without_drive'] ?? null, 403, 'cowork.denied.authorize', 'driving without the drive ability')];
        if (! self::ok($r['grant'] ?? null)) {
            $p[] = 'the owner could not grant control';
        }
        if (! self::ok($r['after_grant'] ?? null)) {
            $p[] = 'driving after the grant was refused: '.json_encode($r['after_grant'] ?? null);
        }
        if (($r['landed_after_grant'] ?? false) !== true) {
            $p[] = "the driver's write did not land in the owner's page after the grant";
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function independent(array $r): array
    {
        $p = [];
        if (($r['routes'] ?? null) !== ['/a', '/b']) {
            $p[] = 'the peers were not on their own routes: '.json_encode($r['routes'] ?? null);
        }
        if (($r['cursor_seen_apart'] ?? true) !== false) {
            $p[] = "a peer on another route saw the other's cursor";
        }
        // The control: the same instrument does see a cursor on a shared route.
        if (($r['cursor_seen_together'] ?? false) !== true) {
            $p[] = 'peers on the same route never saw each other\'s cursor, so "no cursor apart" proves nothing'.self::clientEvents($r);
        }
        $latency = (array) ($r['latency'] ?? []);
        $arrived = (int) ($latency['arrived'] ?? 0);
        if ((int) ($latency['samples'] ?? 0) < self::CURSOR_SAMPLES || $arrived < (int) ($latency['samples'] ?? 0)) {
            $p[] = 'cursor latency: '.$arrived.' of '.(int) ($latency['samples'] ?? 0).' single moves arrived within '.self::CURSOR_WAIT_MS.' ms (want all '.self::CURSOR_SAMPLES.')';
        } elseif ((int) ($latency['p95_ms'] ?? PHP_INT_MAX) > self::CURSOR_P95_MS) {
            $p[] = 'cursor latency p95 '.(int) $latency['p95_ms'].' ms is over the '.self::CURSOR_P95_MS.' ms budget (p50 '.(int) ($latency['p50_ms'] ?? 0).' ms)';
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function masked(array $r): array
    {
        $p = [];
        foreach ((array) ($r['secrets_on_wire'] ?? ['(not recorded)']) as $where) {
            $p[] = 'a masked value went on the wire: '.$where;
        }
        if (($r['secret_in_peer_dom'] ?? true) !== false) {
            $p[] = "a masked value appeared in the other peer's page";
        }
        if (($r['active_indicator'] ?? false) !== true) {
            $p[] = 'the other peer never saw that a masked field was active'.self::clientEvents($r);
        }
        if (($r['control_on_wire'] ?? false) !== true) {
            $p[] = 'an UNMASKED value never showed up on the captured wire either, so the capture proves nothing';
        }
        if ((int) ($r['frames_captured'] ?? 0) === 0) {
            $p[] = 'no websocket frame was captured';
        }

        return $p;
    }

    /**
     * Cursors and the field-active indicator travel as client events
     * (whispers): when they never arrive, say what the sockets reported.
     *
     * @param  array<string,mixed>  $r
     */
    private static function clientEvents(array $r): string
    {
        $c = (array) ($r['client_events'] ?? []);
        if ($c === []) {
            return '';
        }
        $errors = (array) ($c['errors'] ?? []);

        return ' (client events: '.(int) ($c['client_sent'] ?? 0).' sent, '.(int) ($c['client_received'] ?? 0).' received'
            .($errors === [] ? '' : '; the socket server answered: '.implode(' | ', array_map('strval', $errors))).')';
    }

    /** @param array<string,mixed> $m
     * @return list<string> */
    private static function mutualFollow(array $m): array
    {
        $p = [];
        foreach (['admin' => 'bob', 'bob' => 'admin'] as $who => $other) {
            if ((((array) ($m['follow'] ?? []))[$who]['status'] ?? null) !== 200) {
                $p[] = "{$who} could not follow {$other}: ".json_encode(((array) ($m['follow'] ?? []))[$who] ?? null);
            }
            $sees = $m[$who.'_sees'] ?? null;
            if (! is_array($sees)) {
                $p[] = "{$who}'s page does not list {$other} at all";
            } elseif (($sees['route'] ?? null) !== (($m[$who.'_self'] ?? [])['route'] ?? '?')) {
                $p[] = "{$who}'s page puts {$other} on ".json_encode($sees['route'] ?? null).', not on its own route';
            }
            if ((($m[$who.'_self'] ?? [])['follows'] ?? null) !== $other) {
                $p[] = "{$who}'s page does not record that it follows {$other}";
            }
        }

        return $p;
    }

    /** @param array<string,mixed> $s
     * @return list<string> */
    private static function sharedField(array $s): array
    {
        $p = [];
        foreach (['admin_to_bob' => 'admin to bob', 'bob_to_admin' => 'bob to admin'] as $key => $label) {
            $d = (array) ($s[$key] ?? []);
            if ($d === []) {
                $p[] = "{$label}: not recorded";

                continue;
            }
            if (($d['final_accepted'] ?? false) !== true) {
                $p[] = "{$label}: the final typed value was never accepted (202) by the server";
            }
            if (($d['applied'] ?? false) !== true) {
                $p[] = "{$label}: never applied on the other page (it shows ".json_encode($d['receiver_value'] ?? null).', typed '.json_encode($d['typed_final'] ?? null).')';
            }
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function sessionRanking(array $r): array
    {
        $p = [];
        if ((int) ($r['typed_within_ms'] ?? PHP_INT_MAX) > 1500) {
            $p[] = 'bob typed '.(int) ($r['typed_within_ms'] ?? 0).' ms after the admin, not within the block';
        }
        if (($r['typed_landed'] ?? true) !== false) {
            $p[] = "bob's real keystrokes reached his page while the admin had control";
        }
        if (($r['blocked_attr'] ?? null) !== 'ranked') {
            $p[] = 'bob\'s page did not carry data-cowork-blocked="ranked" (got '.json_encode($r['blocked_attr'] ?? null).')';
        }
        if ((int) ($r['bob_zz_accepted'] ?? 1) !== 0) {
            $p[] = 'the server accepted (202) '.(int) ($r['bob_zz_accepted'] ?? 0).' of bob\'s blocked field intents';
        }

        return $p;
    }

    /** @param array<string,mixed> $i
     * @return list<string> */
    private static function inlineObjects(array $i): array
    {
        $p = [];
        foreach (['admin', 'bob'] as $who) {
            if ((int) (((array) ($i['starts'] ?? []))[$who] ?? 0) !== 1) {
                $p[] = "{$who}'s session started ".(int) (((array) ($i['starts'] ?? []))[$who] ?? 0).' times; it must start once however often the inline objects are rebuilt';
            }
            if ((int) (((array) ($i['renders'] ?? []))[$who] ?? 0) < 40) {
                $p[] = "{$who}'s page rendered too rarely to have rebuilt the inline objects";
            }
        }
        if ((int) ($i['unsubscribes'] ?? 1) !== 0) {
            $p[] = 'a page left the presence channel '.(int) ($i['unsubscribes'] ?? 0).' time(s) while staying in the session';
        }
        if ((int) ($i['member_removed'] ?? 1) !== 0) {
            $p[] = 'a peer that stayed was removed from presence '.(int) ($i['member_removed'] ?? 0).' time(s)';
        }

        return $p;
    }

    /** @param array<string,mixed> $e
     * @return list<string> */
    private static function earlyChannel(array $e): array
    {
        $p = [];
        if ((int) ($e['channel_early_ms'] ?? 0) < 1000) {
            $p[] = 'the later peer joined its channel only '.(int) ($e['channel_early_ms'] ?? 0).' ms before its transport attached (want at least 1000)';
        }
        if (($e['later_peer_lists_first'] ?? false) !== true) {
            $p[] = 'the peer whose channel was joined before its transport attached never lists the peer that was there first';
        }

        return $p;
    }

    /** @param array<string,mixed> $l
     * @return list<string> */
    private static function lateJoin(array $l): array
    {
        if (! self::ok($l['join'] ?? null)) {
            return ['the late join was refused: '.json_encode($l['join'] ?? null)];
        }
        $seen = $l['seen_ms'] ?? null;

        return $seen !== null && (int) $seen <= self::LATE_JOIN_MS ? [] : ['both pages never showed both people within '.self::LATE_JOIN_MS.' ms of the late join without a reload (admin: '
            .json_encode($l['admin_indicator'] ?? null).', bob: '.json_encode($l['bob_indicator'] ?? null).')'];
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function expiry(array $r): array
    {
        $p = [];
        $limit = (int) ($r['presence_idle_ms'] ?? 0) + 20000;
        if (($r['ended_after_ms'] ?? null) === null || (int) $r['ended_after_ms'] > $limit) {
            $p[] = 'the session did not end within '.$limit.' ms of the starter closing their browser (last re-sync: '.json_encode($r['last_sync'] ?? null).')';
        } elseif ((((array) ($r['last_sync'] ?? []))['reason'] ?? null) !== 'starter-left') {
            $p[] = 'the session ended, but not for the starter leaving: '.json_encode(((array) ($r['last_sync'] ?? []))['reason'] ?? null);
        }
        if (($r['bob_still_lists_admin'] ?? true) !== false) {
            $p[] = 'the remaining page still lists the starter';
        }

        return $p;
    }

    /** @param array<string,mixed> $r
     * @return list<string> */
    private static function denials(array $r): array
    {
        return [
            ...self::refused($r['off_origin'] ?? null, 422, 'cowork.denied.origin', 'an off-origin visit'),
            ...self::refused($r['oversize'] ?? null, 413, 'cowork.denied.size', 'an oversize field'),
            ...self::refused($r['rate'] ?? null, 429, 'cowork.denied.rate', 'an intent over the configured rate limit'),
            ...self::refused($r['host'] ?? null, 403, 'lab.host-refused', "the host middleware's refusal"),
            ...(self::ok($r['allowed'] ?? null) ? [] : ['a plain allowed intent was refused, so the denials prove nothing: '.json_encode($r['allowed'] ?? null)]),
        ];
    }
}
