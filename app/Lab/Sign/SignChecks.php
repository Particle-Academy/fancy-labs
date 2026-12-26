<?php

declare(strict_types=1);

namespace App\Lab\Sign;

/**
 * Judge one `sign` run from the driver's facts (lanes/sign/driver.mjs) and the
 * host's own request log. Pure: no process, no file. Every check is a step on
 * the run page, and each one is a requirement of the use case (a quote sent,
 * read and signed by a customer with no account), as the package's plan states
 * it (.ai/plans/fancy-sign.md in the envelope, sections 1 and 5):
 *
 * - per-page initials are the org admin's setting, never on the final page;
 * - an email code to view and a fresh one to accept, purpose-bound, with the
 *   wrong-code reason redacted on the wire and kept in the event;
 * - the as-sent document opened through the session before signing;
 * - every view and sign event in one hash chain, browser claims labelled;
 * - the final PDF sealed: re-verified here independently of the package, and
 *   through the package's own verifier, which must name each tampering;
 * - no code and no link token anywhere in the record;
 * - the host hook (0.2.0) told the host about every chained event exactly once,
 *   with its seq, after the request that recorded it.
 */
final class SignChecks
{
    public const STEPS = [
        'org-admin-turns-on-initials',
        'sender-sends-quote',
        'per-page-marks-never-on-the-final-page',
        'view-code-redacts-a-wrong-code',
        'consent-then-document-opened',
        'every-page-viewed-as-a-browser-claim',
        'accept-code-is-purpose-bound',
        'signed-and-completed',
        'audit-chain-records-every-event',
        'independent-seal-and-chain-verification',
        'verifier-names-each-tampering',
        'no-secret-in-the-record',
        'host-hook-once-per-event',
        'changes-requested-keeps-the-envelope-open',
    ];

    public const SIGNER = 'casey@example.test';

    /**
     * @param  array<string,mixed>  $driver
     * @param  list<array<string,mixed>>  $requests  the host's request log
     * @param  list<array<string,mixed>>|null  $hook  what the host's SignListener received, one row per delivery
     * @return array{steps: list<array<string,mixed>>, failures: list<array{check:string, step:?int, detail:string}>}
     */
    public static function evaluate(array $driver, array $requests, ?array $hook = null): array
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
        $needs = [
            'org-admin-turns-on-initials' => ['org-admin-turns-on-initials'],
            'sender-sends-quote' => ['sender-sends-quote'],
            'per-page-marks-never-on-the-final-page' => ['sender-sends-quote'],
            'view-code-redacts-a-wrong-code' => ['signer-ceremony', 'sender-record'],
            'consent-then-document-opened' => ['signer-ceremony', 'sender-record'],
            'every-page-viewed-as-a-browser-claim' => ['signer-ceremony', 'sender-record'],
            'accept-code-is-purpose-bound' => ['signer-ceremony', 'sender-record'],
            'signed-and-completed' => ['signer-ceremony', 'sender-record'],
            'audit-chain-records-every-event' => ['sender-record'],
            'independent-seal-and-chain-verification' => ['independent-verification'],
            'verifier-names-each-tampering' => ['ui-verifier'],
            'no-secret-in-the-record' => ['independent-verification'],
            'host-hook-once-per-event' => ['sender-record'],
            'changes-requested-keeps-the-envelope-open' => ['signer-ceremony', 'sender-record'],
        ];

        $steps = [];
        foreach (self::STEPS as $index => $name) {
            $problems = [];
            foreach ($needs[$name] as $scenario) {
                $source = $rows[$scenario] ?? null;
                if ($source === null) {
                    $problems[] = "the driver never ran {$scenario}";
                } elseif (is_string($source['error'] ?? null)) {
                    $problems[] = "{$scenario} stopped: ".$source['error'];
                }
            }
            $text = '';
            if ($problems === []) {
                $s = fn (string $n): array => (array) $rows[$n];
                [$problems, $text] = match ($name) {
                    'org-admin-turns-on-initials' => self::org($s('org-admin-turns-on-initials')),
                    'sender-sends-quote' => self::sent($s('sender-sends-quote')),
                    'per-page-marks-never-on-the-final-page' => self::perPage($s('sender-sends-quote')),
                    'view-code-redacts-a-wrong-code' => self::wrongView($s('signer-ceremony'), $s('sender-record')),
                    'consent-then-document-opened' => self::opened($s('signer-ceremony'), $s('sender-record')),
                    'every-page-viewed-as-a-browser-claim' => self::pagesViewed($s('signer-ceremony'), $s('sender-record'), $s('sender-sends-quote')),
                    'accept-code-is-purpose-bound' => self::purpose($s('signer-ceremony'), $s('sender-record')),
                    'signed-and-completed' => self::signed($s('signer-ceremony'), $s('sender-record')),
                    'audit-chain-records-every-event' => self::chain($s('sender-record')),
                    'independent-seal-and-chain-verification' => self::independent($s('independent-verification')),
                    'verifier-names-each-tampering' => self::verifier($s('ui-verifier')),
                    'no-secret-in-the-record' => self::secrets($s('independent-verification'), $requests),
                    'host-hook-once-per-event' => self::hook($s('sender-record'), $hook),
                    'changes-requested-keeps-the-envelope-open' => self::changes($s('signer-ceremony'), $s('sender-record')),
                };
            }
            $screenshot = null;
            foreach ($needs[$name] as $scenario) {
                $screenshot ??= is_string($rows[$scenario]['screenshot'] ?? null) ? $rows[$scenario]['screenshot'] : null;
            }
            $steps[] = ['index' => $index, 'call' => $name, 'by' => 'browser', 'pass' => $problems === [], 'problems' => $problems, 'text' => $text, 'screenshot' => $screenshot];
            foreach ($problems as $problem) {
                $failures[] = ['check' => $name, 'step' => $index, 'detail' => $problem];
            }
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** @return list<array<string,mixed>> the record's events */
    private static function events(array $record): array
    {
        return array_values(array_filter((array) ($record['events'] ?? []), 'is_array'));
    }

    /** @return list<array<string,mixed>> */
    private static function ofType(array $record, string $type): array
    {
        return array_values(array_filter(self::events($record), static fn (array $e): bool => ($e['type'] ?? null) === $type));
    }

    /** @return array{0: list<string>, 1: string} */
    private static function org(array $r): array
    {
        $p = [];
        if (($r['saved'] ?? null) !== 'initials') {
            $p[] = 'the organisation setting did not save as initials: '.var_export($r['saved'] ?? null, true);
        }
        if (($r['put']['status'] ?? null) !== 200) {
            $p[] = 'PUT /fancy-sign/org/settings answered '.var_export($r['put']['status'] ?? null, true).' ('.($r['put']['code'] ?? '-').'), not 200';
        }

        return [$p, 'the org admin turned per-page initials on (was '.($r['before'] ?? '?').')'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function sent(array $r): array
    {
        $p = [];
        $env = (array) ($r['envelope'] ?? []);
        if (($r['locked_by_org'] ?? null) !== 'org') {
            $p[] = 'the sender\'s per-page select was not locked to the organisation\'s setting';
        }
        if (($r['staged_before_send'] ?? null) !== true || ($r['sent_before_confirm'] ?? null) !== false) {
            $p[] = 'Send was not staged for the sender to confirm';
        }
        if (($r['create']['status'] ?? null) !== 201 || ($r['send']['status'] ?? null) !== 200) {
            $p[] = 'create answered '.var_export($r['create']['status'] ?? null, true).' ('.($r['create']['code'] ?? '-').'), send '.var_export($r['send']['status'] ?? null, true).' ('.($r['send']['code'] ?? '-').')';
        }
        if (($env['status'] ?? null) !== 'sent') {
            $p[] = 'the envelope is not sent: '.var_export($env['status'] ?? null, true);
        }
        if (($env['settings']['per_page'] ?? null) !== 'initials') {
            $p[] = 'the envelope does not carry the organisation\'s per-page initials';
        }
        if (! is_string($env['as_sent_sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', (string) $env['as_sent_sha256']) !== 1) {
            $p[] = 'the envelope has no as-sent hash';
        }

        return [$p, 'sent under web + auth with CSRF, '.((int) ($env['pages'] ?? 0)).' pages, as-sent '.substr((string) ($env['as_sent_sha256'] ?? ''), 0, 12)];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function perPage(array $r): array
    {
        $p = [];
        $env = (array) ($r['envelope'] ?? []);
        $pages = (int) ($env['pages'] ?? 0);
        $fields = array_values(array_filter((array) ($env['fields'] ?? []), 'is_array'));
        $every = array_values(array_filter($fields, static fn (array $f): bool => ($f['anchor']['every_page'] ?? false) === true));
        $final = array_values(array_filter($fields, static fn (array $f): bool => ($f['anchor']['final_page'] ?? false) === true));
        if ($pages < 3) {
            $p[] = "the quote laid out on {$pages} pages; the benchmark needs at least two authored pages and the final one";
        }
        if (count($every) !== 1 || ($every[0]['kind'] ?? null) !== 'initials') {
            $p[] = 'expected one every-page initials field for the signer, found '.count($every);
        }
        foreach ($every as $f) {
            $on = array_map('intval', (array) ($f['pages'] ?? []));
            if ($on !== range(1, max(1, $pages - 1))) {
                $p[] = "{$f['id']} is on pages [".implode(',', $on).'], not on every authored page 1 to '.($pages - 1);
            }
            if (in_array($pages, $on, true)) {
                $p[] = "{$f['id']} landed on the final signature page {$pages}";
            }
        }
        $kinds = array_column($final, 'kind');
        sort($kinds);
        if ($kinds !== ['date_signed', 'signature']) {
            $p[] = 'the final page does not carry the signer\'s signature and date fields';
        }
        foreach ($final as $f) {
            if ((array) ($f['pages'] ?? []) !== [$pages]) {
                $p[] = "{$f['id']} is not on the final page {$pages}";
            }
        }
        foreach (['accept-signature', 'accept-date'] as $id) {
            if (! in_array($id, array_column($fields, 'id'), true)) {
                $p[] = "the quote's own field {$id} is missing";
            }
        }

        return [$p, 'initials on pages 1 to '.($pages - 1).', signature and date on the final page '.$pages];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function wrongView(array $c, array $rec): array
    {
        $p = [];
        if (($c['wrong_view_code']['ui_error'] ?? null) !== 'otp_invalid') {
            $p[] = 'a wrong view code showed '.var_export($c['wrong_view_code']['ui_error'] ?? null, true).', not otp_invalid';
        }
        if (($c['wrong_view_code']['exchange']['status'] ?? null) !== 422 || ($c['wrong_view_code']['exchange']['code'] ?? null) !== 'otp_invalid') {
            $p[] = 'the wire did not answer 422 otp_invalid to a wrong code';
        }
        $failed = array_values(array_filter(self::ofType($rec, 'otp.failed'), static fn (array $e): bool => ($e['data']['purpose'] ?? null) === 'view'));
        if (($failed[0]['data']['reason'] ?? null) !== 'otp_wrong') {
            $p[] = 'the otp.failed event does not keep the precise reason otp_wrong';
        }
        if (($c['right_view_code']['step'] ?? null) !== 'consent') {
            $p[] = 'the right view code (after a wrong one) did not open the ceremony';
        }

        return [$p, 'wrong code: 422 otp_invalid on the wire, otp_wrong in the chain; the right code still opened'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function opened(array $c, array $rec): array
    {
        $p = [];
        $types = array_column(self::events($rec), 'type');
        $consent = array_search('consent.accepted', $types, true);
        $opened = array_search('document.opened', $types, true);
        if ($consent === false || $opened === false || $opened < $consent) {
            $p[] = 'consent.accepted then document.opened are not in that order in the chain';
        }
        foreach (['consent.accepted', 'document.opened'] as $type) {
            $e = self::ofType($rec, $type)[0] ?? null;
            if (($e['source'] ?? null) !== 'server' || ! is_string($e['ip'] ?? null)) {
                $p[] = "{$type} is not a server-observed event with the signer's IP";
            }
        }
        if ((int) ($c['document_bytes'] ?? 0) < 1000) {
            $p[] = 'the host was not handed the as-sent PDF bytes (onDocument)';
        }
        if (($c['sender_session_in_signer_tab'] ?? null) !== null) {
            $p[] = 'the signer\'s browser carried the sender\'s session';
        }

        return [$p, 'consent then the server-observed open, '.((int) ($c['document_bytes'] ?? 0)).' bytes handed to the host'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function pagesViewed(array $c, array $rec, array $sent): array
    {
        $p = [];
        $authored = max(1, (int) ($sent['envelope']['pages'] ?? 0));
        $views = self::ofType($rec, 'page.viewed');
        $pages = array_values(array_unique(array_map(static fn (array $e): int => (int) ($e['data']['page'] ?? 0), $views)));
        sort($pages);
        if ($pages !== range(1, $authored)) {
            $p[] = 'page.viewed covers pages ['.implode(',', $pages)."], not every page 1 to {$authored}";
        }
        foreach ($views as $e) {
            if (($e['source'] ?? null) !== 'client') {
                $p[] = 'a page.viewed event is not marked as reported by the browser';
                break;
            }
        }
        $timeline = array_values(array_filter((array) ($rec['timeline'] ?? []), static fn ($t): bool => is_array($t) && ($t['type'] ?? null) === 'page.viewed'));
        foreach ($timeline as $t) {
            if (($t['claim'] ?? null) !== "reported by the signer's browser") {
                $p[] = 'the timeline shows a page view without the "reported by the signer\'s browser" label';
                break;
            }
        }
        if ($timeline === []) {
            $p[] = 'the timeline shows no page views';
        }

        return [$p, count($views).' page views over pages ['.implode(',', $pages).'], each labelled as a browser claim'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function purpose(array $c, array $rec): array
    {
        $p = [];
        if (($c['view_code_as_accept']['ui_error'] ?? null) !== 'otp_invalid' || ($c['view_code_as_accept']['exchange']['status'] ?? null) !== 422) {
            $p[] = 'the view code sent as the accept code was not refused as otp_invalid (UI '.var_export($c['view_code_as_accept']['ui_error'] ?? null, true).', HTTP '.var_export($c['view_code_as_accept']['exchange']['status'] ?? null, true).')';
        }
        if (($c['view_code_as_accept']['step'] ?? null) === 'signed') {
            $p[] = 'the view code signed the document';
        }
        $acceptFailed = array_values(array_filter(self::ofType($rec, 'otp.failed'), static fn (array $e): bool => ($e['data']['purpose'] ?? null) === 'accept'));
        if (count($acceptFailed) !== 1) {
            $p[] = 'expected one accept otp.failed event, found '.count($acceptFailed);
        }

        return [$p, 'the view code was refused for signing; a fresh accept code was needed'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function signed(array $c, array $rec): array
    {
        $p = [];
        if (($c['signed']['step'] ?? null) !== 'signed' || ($c['signed']['exchange']['status'] ?? null) !== 200) {
            $p[] = 'the signer did not reach the signed step with a 200';
        }
        if (($rec['status'] ?? null) !== 'completed' || ($rec['envelope']['status'] ?? null) !== 'completed') {
            $p[] = 'the envelope is not completed';
        }
        $signedEvent = self::ofType($rec, 'signer.signed')[0] ?? null;
        $verified = array_values(array_filter(self::ofType($rec, 'otp.verified'), static fn (array $e): bool => ($e['data']['purpose'] ?? null) === 'accept'));
        if (! is_array($signedEvent) || ($signedEvent['data']['method'] ?? null) !== 'otp' || ($signedEvent['data']['otp_seq'] ?? null) !== ($verified[0]['seq'] ?? -1)) {
            $p[] = 'signer.signed does not name the accept code\'s otp.verified event as its evidence';
        }
        $completion = (array) ($rec['completion'] ?? []);
        if (! str_starts_with((string) ($completion['token'] ?? ''), 'fsig_v1_') || ! is_string($completion['seal'] ?? null)) {
            $p[] = 'the completion record has no fsig_v1_ token or no seal';
        }
        if (($rec['certificate_shown'] ?? null) !== true || ($rec['certificate_pdf']['status'] ?? null) !== 200 || ($rec['certificate_pdf']['type'] ?? null) !== 'application/pdf') {
            $p[] = 'the certificate of completion is not shown, or its PDF is not served';
        }
        $fields = (array) ($c['fields'] ?? []);
        foreach ($fields as $f) {
            if (($f['required'] ?? null) === 'true' && ($f['completed'] ?? null) !== 'true') {
                $p[] = "required field {$f['id']} was not completed";
            }
        }

        return [$p, 'signed with a fresh accept code; completed, sealed '.substr((string) ($completion['token'] ?? ''), 0, 20).'…; certificate shown and served'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function chain(array $rec): array
    {
        $p = [];
        $types = array_column(self::events($rec), 'type');
        foreach (['envelope.created', 'envelope.sent', 'email.sent', 'link.opened', 'otp.sent', 'otp.failed', 'otp.verified', 'consent.accepted', 'document.opened',
            'page.viewed', 'field.completed', 'mark.adopted', 'signer.signed', 'envelope.completed', 'seal.applied'] as $type) {
            if (! in_array($type, $types, true)) {
                $p[] = "the chain has no {$type} event";
            }
        }
        $seqs = array_column(self::events($rec), 'seq');
        if ($seqs !== range(1, count($seqs))) {
            $p[] = 'the chain\'s seq numbers are not 1..n';
        }
        $shown = array_column((array) ($rec['timeline'] ?? []), 'seq');
        if (count($shown) !== count($seqs)) {
            $p[] = 'the timeline shows '.count($shown).' events, the chain holds '.count($seqs);
        }

        return [$p, count($seqs).' events in one chain, every one on the timeline'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function independent(array $v): array
    {
        $p = [];
        $g = (array) ($v['genuine'] ?? []);
        foreach (['token', 'key_id', 'seal', 'final_hash', 'prefix', 'chain_head', 'head_is_completion', 'seal_event_names_token'] as $check) {
            if (($g[$check] ?? null) !== true) {
                $p[] = "independently, the genuine record fails {$check}";
            }
        }
        if (($g['chain']['ok'] ?? null) !== true) {
            $p[] = 'independently, the genuine chain does not verify: '.($g['chain']['problem'] ?? '?');
        }
        if (($v['tampered_pdf']['final_hash'] ?? null) !== false) {
            $p[] = 'a PDF with one byte appended still matched the sealed hash';
        }
        if (($v['tampered_events']['chain']['ok'] ?? null) !== false) {
            $p[] = 'events with one IP changed still verified as a chain';
        }
        if (($v['tampered_record']['token'] ?? null) !== false || ($v['tampered_record']['seal'] ?? null) !== false) {
            $p[] = 'a completion record with a signer renamed still matched its token or seal';
        }

        return [$p, 'node:crypto alone: chain, head, token, Ed25519 seal, final hash and as-sent prefix verify; each tampering is caught'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function verifier(array $r): array
    {
        $p = [];
        $runs = (array) ($r['runs'] ?? []);
        $want = ['genuine' => ['true', null], 'tampered_pdf' => ['false', 'final_hash_mismatch'], 'tampered_events' => ['false', 'chain_broken']];
        foreach ($want as $name => [$ok, $reason]) {
            $got = (array) ($runs[$name] ?? []);
            if (($got['ok'] ?? null) !== $ok || ($reason !== null && ($got['reason'] ?? null) !== $reason)) {
                $p[] = "{$name}: the verifier showed ok=".var_export($got['ok'] ?? null, true).' reason='.var_export($got['reason'] ?? null, true).' error='.var_export($got['error'] ?? null, true).", wanted ok={$ok}".($reason ? " reason={$reason}" : '');
            }
        }

        return [$p, 'the package\'s verifier passed the genuine set, named final_hash_mismatch and chain_broken'];
    }

    /**
     * Request changes (fancy-sign 0.3.0): one request, chained server-side with
     * the signer's text, shown on the timeline, and the envelope still completed.
     *
     * @return array{0: list<string>, 1: string}
     */
    private static function changes(array $c, array $rec): array
    {
        $r = $c['request_changes'] ?? null;
        if (! is_array($r)) {
            return [['the ceremony offered no Request changes (fancy-sign-ui before 0.2.0 has none)'], ''];
        }
        $p = [];
        if (($r['status'] ?? null) !== 200 || ($r['sent'] ?? null) !== '1' || ($r['ui_error'] ?? null) !== null) {
            $p[] = 'the request answered '.var_export($r['status'] ?? null, true).' ('.($r['code'] ?? '-').'), sent='.var_export($r['sent'] ?? null, true);
        }
        if (($r['step_after'] ?? null) !== 'review' || ($r['sign_button'] ?? null) !== true) {
            $p[] = 'after the request the ceremony left review or lost its Sign button';
        }
        $asked = self::ofType($rec, 'signer.requested_changes');
        if (count($asked) !== 1) {
            $p[] = 'expected one signer.requested_changes in the chain, found '.count($asked);
        } elseif (($asked[0]['data']['text'] ?? null) !== ($r['text'] ?? '') || ($asked[0]['source'] ?? null) !== 'server') {
            $p[] = 'the chained request does not carry the signer\'s text, or is not server-observed';
        }
        $types = array_column(self::events($rec), 'type');
        $at = array_search('signer.requested_changes', $types, true);
        $signed = array_search('signer.signed', $types, true);
        if ($at === false || $signed === false || $signed < $at) {
            $p[] = 'the signer did not sign after asking for changes';
        }
        if (! in_array('signer.requested_changes', array_column((array) ($rec['timeline'] ?? []), 'type'), true)) {
            $p[] = 'the timeline does not show the request';
        }

        return [$p, 'asked for changes once; chained with its text; the signer then signed and the envelope completed'];
    }

    /**
     * The host hook delivered every event of the envelope's chain exactly once,
     * matching the chain's seq and type, in seq order.
     *
     * @param  list<array<string,mixed>>|null  $hook
     * @return array{0: list<string>, 1: string}
     */
    private static function hook(array $rec, ?array $hook): array
    {
        if ($hook === null || $hook === []) {
            return [['the host hook delivered nothing (fancy-sign before 0.2.0 has none)'], ''];
        }
        $p = [];
        $chain = self::events($rec);
        $envelope = (string) ($chain[0]['envelope_id'] ?? '');
        $mine = array_values(array_filter($hook, static fn (array $h): bool => ($h['envelope_id'] ?? null) === $envelope));
        $keys = array_column($mine, 'dedupe_key');
        if (count($keys) !== count(array_unique($keys))) {
            $p[] = 'the hook delivered an event more than once in one run';
        }
        $got = array_map(static fn (array $h): string => ($h['seq'] ?? '?').':'.($h['event_type'] ?? '?'), $mine);
        $want = array_map(static fn (array $e): string => ($e['seq'] ?? '?').':'.($e['type'] ?? '?'), $chain);
        if ($got !== $want) {
            $missing = array_values(array_diff($want, $got));
            $extra = array_values(array_diff($got, $want));
            $p[] = 'the hook does not match the chain: missing ['.implode(', ', array_slice($missing, 0, 8)).'], extra ['.implode(', ', array_slice($extra, 0, 8)).']';
        }

        return [$p, count($mine).' deliveries, one per chained event, seq 1 to '.count($chain)];
    }

    /** @param list<array<string,mixed>> $requests
     * @return array{0: list<string>, 1: string} */
    private static function secrets(array $v, array $requests): array
    {
        $p = [];
        if ((int) ($v['secrets_in_record']['codes'] ?? -1) !== 0) {
            $p[] = 'a one-time code appears in the record';
        }
        if (($v['secrets_in_record']['token'] ?? null) !== false) {
            $p[] = 'the signer\'s link token appears in the record';
        }
        foreach ($requests as $req) {
            if (($req['status'] ?? 0) >= 400 && ! is_string($req['request_id'] ?? null)) {
                $p[] = 'a refusal on '.($req['path'] ?? '?').' carried no x-request-id';
                break;
            }
            if (($req['status'] ?? 0) >= 500) {
                $p[] = 'the host answered '.$req['status'].' on '.($req['path'] ?? '?').': '.($req['error'] ?? '');
            }
        }

        return [$p, 'no code or token in the record; every refusal carried a request id; no 5xx'];
    }
}
