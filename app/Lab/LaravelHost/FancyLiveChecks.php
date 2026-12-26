<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/**
 * Judges one fancy-live capture: particle-academy/fancy-live in a real host
 * (the starter kit, the candidate, the host half in
 * lanes/laravel-host/fancy-live/host), publishing to the lab's fake Pusher
 * HTTP API (aux-server.php).
 *
 * Every signature is RECOMPUTED here from the fixture's credentials and the
 * bytes observed, from the Pusher protocol itself (channel auth:
 * HMAC-SHA256 of `socket_id:channel[:channel_data]`; HTTP API: HMAC-SHA256 of
 * `POST\n<path>\n<sorted query without auth_signature>`, with body_md5 the MD5
 * of the exact body). Nothing the package says about its own signatures is
 * trusted.
 */
final class FancyLiveChecks implements PackageChecks
{
    public const REPO = 'fancy-live';

    public const STEPS = ['auth-private', 'auth-denied', 'auth-presence', 'publish-wire', 'publish-limits', 'failure-handling', 'secret-hygiene', 'host-boots', 'versions'];

    /** Steps whose evidence comes (wholly or partly) from the served host. */
    private const LIVE = ['auth-private', 'auth-denied', 'auth-presence', 'publish-wire', 'secret-hygiene'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'channel auth is signed only after the host authenticated and authorized, every signature verifies against the Pusher protocol, a broadcast is one signed request carrying the bytes it signed, the documented limits are refused before anything is sent, failures carry a fixed reason and nothing secret, and the secret never reached a response, a log or a dump.';
    }

    public static function evaluate(array $run): array
    {
        $doc = LaravelHostScenarios::load(self::REPO);
        $cred = $doc['credentials'];
        $book = new StepBook(self::STEPS, (array) ($run['inproc']['scenarios'] ?? []));
        $live = (array) ($run['live'] ?? []);
        $visible = $book->unknownWhenInvisible($run, self::LIVE);
        $socket = (string) $doc['live']['socket_id'];
        $sign = static fn (string $message): string => $cred['key'].':'.hash_hmac('sha256', $message, $cred['secret']);
        $json = static fn (mixed $r): ?array => is_array($r) ? (is_array($d = json_decode((string) ($r['body'] ?? ''), true)) ? $d : null) : null;
        $alpha = $live['rooms']['alpha']['id'] ?? null;
        // Refused: a 401 or 403, or (a guest, under the host's auth middleware,
        // whose JSON errors cover only api/*) the redirect to the host's
        // login. Never a signature.
        $refused = static fn (mixed $r): bool => is_array($r) && ! str_contains((string) ($r['body'] ?? ''), '"auth"')
            && (in_array($r['status'] ?? null, [401, 403], true) || (($r['status'] ?? null) === 302 && str_ends_with((string) ($r['location'] ?? ''), '/login')));

        // ------------------------------------------------------------ auth-private
        $s = 'auth-private';
        if ($visible) {
            if (($g = $book->live($s, 'guest', $live['guest'] ?? null)) !== null && ! $refused($g)) {
                $book->problem($s, 'live guest: a guest was not refused a private channel (got '.StepBook::short($g['status'] ?? null).')');
            }
            if (($l = $book->live($s, 'login', $live['login'] ?? null)) !== null) {
                $book->is($s, 'live login', $l['status'] ?? null, 200, 'the owner signs in through Fortify');
            }
            if (($r = $book->live($s, 'private_own', $live['private_own'] ?? null)) !== null) {
                $body = $json($r);
                $book->is($s, 'live private_own', $r['status'] ?? null, 200, 'the owner is authorized for their own room');
                $book->is($s, 'live private_own', $body['auth'] ?? null, $sign($socket.':private-room.'.$alpha),
                    'the signature must be key:HMAC-SHA256(secret, "socket_id:channel")');
                if (array_key_exists('channel_data', (array) $body)) {
                    $book->problem($s, 'live private_own: a private channel answer carries channel_data');
                }
            }
            if (($r = $book->live($s, 'private_jsonp', $live['private_jsonp'] ?? null)) !== null) {
                if (str_contains((string) ($r['body'] ?? ''), 'lab_jsonp_probe') || ! is_array($json($r))) {
                    $book->problem($s, 'live private_jsonp: a callback parameter turned the answer into JSONP');
                }
            }
        }

        // ------------------------------------------------------------- auth-denied
        $s = 'auth-denied';
        if ($visible) {
            foreach (['private_other' => 'another user\'s room', 'encrypted' => 'an encrypted channel', 'bad_socket' => 'a malformed socket id'] as $key => $what) {
                if (($r = $book->live($s, $key, $live[$key] ?? null)) !== null && ! $refused($r)) {
                    $book->problem($s, "live {$key}: {$what} was not refused (got ".StepBook::short($r['status'] ?? null).')');
                }
            }
        }
        $denied = 'Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException';
        if (($o = $book->obs($s, 'guard-no-user')) !== null) {
            if (! str_starts_with((string) ($o['threw'] ?? ''), $denied)) {
                $book->problem($s, 'guard-no-user: with no authenticated user the package signed a channel an allow-all policy covers (got '.StepBook::short($o['threw'] ?? null).')');
            }
            $book->is($s, 'guard-no-user', $o['policy_calls'] ?? null, 0, 'the host policy is not even asked without a user');
        }
        if (($o = $book->obs($s, 'guard-policy-denies')) !== null && ! str_starts_with((string) ($o['threw'] ?? ''), $denied)) {
            $book->problem($s, 'guard-policy-denies: the host policy refused and the package answered anyway ('.StepBook::short($o['answer'] ?? null).')');
        }
        if (($o = $book->obs($s, 'guard-public-channel')) !== null) {
            foreach (['plain' => 'a channel with no private- or presence- prefix', 'private-encrypted-plain' => 'an encrypted channel'] as $channel => $what) {
                if (! str_starts_with((string) ($o['threw'][$channel] ?? ''), $denied)) {
                    $book->problem($s, "guard-public-channel: {$what} was signed");
                }
            }
        }

        // ----------------------------------------------------------- auth-presence
        $s = 'auth-presence';
        if ($visible && ($r = $book->live($s, 'presence', $live['presence'] ?? null)) !== null) {
            $body = (array) $json($r);
            $data = json_decode((string) ($body['channel_data'] ?? ''), true);
            $owner = $live['rooms']['alpha']['owner_id'] ?? 'unset';
            $book->is($s, 'live presence', $r['status'] ?? null, 200, 'the owner joins their room\'s lobby');
            $book->is($s, 'live presence', $data['user_id'] ?? null, $owner, 'the presence identity is the signed-in user, not the user_id the request supplied');
            $book->is($s, 'live presence', $data['user_info'] ?? null, $doc['live']['presence_info'], 'user_info is the host policy\'s metadata, exactly');
            $book->is($s, 'live presence', $body['auth'] ?? null, $sign($socket.':presence-lobby.'.$alpha.':'.($body['channel_data'] ?? '')),
                'the presence signature covers socket_id:channel:channel_data, byte for byte');
        }
        if (($o = $book->obs($s, 'presence-identity')) !== null) {
            $answer = (array) ($o['answer'] ?? []);
            $data = json_decode((string) ($answer['channel_data'] ?? ''), true);
            $book->is($s, 'presence-identity', $data['user_id'] ?? null, $o['user_id'] ?? 'unset', 'neither a user_id nor a channel_data input replaces the authenticated identity');
            $book->is($s, 'presence-identity', $data['user_info'] ?? null, ['name' => $o['name'] ?? null], 'user_info is what the policy returned');
            $book->is($s, 'presence-identity', $answer['auth'] ?? null, $sign($o['socket_id'].':'.$o['channel'].':'.($answer['channel_data'] ?? '')), 'the signature covers the exact channel_data returned');
        }

        // ------------------------------------------------------------ publish-wire
        $s = 'publish-wire';
        $wire = static function (string $id, array $requests, array $channels, array $data, ?string $socketId) use ($book, $s, $cred): void {
            if (count($requests) !== 1) {
                $book->problem($s, "{$id}: one broadcast must be exactly one request to the API (got ".count($requests).')');

                return;
            }
            $req = $requests[0];
            parse_str((string) ($req['query'] ?? ''), $q);
            $book->is($s, $id, $req['method'] ?? null, 'POST', 'events are POSTed');
            $book->is($s, $id, $req['path'] ?? null, '/apps/'.$cred['app_id'].'/events', 'to the app\'s events path');
            $book->is($s, $id, $q['auth_key'] ?? null, $cred['key'], 'auth_key is the public key');
            $book->is($s, $id, $q['auth_version'] ?? null, '1.0', 'auth_version is 1.0');
            $book->is($s, $id, $q['body_md5'] ?? null, md5((string) ($req['body'] ?? '')), 'body_md5 is the MD5 of the exact bytes sent');
            $ts = (int) ($q['auth_timestamp'] ?? 0);
            if (abs($ts - (int) ($req['at'] ?? 0)) > 60) {
                $book->problem($s, "{$id}: auth_timestamp is not the time of sending");
            }
            $signed = $q;
            unset($signed['auth_signature']);
            ksort($signed);
            $string = 'POST'."\n".($req['path'] ?? '')."\n".implode('&', array_map(static fn (string $k): string => $k.'='.$signed[$k], array_keys($signed)));
            $book->is($s, $id, $q['auth_signature'] ?? null, hash_hmac('sha256', $string, $cred['secret']), 'auth_signature is HMAC-SHA256 over the method, path and sorted query');
            $body = json_decode((string) ($req['body'] ?? ''), true);
            $book->is($s, $id, $body['channels'] ?? null, $channels, 'every channel, as the host named it');
            $book->is($s, $id, is_string($body['data'] ?? null) ? json_decode($body['data'], true) : 'not a JSON string', $data, 'data is the payload, JSON-encoded as a string');
            $book->is($s, $id, $body['socket_id'] ?? null, $socketId, 'the sender\'s socket is excluded');
            if (str_contains((string) json_encode($req), $cred['secret'])) {
                $book->problem($s, "{$id}: the request carried the secret");
            }
        };
        if ($visible && ($t = $book->live($s, 'touch', $live['touch'] ?? null)) !== null) {
            $book->is($s, 'live touch', $t['status'] ?? null, 202, 'the host action that broadcasts succeeded');
            $wire('live touch', (array) ($live['touch_requests'] ?? []), ['private-room.'.$alpha], ['revision' => $doc['live']['revision']], $doc['live']['sender_socket']);
            $name = json_decode((string) (($live['touch_requests'][0]['body'] ?? '')), true)['name'] ?? null;
            $book->is($s, 'live touch', $name, 'room.touched', 'the event goes out under the host\'s broadcastAs name');
        }
        if (($o = $book->obs($s, 'publish-direct')) !== null) {
            $book->is($s, 'publish-direct', array_key_exists('threw', $o) ? $o['threw'] : 'absent', null, 'a valid broadcast does not throw');
            $wire('publish-direct', (array) ($o['requests'] ?? []), ['private-room.41', 'presence-lobby.41'], ['revision' => 'rev-direct'], '555.666');
        }

        // ---------------------------------------------------------- publish-limits
        $s = 'publish-limits';
        foreach (['limit-payload' => 'payload_too_large', 'limit-channels' => 'invalid_channels', 'limit-reserved-event' => 'invalid_event',
            'limit-encrypted' => 'invalid_channel', 'limit-duplicate' => 'duplicate_channels'] as $id => $reason) {
            if (($o = $book->obs($s, $id)) !== null) {
                $book->is($s, $id, $o['reason'] ?? null, $reason, 'refused with its fixed reason');
                $book->is($s, $id, count((array) ($o['requests'] ?? [])), 0, 'refused before anything is sent');
            }
        }

        // -------------------------------------------------------- failure-handling
        $s = 'failure-handling';
        $broadcastFailed = static fn (string $reason): string => 'Illuminate\Broadcasting\BroadcastException: FancyLive: '.$reason.'.';
        foreach (['fail-http-500' => 500, 'fail-http-401' => 401] as $id => $status) {
            if (($o = $book->obs($s, $id)) !== null) {
                $book->is($s, $id, $o['threw'] ?? null, $broadcastFailed('publish_http_error'), "an HTTP {$status} is a fixed publish_http_error, never success");
                $book->is($s, $id, count((array) ($o['requests'] ?? [])), 1, 'sent once, never retried');
            }
        }
        if (($o = $book->obs($s, 'fail-redirect')) !== null) {
            $book->is($s, 'fail-redirect', count((array) ($o['requests'] ?? [])), 1, 'a redirect is not followed (the signed request goes nowhere but the operator\'s endpoint)');
            $book->is($s, 'fail-redirect', $o['threw'] ?? null, $broadcastFailed('publish_http_error'), 'a redirect is a failure');
        }
        if (($o = $book->obs($s, 'fail-unreachable')) !== null) {
            $book->is($s, 'fail-unreachable', $o['threw'] ?? null, $broadcastFailed('publish_transport_failed'), 'an unreachable endpoint is publish_transport_failed');
            if (($o['elapsed_ms'] ?? PHP_INT_MAX) > 5000) {
                $book->problem($s, 'fail-unreachable: a refused connection took '.StepBook::short($o['elapsed_ms'] ?? null).' ms (bounded timeout, no retry)');
            }
        }
        if (($o = $book->obs($s, 'fail-bad-config')) !== null) {
            $book->is($s, 'fail-bad-config', $o['reasons'] ?? null, ['path' => 'invalid_configuration', 'query' => 'invalid_configuration', 'userinfo' => 'invalid_configuration',
                'scheme' => 'invalid_configuration', 'ok' => null], 'an endpoint with a path, a query, credentials or a non-HTTP scheme is refused; the API root is accepted');
        }

        // ---------------------------------------------------------- secret-hygiene
        $s = 'secret-hygiene';
        $secret = (string) $cred['secret'];
        if ($visible) {
            $book->look($s);
            $bodies = $live['bodies'] ?? null;
            if (! is_array($bodies) || $bodies === [] || ! array_is_list($bodies)) {
                $book->problem($s, 'live response bodies were not captured');
            }
            foreach (is_array($bodies) ? $bodies : [] as $i => $body) {
                if (! is_string($body)) {
                    $book->problem($s, "live response #{$i} is missing its body evidence");
                } elseif (str_contains($body, $secret)) {
                    $book->problem($s, "live response #{$i} carried the app secret to the browser");
                }
            }
            if (! isset($live['log']) || ! is_string($live['log'])) {
                $book->problem($s, 'the host log was not captured');
            } elseif (str_contains($live['log'], $secret)) {
                $book->problem($s, 'the host\'s log holds the app secret');
            }
        }
        foreach (['fail-http-500', 'fail-http-401', 'fail-redirect', 'fail-unreachable'] as $id) {
            $threw = (string) ($run['inproc']['scenarios'][$id]['threw'] ?? '');
            if (str_contains($threw, $secret) || str_contains($threw, 'auth_signature') || str_contains($threw, 'http://')) {
                $book->problem($s, "{$id}: the failure message carries the secret, the signature or the signed URL");
            }
        }
        if (($o = $book->obs($s, 'secret-debug')) !== null) {
            foreach (['var_dump', 'print_r', 'failure'] as $key) {
                if (str_contains((string) ($o[$key] ?? ''), $secret)) {
                    $book->problem($s, "secret-debug: {$key} of the configuration shows the secret");
                }
            }
            if (! str_contains((string) ($o['var_dump'] ?? ''), '[redacted]')) {
                $book->problem($s, 'secret-debug: var_dump shows no redacted secret, so the dump did not go through the package\'s debug view');
            }
        }

        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }
}
