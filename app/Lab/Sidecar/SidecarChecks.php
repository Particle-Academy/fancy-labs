<?php

declare(strict_types=1);

namespace App\Lab\Sidecar;

/**
 * Judge one `sidecar-auth` run: what the Laravel host sent and got back
 * (lanes/sidecar/host-driver.php), against what the sidecar recorded about each
 * request (its events) and what it logged.
 *
 * Pure: no process, no file. Every scenario is a step on the run page.
 *
 * ## "Refused before the body is read" is measured, not believed
 *
 * Each sidecar records, at the moment the response STARTS, how much of the body
 * had reached the application: the Python server counts `receive()` calls and
 * the bytes they returned; the Node app records `readableDidRead`, the body
 * listeners and the bytes. A refusal passes only when all of that is zero AND
 * the request carried a body (a refusal of an empty request proves nothing).
 * The valid calls are the positive control: their handler must have read every
 * byte, so a counter that always says zero fails the run.
 */
final class SidecarChecks
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private const RID = '/^[A-Za-z0-9._:-]{1,128}$/D';

    /**
     * Every scenario the driver sends, in its order, and what must happen.
     *
     * @var array<string, array{status:int, reason?:string, kid?:string, after_window?:bool, before_window?:bool, request_id?:bool, uuid?:bool}>
     */
    public const SCENARIOS = [
        'rotation-previous-in-window' => ['status' => 200, 'kid' => 'previous', 'before_window' => true],
        'valid' => ['status' => 200, 'kid' => 'current', 'request_id' => true],
        'unsafe-request-id' => ['status' => 200, 'kid' => 'current', 'uuid' => true],
        'missing' => ['status' => 401, 'reason' => 'missing'],
        'tampered' => ['status' => 401, 'reason' => 'bad_signature'],
        'wrong-audience' => ['status' => 401, 'reason' => 'wrong_audience'],
        'expired' => ['status' => 401, 'reason' => 'expired'],
        'replayed' => ['status' => 401, 'reason' => 'replayed'],
        'rotation-current' => ['status' => 200, 'kid' => 'current', 'before_window' => true],
        'rotation-previous-held-after-window' => ['status' => 401, 'reason' => 'bad_signature', 'kid' => 'previous', 'after_window' => true],
        'rotation-previous-fresh-after-window' => ['status' => 401, 'reason' => 'bad_signature', 'kid' => 'previous', 'after_window' => true],
        'rotation-current-after-window' => ['status' => 200, 'kid' => 'current', 'after_window' => true],
    ];

    /**
     * @param  array<string,mixed>  $driver  the driver's result
     * @param  list<array<string,mixed>>  $events  the sidecar's events
     * @param  array{sidecar:string, request_id_prefix:string, accept_until:int, previous_kid:string, current_kid:string, unsafe_request_id:string}  $context
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, array $events, string $sidecarLog, array $context): array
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
        $byScenario = [];
        foreach ($events as $event) {
            $byScenario[(string) ($event['scenario'] ?? '')][] = $event;
        }
        foreach (array_diff(array_keys($byScenario), array_keys(self::SCENARIOS)) as $stray) {
            $failures[] = ['check' => 'event', 'step' => null, 'detail' => "the sidecar recorded a request for no scenario ('{$stray}')"];
        }

        $logLines = preg_split('/\R/', $sidecarLog) ?: [];
        $steps = [];
        $index = 0;

        foreach (self::SCENARIOS as $name => $want) {
            $problems = [];
            $row = $rows[$name] ?? null;
            $seen = $byScenario[$name] ?? [];
            $event = count($seen) === 1 ? $seen[0] : null;
            $text = '';

            if ($row === null) {
                $problems[] = 'the host never sent it';
            } elseif (isset($row['error'])) {
                $problems[] = 'the host\'s call failed: '.$row['error'];
            } else {
                $response = (array) ($row['response'] ?? []);
                $status = (int) ($response['status'] ?? 0);
                $json = is_array($response['json'] ?? null) ? $response['json'] : [];
                $text = (string) $status;

                if ($status !== $want['status']) {
                    $problems[] = "expected {$want['status']}, got {$status}";
                }

                if (isset($want['reason'])) {
                    // fancy-service-token 0.2.0: the reason is in WWW-Authenticate,
                    // and the body is the Fancy error envelope, nothing else.
                    $reason = preg_match('/^FancyServiceToken error="([a-z_]+)"$/D', (string) ($response['www_authenticate'] ?? ''), $m) === 1 ? $m[1] : '';
                    $text .= ' '.$reason;
                    if ($reason !== $want['reason']) {
                        $problems[] = "WWW-Authenticate named '{$reason}', expected {$want['reason']}";
                    }
                    $keys = array_keys($json);
                    sort($keys);
                    if ($keys !== ['error', 'message', 'requestId']) {
                        $problems[] = 'the refusal body is not the error envelope {error, message, requestId}: it has '.(implode(', ', $keys) ?: 'nothing');
                    }
                    if (($json['error'] ?? null) !== 'service_token_refused') {
                        $problems[] = "the refusal error was '".(is_string($json['error'] ?? null) ? $json['error'] : '')."', expected service_token_refused";
                    }
                    if (! is_string($json['message'] ?? null) || trim($json['message']) === '') {
                        $problems[] = 'the refusal has no message';
                    }
                    if (! is_string($json['requestId'] ?? null) || preg_match(self::RID, $json['requestId']) !== 1) {
                        $problems[] = 'the refusal requestId is missing or unsafe';
                    }
                    if (! str_contains(strtolower((string) ($response['cache_control'] ?? '')), 'no-store')) {
                        $problems[] = 'the refusal is not Cache-Control: no-store';
                    }
                    if (! self::logHas($logLines, ['service token refused: '.$want['reason']])) {
                        $problems[] = "the sidecar log has no line 'service token refused: {$want['reason']}'";
                    }
                }

                if (isset($want['kid'])) {
                    $kid = $want['kid'] === 'previous' ? $context['previous_kid'] : $context['current_kid'];
                    $sentKid = $row['token']['kid'] ?? null;
                    if ($sentKid !== $kid) {
                        $problems[] = "the token was signed with key '".($sentKid ?? 'none')."', expected the {$want['kid']} key '{$kid}'";
                    }
                }

                $sentAt = (int) ($row['sent_at'] ?? 0);
                if (($want['after_window'] ?? false) && $sentAt <= $context['accept_until']) {
                    $problems[] = "sent at {$sentAt}, inside the previous key's window (accept_until {$context['accept_until']}), so it proves nothing about after it";
                }
                if (($want['before_window'] ?? false) && $sentAt > $context['accept_until']) {
                    $problems[] = "sent at {$sentAt}, after the previous key's window closed (accept_until {$context['accept_until']})";
                }

                if ($want['request_id'] ?? false) {
                    $rid = $context['request_id_prefix'].'-valid';
                    if (($json['request_id'] ?? null) !== $rid) {
                        $problems[] = "the handler returned request id '".(string) ($json['request_id'] ?? '')."', expected the incoming {$rid}";
                    }
                    if ($event !== null && ($event['handler_request_id'] ?? null) !== $rid) {
                        $problems[] = 'the sidecar handler saw request id \''.(string) ($event['handler_request_id'] ?? '')."', expected {$rid}";
                    }
                    if (! self::logHas($logLines, ['rid='.$rid, 'ocr'])) {
                        $problems[] = "no sidecar log line from the handler carries rid={$rid}";
                    }
                }

                if ($want['uuid'] ?? false) {
                    $rid = (string) ($json['request_id'] ?? '');
                    if (preg_match(self::UUID, $rid) !== 1 || $rid === $context['unsafe_request_id']) {
                        $problems[] = "the unsafe incoming request id was not replaced by a UUID (the sidecar saw '{$rid}')";
                    }
                }
            }

            if ($event === null) {
                $problems[] = 'expected exactly one sidecar event, saw '.count($seen);
            } else {
                $problems = [...$problems, ...self::bodyProblems($want, $event, $context['sidecar'])];
                $start = (array) ($event['at_response_start'] ?? []);
                $text .= sprintf('; body %d of %d bytes read by the app when the response started', (int) ($start['body_bytes_to_app'] ?? 0), (int) ($event['content_length'] ?? 0));
            }

            $pass = $problems === [];
            $steps[] = ['index' => $index, 'call' => $name, 'by' => 'laravel to '.$context['sidecar'], 'pass' => $pass, 'problems' => $problems, 'text' => trim($text)];
            if (! $pass) {
                $failures[] = ['check' => 'scenario', 'step' => $index, 'detail' => $name.': '.implode('; ', $problems)];
            }
            $index++;
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /**
     * @param  array<string,mixed>  $want
     * @param  array<string,mixed>  $event
     * @return list<string>
     */
    private static function bodyProblems(array $want, array $event, string $sidecar): array
    {
        $problems = [];
        $length = (int) ($event['content_length'] ?? 0);
        $start = (array) ($event['at_response_start'] ?? []);
        $bytes = (int) ($start['body_bytes_to_app'] ?? -1);

        if ((int) ($event['status'] ?? 0) !== $want['status']) {
            $problems[] = 'the sidecar recorded status '.(int) ($event['status'] ?? 0);
        }

        if ($want['status'] !== 200) {
            if ($length <= 0) {
                $problems[] = 'the request carried no body, so a refusal before reading it proves nothing';
            }
            if (($event['handler_entered'] ?? false) === true) {
                $problems[] = 'the sidecar handler ran for a refused call';
            }
            $read = $sidecar === 'python'
                ? $bytes !== 0 || (int) ($start['receive_calls'] ?? -1) !== 0
                : $bytes !== 0 || ($start['did_read'] ?? true) !== false || (int) ($start['body_listeners'] ?? -1) !== 0;
            if ($read) {
                $problems[] = 'the application had touched the body before the refusal ('.json_encode($start).')';
            }

            return $problems;
        }

        if (($event['handler_entered'] ?? false) !== true) {
            $problems[] = 'the sidecar handler never ran';
        }
        // The positive control: an accepted call's handler read every byte.
        if ($length <= 0 || $bytes !== $length) {
            $problems[] = "the handler did not read the whole body ({$bytes} of {$length} bytes), so the body counter is not shown to count";
        }

        return $problems;
    }

    /** @param list<string> $lines @param list<string> $needles */
    private static function logHas(array $lines, array $needles): bool
    {
        foreach ($lines as $line) {
            if (array_filter($needles, static fn (string $n): bool => ! str_contains($line, $n)) === []) {
                return true;
            }
        }

        return false;
    }
}
