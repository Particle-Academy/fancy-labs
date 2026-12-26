<?php

declare(strict_types=1);

namespace App\Lab\Passkeys;

/**
 * Judge one `passkeys` run from the driver's facts (lanes/passkeys/driver.mjs)
 * and the backend's own request log. Pure: no process, no file. Every check is
 * a step on the run page.
 *
 * What "handled as each library intends" means, per the packages' own
 * contract (.ai/plans/fancy-passkeys.md, sections 5.1, 5.4, 5.5):
 *
 * - a replayed assertion fails at "no such challenge" (`challenge_not_found`),
 *   because the challenge is pulled before anything is verified; the same
 *   assertion under a fresh challenge fails verification;
 * - a cloned credential (its counter behind the stored one) fails sign-in
 *   under the default `reject` policy, answers the REDACTED
 *   `verification_failed`, and is flagged (`clonedAt`, shown by the manager);
 * - a revoked credential fails as an unknown one does: `verification_failed`.
 *
 * A wrong-origin assertion must be refused; WHICH code it answers is recorded,
 * not judged, because the two backends differ there (the Node one answers
 * `origin_not_allowed`, the PHP one `verification_failed`).
 */
final class PasskeysChecks
{
    /** Every step, in the order the run page lists them. */
    public const STEPS = [
        'register-then-sign-in-https',
        'register-then-sign-in-localhost',
        'surface-shows-enrolled-passkey',
        'replayed-assertion',
        'wrong-origin-assertion',
        'cloned-counter-assertion',
        'manage-list-and-revoke',
        'ip-literal-origin-browser',
        'ip-literal-config-refused',
    ];

    public const ACCOUNT = 'ada@example.test';

    /**
     * @param  array<string,mixed>  $driver  the driver's result
     * @param  list<array<string,mixed>>  $events  the backend's request log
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
        $origins = (array) ($driver['origins'] ?? []);

        $steps = [];
        foreach (self::STEPS as $index => $name) {
            $source = $name === 'surface-shows-enrolled-passkey' ? null : ($rows[$name] ?? null);
            if ($name !== 'surface-shows-enrolled-passkey' && $source === null) {
                $problems = ['the driver never ran this scenario'];
                $text = '';
            } elseif (is_array($source) && is_string($source['error'] ?? null)) {
                $problems = ['the scenario stopped: '.$source['error']];
                $text = '';
            } else {
                [$problems, $text] = match ($name) {
                    'register-then-sign-in-https' => self::registerThenSignIn($source, (string) ($origins['https'] ?? '')),
                    'register-then-sign-in-localhost' => self::registerThenSignIn($source, (string) ($origins['localhost'] ?? '')),
                    'surface-shows-enrolled-passkey' => self::surface($rows),
                    'replayed-assertion' => self::replayed($source),
                    'wrong-origin-assertion' => self::wrongOrigin($source, (string) ($origins['wrong'] ?? '')),
                    'cloned-counter-assertion' => self::cloned($source),
                    'manage-list-and-revoke' => self::manage($source),
                    'ip-literal-origin-browser' => self::ipBrowser($source, $events),
                    'ip-literal-config-refused' => self::ipConfig($source),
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
    private static function registerThenSignIn(array $r, string $origin): array
    {
        $p = [];
        $credential = $r['register']['credential'] ?? null;
        if (($r['register']['status'] ?? null) !== 201) {
            $p[] = 'registration answered '.var_export($r['register']['status'] ?? null, true).' ('.($r['register']['code'] ?? '-').'), not 201';
        }
        if ($origin === '' || ($r['register']['client_origin'] ?? null) !== $origin) {
            $p[] = 'the registration was not made at '.$origin;
        }
        if (! is_string($credential) || ! in_array($credential, array_column((array) ($r['authenticator'] ?? []), 'id'), true)) {
            $p[] = 'the registered credential is not the one the authenticator holds';
        }
        if (! in_array($credential, array_column((array) ($r['listed'] ?? []), 'id'), true)) {
            $p[] = 'the server does not list the registered passkey';
        }
        $in = (array) ($r['sign_in'] ?? []);
        if (($in['status'] ?? null) !== 'success' || ($in['status_code'] ?? null) !== 200) {
            $p[] = 'sign-in did not succeed: '.($in['status'] ?? '?').', HTTP '.var_export($in['status_code'] ?? null, true).', '.($in['code'] ?? $in['error'] ?? '-');
        }
        if (($in['credential'] ?? null) !== $credential) {
            $p[] = 'sign-in did not use the registered credential';
        }
        if (($in['client_origin'] ?? null) !== $origin) {
            $p[] = 'the sign-in assertion was not made at '.$origin;
        }
        if (($r['session_after'] ?? null) !== self::ACCOUNT) {
            $p[] = 'no session for the account holder after sign-in';
        }

        return [$p, "registered and signed in at {$origin}: HTTP ".var_export($r['register']['status'] ?? null, true).' then '.var_export($in['status_code'] ?? null, true)];
    }

    /**
     * The manager surface must show a passkey once its enrolment resolved, with
     * onEnroll written as the UI package's README writes it (refresh the list
     * inside onEnroll). The server's own list is the control.
     *
     * @param  array<string, array<string,mixed>>  $rows
     * @return array{0: list<string>, 1: string}
     */
    private static function surface(array $rows): array
    {
        $p = [];
        $seen = 0;
        foreach (['register-then-sign-in-https' => 'listed', 'register-then-sign-in-localhost' => 'listed', 'manage-list-and-revoke' => 'listed_both'] as $name => $serverKey) {
            $r = $rows[$name] ?? null;
            if (! is_array($r) || ! array_key_exists('surface_after_enrol', $r)) {
                continue;
            }
            $seen++;
            $server = array_column((array) ($r[$serverKey] ?? []), 'id');
            $surface = array_column((array) $r['surface_after_enrol'], 'id');
            $missing = array_values(array_diff($server, $surface));
            if ($missing !== []) {
                $p[] = "{$name}: the server lists ".count($server).' passkey(s) but the surface, settled after the enrolment, shows '.count($surface).' (missing '.implode(', ', $missing).')';
            }
        }
        if ($seen === 0) {
            $p[] = 'no enrolment recorded what the surface showed';
        }

        return [$p, "{$seen} enrolment(s): the PasskeyManager surface against the server's list"];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function replayed(array $r): array
    {
        $p = [];
        $same = (array) ($r['same_state'] ?? []);
        $fresh = (array) ($r['fresh_state'] ?? []);
        if (($same['code'] ?? null) !== 'challenge_not_found' || ($same['status'] ?? 0) < 400 || ($same['status'] ?? 0) >= 500) {
            $p[] = 'the replayed assertion was not refused as challenge_not_found: HTTP '.var_export($same['status'] ?? null, true).' '.($same['code'] ?? '-');
        }
        if (($fresh['status'] ?? 0) < 400 || ($fresh['status'] ?? 0) >= 500) {
            $p[] = 'the old assertion under a fresh challenge was not refused: HTTP '.var_export($fresh['status'] ?? null, true);
        }
        if (($r['session_after'] ?? null) !== null) {
            $p[] = 'a replay established a session';
        }

        return [$p, 'same state: HTTP '.var_export($same['status'] ?? null, true).' '.($same['code'] ?? '-').'; fresh state: HTTP '.var_export($fresh['status'] ?? null, true).' '.($fresh['code'] ?? '-')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function wrongOrigin(array $r, string $wrong): array
    {
        $p = [];
        if ($wrong === '' || ($r['client_origin'] ?? null) !== $wrong || ($r['reached_server'] ?? null) !== true) {
            $p[] = 'no assertion signed at the wrong origin reached the server, so nothing was tested';
        }
        $status = $r['status_code'] ?? null;
        if (! is_int($status) || $status < 400 || $status >= 500) {
            $p[] = 'the wrong-origin assertion was not refused: HTTP '.var_export($status, true);
        }
        if (! in_array($r['code'] ?? null, ['origin_not_allowed', 'verification_failed'], true)) {
            $p[] = 'refused with an unexpected code: '.var_export($r['code'] ?? null, true);
        }
        if (($r['session_after'] ?? null) !== null) {
            $p[] = 'the wrong origin got a session';
        }

        return [$p, "signed at {$wrong} (same RP ID), refused with HTTP ".var_export($status, true).' '.($r['code'] ?? '-')];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function cloned(array $r): array
    {
        $p = [];
        if (($r['warm_up']['status'] ?? null) !== 'success') {
            $p[] = 'the warm-up sign-in failed, so the stored counter was not advanced';
        }
        if (($r['status_code'] ?? null) !== 401 || ($r['code'] ?? null) !== 'verification_failed') {
            $p[] = 'the cloned assertion was not refused as the redacted verification_failed (401): HTTP '.var_export($r['status_code'] ?? null, true).' '.($r['code'] ?? '-');
        }
        if (($r['flagged'] ?? null) !== true) {
            $p[] = 'the credential was not flagged as cloned (no clonedAt in the server\'s list)';
        }

        return [$p, 'counter '.var_export($r['counter_before_clone'] ?? null, true).' cloned to 0: HTTP '.var_export($r['status_code'] ?? null, true).' '.($r['code'] ?? '-').', flagged '.var_export($r['flagged'] ?? null, true)];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function manage(array $r): array
    {
        $p = [];
        $phone = $r['phone_credential'] ?? null;
        $both = array_column((array) ($r['listed_both'] ?? []), 'id');
        if (count($both) !== 2 || ! in_array($phone, $both, true)) {
            $p[] = 'the server did not list both passkeys after the second enrolment (listed '.count($both).')';
        }
        if (($r['staged_confirm'] ?? null) !== true) {
            $p[] = 'revoking was not staged for confirmation (pendingMode)';
        }
        if (($r['revoke']['status'] ?? null) !== 200) {
            $p[] = 'the revoke answered '.var_export($r['revoke']['status'] ?? null, true);
        }
        if (array_column((array) ($r['listed_after_revoke'] ?? []), 'id') !== [$phone]) {
            $p[] = 'after the revoke the server does not list exactly the remaining passkey';
        }
        $revoked = (array) ($r['revoked_sign_in'] ?? []);
        if (($revoked['status'] ?? null) !== 'error' || ($revoked['status_code'] ?? 0) < 400 || ($revoked['status_code'] ?? 0) >= 500) {
            $p[] = 'the revoked passkey could still sign in: HTTP '.var_export($revoked['status_code'] ?? null, true);
        }
        $kept = (array) ($r['phone_sign_in'] ?? []);
        if (($kept['status'] ?? null) !== 'success' || ($kept['credential'] ?? null) !== $phone) {
            $p[] = 'the remaining passkey could not sign in';
        }

        return [$p, 'listed '.count($both).', revoked one (staged), revoked one refused HTTP '.var_export($revoked['status_code'] ?? null, true).', remaining one signs in'];
    }

    /** @param list<array<string,mixed>> $events
     * @return array{0: list<string>, 1: string} */
    private static function ipBrowser(array $r, array $events): array
    {
        $p = [];
        if (($r['sign_in']['status'] ?? null) !== 'error') {
            $p[] = 'the ceremony at an IP-literal origin did not fail: '.var_export($r['sign_in']['status'] ?? null, true);
        }
        if (($r['assertion_sent'] ?? true) !== false) {
            $p[] = 'an assertion was sent from an IP-literal origin';
        }

        return [$p, 'at '.($r['origin'] ?? '?').': '.($r['sign_in']['error'] ?? '-').', no assertion sent'];
    }

    /** @return array{0: list<string>, 1: string} */
    private static function ipConfig(array $r): array
    {
        $p = [];
        if (($r['booted'] ?? null) === true) {
            if (($r['options_issued'] ?? null) !== false || ($r['options_status'] ?? 0) < 500) {
                $p[] = 'an IP-literal relying party issued ceremony options (HTTP '.var_export($r['options_status'] ?? null, true).')';
            }
        } elseif (($r['booted'] ?? null) !== false) {
            $p[] = 'the scenario recorded nothing about the boot';
        } elseif (($r['exit'] ?? 3) !== 3) {
            // The hosts exit 3 when the package refuses. Any other exit is a crash.
            $p[] = 'the backend crashed instead of refusing its configuration (exit '.$r['exit'].')';
        }

        return [$p, ($r['booted'] ?? null) === false
            ? 'refused at boot: '.mb_substr((string) ($r['message'] ?? ''), 0, 160)
            : 'the app booted; refused on first use (HTTP '.var_export($r['options_status'] ?? null, true).'), not at boot'];
    }
}
