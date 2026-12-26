<?php

declare(strict_types=1);

namespace App\Lab\HttpGuard;

/**
 * Judges one `http-guard` capture (HttpGuardRunner::capture): what the Laravel
 * host and the FastAPI host answered to every scenario, how many body bytes
 * each application had pulled when it answered, and what the npm normaliser
 * made of every response.
 *
 * Every expectation comes from lanes/http-guard/scenarios.json, which is
 * fancy-conformance rows authored from SPEC.md, or from SPEC.md's rules
 * directly (section 1 for the envelope, 2.1 for the 5xx sentence, 3.2 for the
 * body reads, 3.4 for the request id, 6 for the normaliser). Nothing is
 * captured from an implementation and replayed as the expectation.
 *
 * A scenario a host never answered fails every check that would have looked
 * at it ("never observed"), so a capture that lost a host cannot pass.
 */
final class HttpGuardChecks
{
    public const HOSTS = ['laravel', 'fastapi'];

    public const STEPS = [
        'guard-verdicts', 'refused-unread', 'envelope-schema', 'request-id', 'validation-errors', 'no-exception-text',
        'retry-after', 'renderer-verdicts', 'cross-host-parity', 'normaliser-laravel', 'normaliser-fastapi', 'versions',
    ];

    private const UUID4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    private const SAFE_ID = '/^[A-Za-z0-9._:-]{1,128}$/D';

    /** SPEC 2.1: the default sentence of every 5xx the scenarios produce. */
    private const FIVE_XX = [
        500 => 'Something went wrong on our side.',
        502 => 'A service this depends on did not respond.',
        503 => 'The service is unavailable right now.',
        504 => 'A service this depends on did not respond.',
    ];

    /**
     * @param  array<string,mixed>  $run
     * @param  list<array<string,mixed>>|null  $scenarios  defaults to the committed scenarios
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $run, ?array $scenarios = null): array
    {
        $scenarios ??= HttpGuardScenarios::all();
        $problems = array_fill_keys(self::STEPS, []);
        $looked = array_fill_keys(self::STEPS, 0);
        $add = static function (string $check, string $problem) use (&$problems): void {
            $problems[$check][] = $problem;
        };

        $response = static fn (string $host, string $id): ?array => is_array($run['hosts'][$host]['responses'][$id] ?? null) ? $run['hosts'][$host]['responses'][$id] : null;
        $generated = array_fill_keys(self::HOSTS, []);

        foreach ($scenarios as $s) {
            $id = (string) $s['id'];
            $expect = (array) $s['expect'];
            $rh = HttpGuardScenarios::requestIdHeader($s);
            $verdict = $s['group'] === 'guard' ? 'guard-verdicts' : 'renderer-verdicts';
            $passthrough = ($expect['passthrough'] ?? false) === true;
            $isPass = ($expect['pass'] ?? false) === true;
            $sent = HttpGuardScenarios::body($s);

            foreach (self::HOSTS as $host) {
                $r = $response($host, $id);
                $tag = "{$host} {$id}";
                if ($r === null) {
                    foreach ([$verdict, 'request-id', 'normaliser-'.$host] as $check) {
                        $add($check, "{$tag}: never observed");
                    }
                    if (isset($expect['bodyRead'])) {
                        $add('refused-unread', "{$tag}: never observed");
                    }

                    continue;
                }
                $status = (int) ($r['status'] ?? 0);
                $headers = array_change_key_case((array) ($r['headers'] ?? []), CASE_LOWER);
                $raw = (string) ($r['body'] ?? '');
                $body = json_decode($raw, true);
                $rid = is_string($headers[$rh] ?? null) ? $headers[$rh] : null;
                $isEnvelope = ! $passthrough && $status >= 400;

                // ---- the verdict against the row
                $looked[$verdict]++;
                if ($status !== (int) $expect['status']) {
                    $add($verdict, "{$tag}: status {$status}, the spec says {$expect['status']}");
                } elseif ($isPass) {
                    if (! is_array($body) || ($body['ok'] ?? null) !== true || ($body['bytes'] ?? null) !== strlen($sent) || ($body['sha256'] ?? null) !== hash('sha256', $sent)) {
                        $add($verdict, "{$tag}: the application did not receive the identical bytes (SPEC 3.2 step 4)");
                    }
                } elseif ($passthrough) {
                    foreach ((array) ($expect['keep'] ?? []) as $name => $value) {
                        if (($headers[strtolower((string) $name)] ?? null) !== $value) {
                            $add($verdict, "{$tag}: the returned response lost {$name} (SPEC 4.6: returned unchanged)");
                        }
                    }
                    if ($raw !== '') {
                        $add($verdict, "{$tag}: the returned response's empty body was rewritten");
                    }
                } else {
                    foreach ((array) ($expect['headers'] ?? []) as $name => $value) {
                        $want = self::rid($value, $rid);
                        if (($headers[strtolower((string) $name)] ?? null) !== $want && ! ($name === 'content-type' && self::media($headers['content-type'] ?? null) === $want)) {
                            $add($verdict, "{$tag}: header {$name} is ".var_export($headers[strtolower((string) $name)] ?? null, true).", the spec says {$want}");
                        }
                    }
                    $want = self::rid($expect['body'], $rid);
                    if ($body !== $want && ! self::sameJson($body, $want)) {
                        $add($verdict, "{$tag}: body ".self::short($raw).' is not the spec\'s '.self::short((string) json_encode($want, JSON_UNESCAPED_SLASHES)));
                    }
                }

                // ---- body reads (SPEC 3.2)
                if (isset($expect['bodyRead'])) {
                    $looked['refused-unread']++;
                    $read = $r['app_read'] ?? null;
                    $cap = (int) ((HttpGuardScenarios::load()['routes'][$s['route']] ?? [])['maxBodyBytes'] ?? 1048576);
                    $chunk = (int) (HttpGuardScenarios::load()['chunk_bytes'] ?? 16);
                    if (! is_int($read)) {
                        $add('refused-unread', "{$tag}: the host did not report how much body the application pulled");
                    } elseif ($expect['bodyRead'] === 'none' && $read !== 0) {
                        $add('refused-unread', "{$tag}: the application pulled {$read} body byte(s) before refusing; NOT ONE may be read");
                    } elseif ($expect['bodyRead'] === 'bounded' && $read > $cap + 1 + $chunk) {
                        $add('refused-unread', "{$tag}: the application pulled {$read} bytes; a bounded read stops at maxBodyBytes + 1 ({$cap} + 1) plus one {$chunk}-byte chunk");
                    } elseif ($expect['bodyRead'] === 'whole' && $read !== strlen($sent)) {
                        $add('refused-unread', "{$tag}: the positive control pulled {$read} of ".strlen($sent).' bytes, so the counter is not measuring');
                    }
                }

                // ---- request id (SPEC 3.4)
                $looked['request-id']++;
                $wantId = $isPass ? (string) $expect['requestId'] : ($passthrough ? '$rid' : (string) ($expect['body']['requestId'] ?? '$rid'));
                if ($rid === null || preg_match(self::SAFE_ID, $rid) !== 1) {
                    $add('request-id', "{$tag}: no usable {$rh} header on the response");
                } elseif ($wantId === '$rid') {
                    if (preg_match(self::UUID4, $rid) !== 1) {
                        $add('request-id', "{$tag}: the generated id {$rid} is not a lowercase UUID v4");
                    }
                    $inbound = $s['headers'][$rh] ?? null;
                    if ($inbound !== null && $rid === $inbound) {
                        $add('request-id', "{$tag}: the inbound id was reused when it may not be");
                    }
                    if (isset($generated[$host][$rid])) {
                        $add('request-id', "{$tag}: the id {$rid} was already used by {$generated[$host][$rid]}");
                    }
                    $generated[$host][$rid] = $id;
                } elseif ($rid !== $wantId) {
                    $add('request-id', "{$tag}: the id is {$rid}, the spec says {$wantId}");
                }
                if ($isEnvelope && (! is_array($body) || ($body['requestId'] ?? null) !== $rid)) {
                    $add('request-id', "{$tag}: the envelope's requestId ".var_export(is_array($body) ? ($body['requestId'] ?? null) : null, true).' is not the header\'s '.var_export($rid, true));
                }

                // ---- every error response is the envelope (SPEC 1)
                if ($isEnvelope) {
                    $looked['envelope-schema']++;
                    if (self::media($headers['content-type'] ?? null) !== 'application/json') {
                        $add('envelope-schema', "{$tag}: served as ".var_export($headers['content-type'] ?? null, true).', not application/json');
                    }
                    if (! is_array($body)) {
                        $add('envelope-schema', "{$tag}: the body is not JSON: ".self::short($raw));
                    } else {
                        foreach (EnvelopeSchema::problems($body) as $p) {
                            $add('envelope-schema', "{$tag}: {$p}");
                        }
                    }
                }

                // ---- 422s, and only 422s, carry errors (SPEC 1)
                if ($isEnvelope && is_array($body)) {
                    $looked['validation-errors']++;
                    $items = $body['errors'] ?? null;
                    if ($status === 422) {
                        if (! is_array($items) || $items === [] || ! array_is_list($items)) {
                            $add('validation-errors', "{$tag}: a 422 without an errors list");
                        } else {
                            $message = count($items) === 1 ? ($items[0]['message'] ?? null) : count($items).' fields need attention.';
                            if (($body['message'] ?? null) !== $message) {
                                $add('validation-errors', "{$tag}: a 422's message must be ".var_export($message, true));
                            }
                        }
                        if (($body['error'] ?? null) !== 'validation_failed') {
                            $add('validation-errors', "{$tag}: a 422's error is ".var_export($body['error'] ?? null, true).', not validation_failed');
                        }
                        if (array_key_exists('field', $body)) {
                            $add('validation-errors', "{$tag}: a 422 carries a top-level field; it uses errors");
                        }
                    } elseif ($items !== null) {
                        $add('validation-errors', "{$tag}: errors on a {$status}; only a 422 carries them");
                    }
                }

                // ---- a 5xx never carries exception text (SPEC 2.1, 4.2, 4.4)
                if ($status >= 500) {
                    $looked['no-exception-text']++;
                    $public = ($s['group'] === 'render') && (HttpGuardScenarios::load()['throws'][substr((string) $s['route'], 6)]['kind'] ?? null) === 'public'
                        && preg_match('/^[a-z][a-z0-9_]{0,63}$/D', (string) (HttpGuardScenarios::load()['throws'][substr((string) $s['route'], 6)]['error'] ?? '')) === 1;
                    $sentence = (self::FIVE_XX[$status] ?? self::FIVE_XX[500]).($rid !== null ? " If it keeps happening, quote reference {$rid}." : '');
                    if (! $public && (! is_array($body) || ($body['message'] ?? null) !== $sentence)) {
                        $add('no-exception-text', "{$tag}: a {$status}'s message must be the fixed sentence ".var_export($sentence, true).', got '.self::short(is_array($body) ? (string) ($body['message'] ?? '') : $raw));
                    }
                }
                foreach ((array) ($s['secrets'] ?? []) as $secret) {
                    $looked['no-exception-text']++;
                    $everything = (string) ($r['raw'] ?? '').$raw.json_encode($headers);
                    if (str_contains($everything, (string) $secret)) {
                        $add('no-exception-text', "{$tag}: what the application raised (".self::short((string) $secret).') reached the response');
                    }
                }

                // ---- retryAfter mirrors Retry-After (SPEC 1)
                if ($isEnvelope) {
                    $looked['retry-after']++;
                    $header = $headers['retry-after'] ?? null;
                    $delta = is_string($header) && preg_match('/^[0-9]{1,10}$/D', $header) === 1 ? (int) $header : null;
                    $inBody = is_array($body) && array_key_exists('retryAfter', $body) ? $body['retryAfter'] : null;
                    if ($delta !== $inBody) {
                        $add('retry-after', "{$tag}: Retry-After ".var_export($header, true).' but retryAfter '.var_export($inBody, true));
                    }
                }

                // ---- the normaliser over this very response (SPEC 6)
                $looked['normaliser-'.$host]++;
                if (! array_key_exists($id, (array) ($run['normalised'][$host] ?? []))) {
                    $add('normaliser-'.$host, "{$tag}: the normaliser was never run on it");
                } else {
                    $got = $run['normalised'][$host][$id];
                    $want = $s['normalised'] === null ? null : self::rid($s['normalised'], $rid);
                    if (! self::sameJson($got, $want)) {
                        $add('normaliser-'.$host, "{$tag}: normalised to ".self::short((string) json_encode($got, JSON_UNESCAPED_SLASHES)).', SPEC 6 gives '.self::short((string) json_encode($want, JSON_UNESCAPED_SLASHES)));
                    }
                }
            }

            // ---- cross-host parity: the same request, the same answer, modulo the id
            $looked['cross-host-parity']++;
            $l = $response('laravel', $id);
            $f = $response('fastapi', $id);
            if ($l === null || $f === null) {
                $add('cross-host-parity', "{$id}: never observed on ".($l === null ? 'laravel' : 'fastapi'));

                continue;
            }
            $view = static function (array $r) use ($rh, $passthrough): array {
                $h = array_change_key_case((array) ($r['headers'] ?? []), CASE_LOWER);
                $rid = $h[$rh] ?? null;
                $decoded = json_decode((string) ($r['body'] ?? ''), true);

                return [
                    'status' => $r['status'] ?? null,
                    'body' => $passthrough ? (string) ($r['body'] ?? '') : (is_array($decoded) ? self::unrid($decoded, is_string($rid) ? $rid : null) : (string) ($r['body'] ?? '')),
                    'retry-after' => $h['retry-after'] ?? null,
                    'media' => $passthrough ? null : self::media($h['content-type'] ?? null),
                ];
            };
            [$lv, $fv] = [$view($l), $view($f)];
            foreach (['status', 'body', 'retry-after', 'media'] as $part) {
                if (! self::sameJson($lv[$part], $fv[$part])) {
                    $add('cross-host-parity', "{$id}: {$part} differs: laravel ".self::short((string) json_encode($lv[$part], JSON_UNESCAPED_SLASHES)).', fastapi '.self::short((string) json_encode($fv[$part], JSON_UNESCAPED_SLASHES)));
                }
            }
        }

        // ---- what ran
        $looked['versions']++;
        foreach (['laravel' => 'particle-academy/fancy-http-guard', 'fastapi' => 'fancy-http-guard', 'npm' => '@particle-academy/fancy-http-errors'] as $leg => $name) {
            $v = $run['versions'][$leg]['version'] ?? null;
            if (! is_string($v) || $v === '') {
                $add('versions', "{$leg}: the run did not record which {$name} it loaded");
            }
        }

        $steps = [];
        $failures = [];
        foreach (self::STEPS as $i => $call) {
            if ($looked[$call] === 0 && $problems[$call] === []) {
                $problems[$call][] = 'nothing was observed to check';
            }
            $pass = $problems[$call] === [];
            $steps[] = ['index' => $i, 'call' => $call, 'by' => 'lab', 'pass' => $pass, 'problems' => array_slice($problems[$call], 0, 40),
                'text' => $pass ? "{$looked[$call]} observation(s) checked" : count($problems[$call]).' problem(s)'];
            if (! $pass) {
                $failures[] = ['check' => $call, 'step' => $i, 'detail' => implode('; ', array_slice($problems[$call], 0, 8))];
            }
        }
        foreach ((array) ($run['errors'] ?? []) as $error) {
            $failures[] = ['check' => 'capture', 'step' => null, 'detail' => (string) $error];
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** $rid in an expectation becomes the response's own request id. */
    private static function rid(mixed $value, ?string $rid): mixed
    {
        if (is_string($value)) {
            return $rid === null ? $value : str_replace('$rid', $rid, $value);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::rid($v, $rid), $value);
        }

        return $value;
    }

    /** The response's own request id becomes $rid, so two hosts compare. */
    private static function unrid(mixed $value, ?string $rid): mixed
    {
        if (is_string($value)) {
            return $rid === null || $rid === '' ? $value : str_replace($rid, '$rid', $value);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $v): mixed => self::unrid($v, $rid), $value);
        }

        return $value;
    }

    /** Equal as JSON values: member order does not matter, list order does. */
    private static function sameJson(mixed $a, mixed $b): bool
    {
        if (is_array($a) && is_array($b)) {
            if (array_is_list($a) !== array_is_list($b) || count($a) !== count($b)) {
                return $a === [] && $b === [];
            }
            foreach ($a as $k => $v) {
                if (! array_key_exists($k, $b) || ! self::sameJson($v, $b[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    private static function media(?string $contentType): ?string
    {
        return $contentType === null ? null : strtolower(trim(explode(';', $contentType, 2)[0]));
    }

    private static function short(string $text): string
    {
        return mb_strlen($text) > 160 ? mb_substr($text, 0, 159).'...' : $text;
    }
}
