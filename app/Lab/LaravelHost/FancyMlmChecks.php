<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/**
 * Judges one fancy-mlm capture: particle-academy/fancy-mlm in a real host (the
 * starter kit, the candidate, the host half in lanes/laravel-host/fancy-mlm/host:
 * a commission ledger as its RewardSink, a member per registered user, the
 * referral link and post-sign-in onboarding routes, the correction Gate).
 *
 * Every commission amount is COMPUTED here from the plan in scenarios.json
 * (base x levelFactor(level) x tierMultiplier(tier)), walking the chain each
 * scenario reports by hand; nothing the engine returned is taken as the
 * expectation.
 */
final class FancyMlmChecks implements PackageChecks
{
    public const REPO = 'fancy-mlm-php';

    public const STEPS = ['commission-math', 'attribution', 'sponsor-permanence', 'corrections', 'privacy', 'retention', 'host-boots', 'versions'];

    /** Steps whose evidence comes (wholly or partly) from the served host. */
    private const LIVE = ['attribution', 'privacy'];

    private const EX = 'FancyMlm\Attribution\Exceptions\\';

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'rewards climb the configured tree with exact per-level decay, tier multipliers and compression into the host\'s ledger, a referral scan attributes the signup across the sign-in that migrates the session (first touch wins, a stranger is not attributed), a sponsor is permanent in the facade, the model and the database, corrections are default-deny, audited and append-only, no IP or user agent is stored, and pruning never undercuts the attribution window.';
    }

    /** A key's value, or 'absent' when the driver never wrote it (null is a value here). */
    private static function got(array $o, string $key): mixed
    {
        return array_key_exists($key, $o) ? $o[$key] : 'absent';
    }

    public static function evaluate(array $run): array
    {
        $doc = LaravelHostScenarios::load(self::REPO);
        $book = new StepBook(self::STEPS, (array) ($run['inproc']['scenarios'] ?? []));
        $live = (array) ($run['live'] ?? []);
        $visible = $book->unknownWhenInvisible($run, self::LIVE);
        $throws = static fn (mixed $threw, string $class): bool => is_string($threw) && str_starts_with($threw, $class.':');

        // --------------------------------------------------------- commission-math
        $s = 'commission-math';
        $factors = array_map('floatval', (array) $doc['plan']['levelFactors']);
        $tiers = array_map('floatval', (array) $doc['plan']['tiers']);
        $base = (float) $doc['plan']['base'];
        /** @param list<array{0:string,1:string}> $paid [recipient, tier] in level order */
        $expect = static function (array $paid) use ($factors, $tiers, $base): array {
            $out = [];
            foreach (array_slice($paid, 0, count($factors)) as $i => [$recipient, $tier]) {
                $out[] = ['recipient' => $recipient, 'level' => $i + 1, 'tier' => $tier, 'amount' => $base * $factors[$i] * ($tiers[$tier] ?? $tiers['default'])];
            }

            return $out;
        };
        $judge = static function (string $id, array $o, array $want) use ($book, $s): void {
            $got = array_map(static fn (array $r): array => ['recipient' => (string) ($r['recipientMemberId'] ?? ''), 'level' => $r['level'] ?? null,
                'tier' => $r['tier'] ?? null, 'amount' => is_numeric($r['amount'] ?? null) ? (float) $r['amount'] : NAN], (array) ($o['rewards'] ?? []));
            $wantText = json_encode($want);
            if (count($got) !== count($want)) {
                $book->problem($s, "{$id}: ".count($got).' reward(s) paid, expected '.count($want).' '.StepBook::short($wantText));

                return;
            }
            foreach ($want as $i => $w) {
                $g = $got[$i];
                if ($g['recipient'] !== $w['recipient'] || $g['level'] !== $w['level'] || $g['tier'] !== $w['tier'] || ! is_finite($g['amount']) || abs($g['amount'] - $w['amount']) > 1e-9) {
                    $book->problem($s, "{$id}: reward #".($i + 1).' is '.StepBook::short($g).', expected '.StepBook::short($w));
                }
            }
            $ledger = array_map(static fn (array $r): array => [(string) $r['recipient_member_id'], (int) $r['level'], (int) $r['amount_cents']], (array) ($o['ledger'] ?? []));
            $ledgerWant = array_map(static fn (array $w): array => [$w['recipient'], $w['level'], (int) round($w['amount'] * 100)], $want);
            if ($ledger !== $ledgerWant) {
                $book->problem($s, "{$id}: the host's ledger holds ".StepBook::short($ledger).', not one row per reward '.StepBook::short($ledgerWant));
            }
        };
        if (($o = $book->obs($s, 'math-unilevel')) !== null) {
            [$s1, $s2, $s3] = array_pad((array) ($o['chain'] ?? []), 4, null);
            $judge('math-unilevel', $o, $expect([[$s1, 'default'], [$s2, 'gold'], [$s3, 'silver']]));
        }
        if (($o = $book->obs($s, 'math-compression')) !== null) {
            [, $s2, $s3, $s4] = array_pad((array) ($o['chain'] ?? []), 4, null);
            // s1 is inactive: compressed away, so s2 is level 1 and s4 still reaches level 3.
            $judge('math-compression', $o, $expect([[$s2, 'gold'], [$s3, 'default'], [$s4, 'default']]));
        }
        if (($o = $book->obs($s, 'math-no-compression')) !== null) {
            $judge('math-no-compression', $o, []);
        }
        if (($o = $book->obs($s, 'math-binary')) !== null) {
            [$p, $q] = array_pad((array) ($o['placement'] ?? []), 2, null);
            $judge('math-binary', $o, $expect([[$p, 'default'], [$q, 'gold']]));
        }
        if (($o = $book->obs($s, 'math-matrix')) !== null) {
            [$mid, $top] = array_pad((array) ($o['chain'] ?? []), 2, null);
            $judge('math-matrix', $o, $expect([[$mid, 'default'], [$top, 'silver']]));
        }
        if (($o = $book->obs($s, 'math-no-base')) !== null) {
            foreach (['zero' => 'a zero base', 'negative' => 'a negative base', 'unknown' => 'an unknown origin'] as $key => $what) {
                $book->is($s, 'math-no-base', $o[$key] ?? null, [], "{$what} pays nobody");
            }
            $book->is($s, 'math-no-base', $o['ledger_rows'] ?? null, 0, 'and writes nothing to the ledger');
        }

        // ------------------------------------------------------------- attribution
        $s = 'attribution';
        if ($visible) {
            $alpha = (string) ($live['sponsors']['alpha'] ?? 'unset');
            $status = static fn (string $key): mixed => $live[$key]['body']['status'] ?? null;
            foreach (['scan_first' => 'recorded', 'scan_repeat' => 'duplicate', 'scan_second' => 'recorded', 'scan_unknown' => 'unknown_code'] as $key => $want) {
                if ($book->live($s, $key, $live[$key] ?? null) !== null) {
                    $book->is($s, "live {$key}", $status($key), $want, $key === 'scan_repeat' ? 'a refresh inside the dedupe window is a duplicate, not a second scan' : "the scan is {$want}");
                }
            }
            if (($r = $book->live($s, 'register', $live['register'] ?? null)) !== null && ! in_array($r['status'] ?? null, [200, 201, 204], true)) {
                $book->problem($s, 'live register: the visitor could not register through Fortify (got '.StepBook::short($r['status'] ?? null).')');
            }
            if (($r = $book->live($s, 'onboard', $live['onboard'] ?? null)) !== null) {
                $scanSession = $live['scan_first']['body']['session'] ?? null;
                if (! is_string($scanSession) || $scanSession === ($r['body']['session'] ?? null)) {
                    $book->unknown($s, 'the sign-in did not migrate the session, so attribution across a migrated session was not exercised');
                }
                $d = (array) ($r['body']['decision'] ?? []);
                $book->is($s, 'live onboard', [$d['attributed'] ?? null, $d['reason'] ?? null], [true, 'attributed'], 'the visitor who followed a link is attributed after signing in');
                $book->is($s, 'live onboard', $d['sponsorMemberId'] ?? null, $alpha, 'to the FIRST link they followed (first touch), not the later one');
                $member = (string) ($r['body']['member_id'] ?? '');
                $row = array_values(array_filter((array) ($live['db']['mlm_members'] ?? []), static fn (array $m): bool => (string) ($m['id'] ?? '') === $member))[0] ?? null;
                $book->is($s, 'live onboard', isset($row['sponsor_id']) ? (string) $row['sponsor_id'] : null, $alpha, 'the member row holds that sponsor');
            }
            if (($r = $book->live($s, 'onboard_again', $live['onboard_again'] ?? null)) !== null) {
                $d = (array) ($r['body']['decision'] ?? []);
                $book->is($s, 'live onboard_again', [$d['reason'] ?? null, $d['sponsorMemberId'] ?? null], ['already_attributed', $alpha], 'a repeat changes nothing');
            }
            if (($r = $book->live($s, 'unreferred_onboard', $live['unreferred_onboard'] ?? null)) !== null) {
                $d = (array) ($r['body']['decision'] ?? []);
                $book->is($s, 'live unreferred_onboard', [$d['attributed'] ?? null, $d['reason'] ?? null], [false, 'no_scan'], 'a visitor who followed no link is not attributed to anyone');
            }
        }
        if (($o = $book->obs($s, 'attr-window')) !== null) {
            $book->is($s, 'attr-window', $o['scans'] ?? null, ['recorded', 'recorded'], 'both scans are recorded');
            $book->is($s, 'attr-window', [$o['outside']['attributed'] ?? null, $o['outside']['reason'] ?? null], [false, 'no_scan'], 'a scan older than the window attributes nothing');
            $book->is($s, 'attr-window', [$o['inside']['attributed'] ?? null, $o['inside']['sponsorMemberId'] ?? null], [true, $o['sponsor'] ?? 'unset'], 'a scan inside the window attributes its code\'s owner');
        }
        if (($o = $book->obs($s, 'attr-revoked')) !== null) {
            $book->is($s, 'attr-revoked', $o['revoked'] ?? null, true, 'the code is revoked');
            $book->is($s, 'attr-revoked', [$o['decision']['attributed'] ?? null, $o['decision']['reason'] ?? null], [false, 'code_inactive'], 'a code revoked before the signup attributes nothing');
            $book->is($s, 'attr-revoked', self::got($o, 'sponsor_after'), null, 'the joiner has no sponsor');
            $book->is($s, 'attr-revoked', $o['scan_after_revoke'] ?? null, 'code_inactive', 'a revoked code records no new scans');
        }
        if (($o = $book->obs($s, 'attr-self')) !== null) {
            $book->is($s, 'attr-self', [$o['decision']['attributed'] ?? null, $o['decision']['reason'] ?? null], [false, 'self_referral'], 'following your own link sponsors nobody');
            $book->is($s, 'attr-self', self::got($o, 'sponsor_after'), null, 'and sets no sponsor');
        }

        // ------------------------------------------------------ sponsor-permanence
        $s = 'sponsor-permanence';
        $guard = 'fancy-mlm: sponsor_id';
        if (($o = $book->obs($s, 'perm-facade')) !== null) {
            $book->is($s, 'perm-facade', self::got($o, 'again_same'), null, 'assigning the same sponsor again is a no-op');
            if (! $throws($o['change'] ?? null, self::EX.'SponsorImmutable')) {
                $book->problem($s, 'perm-facade: Mlm::assignSponsor() changed a set sponsor (got '.StepBook::short($o['change'] ?? null).')');
            }
            $book->is($s, 'perm-facade', $o['sponsor_after'] ?? null, $o['a'] ?? 'unset', 'the first sponsor stands');
        }
        if (($o = $book->obs($s, 'perm-model')) !== null) {
            foreach (['change' => 'changing', 'clear' => 'clearing'] as $key => $what) {
                if (! $throws($o[$key] ?? null, self::EX.'SponsorImmutable')) {
                    $book->problem($s, "perm-model: {$what} sponsor_id through the Member model is not refused by the model guard (got ".StepBook::short($o[$key] ?? null).')');
                }
            }
            $book->is($s, 'perm-model', $o['sponsor_after'] ?? null, $o['a'] ?? 'unset', 'the first sponsor stands');
        }
        if (($o = $book->obs($s, 'perm-trigger')) !== null) {
            foreach (['change' => 'changing', 'clear' => 'clearing'] as $key => $what) {
                if (! str_contains((string) ($o[$key] ?? ''), $guard)) {
                    $book->problem($s, "perm-trigger: {$what} sponsor_id with a raw query is not refused by the database (got ".StepBook::short($o[$key] ?? null).')');
                }
            }
            $book->is($s, 'perm-trigger', $o['sponsor_after'] ?? null, $o['a'] ?? 'unset', 'the first sponsor stands');
            $book->is($s, 'perm-trigger', [self::got($o, 'first_set'), $o['first_set_after'] ?? null], [null, $o['a'] ?? 'unset'], 'an unsponsored member may still be given a sponsor once');
        }
        if (($o = $book->obs($s, 'perm-self-cycle')) !== null) {
            if (! $throws($o['self'] ?? null, self::EX.'SelfReferral')) {
                $book->problem($s, 'perm-self-cycle: a member was made their own sponsor ('.StepBook::short($o['self'] ?? null).')');
            }
            if (! $throws($o['cycle'] ?? null, self::EX.'SponsorCycle')) {
                $book->problem($s, 'perm-self-cycle: a sponsor loop was closed ('.StepBook::short($o['cycle'] ?? null).')');
            }
            if (! str_contains((string) ($o['self_raw'] ?? ''), $guard)) {
                $book->problem($s, 'perm-self-cycle: the database let a member sponsor themselves');
            }
            $book->is($s, 'perm-self-cycle', [self::got($o, 'top_after'), self::got($o, 'loner_after')], [null, null], 'nothing was assigned');
        }

        // ---------------------------------------------------------------- corrections
        $s = 'corrections';
        if (($o = $book->obs($s, 'corr-default-deny')) !== null) {
            if (($o['allows_anything_else'] ?? null) !== true) {
                $book->unknown($s, 'corr-default-deny: the Gate::before() hook did not allow other abilities, so default deny was not tested against it');
            }
            if (! $throws($o['threw'] ?? null, self::EX.'CorrectionUnauthorized')) {
                $book->problem($s, 'corr-default-deny: with the ability undefined, a Gate::before() that allows everything authorized a correction ('.StepBook::short($o['threw'] ?? null).')');
            }
            $book->is($s, 'corr-default-deny', [$o['sponsor_after'] ?? null, $o['audit_rows'] ?? null], [$o['a'] ?? 'unset', 0], 'nothing changed and nothing was audited');
        }
        if (($o = $book->obs($s, 'corr-non-admin')) !== null) {
            if (! $throws($o['threw'] ?? null, self::EX.'CorrectionUnauthorized')) {
                $book->problem($s, 'corr-non-admin: someone the host Gate refuses corrected a sponsor ('.StepBook::short($o['threw'] ?? null).')');
            }
            $book->is($s, 'corr-non-admin', [$o['sponsor_after'] ?? null, $o['audit_rows'] ?? null], [$o['a'] ?? 'unset', 0], 'nothing changed and nothing was audited');
        }
        if (($o = $book->obs($s, 'corr-admin')) !== null) {
            $reason = 'Support ticket 42: signed up through the wrong link';
            $book->is($s, 'corr-admin', $o['returned'] ?? null, ['member' => $o['m'] ?? null, 'from' => $o['a'] ?? null, 'to' => $o['b'] ?? null, 'reason' => $reason, 'actor' => $o['actor'] ?? null],
                'the correction names the member, both sponsors, the reason and the actor');
            $book->is($s, 'corr-admin', $o['sponsor_after'] ?? null, $o['b'] ?? 'unset', 'the support lead moved the sponsor');
            $book->is($s, 'corr-admin', $o['audit'] ?? null, [['member_id' => $o['m'] ?? null, 'from_sponsor_id' => $o['a'] ?? null, 'to_sponsor_id' => $o['b'] ?? null,
                'reason' => $reason, 'actor_id' => $o['actor'] ?? null]], 'exactly one audit row records it');
            $book->is($s, 'corr-admin', $o['listed'] ?? null, 1, 'Mlm::sponsorCorrections() lists it');
            $book->is($s, 'corr-admin', $o['events'] ?? null, [['member' => $o['m'] ?? null, 'from' => $o['a'] ?? null, 'to' => $o['b'] ?? null]], 'SponsorCorrected is dispatched once');
        }
        if (($o = $book->obs($s, 'corr-rollback')) !== null) {
            $book->is($s, 'corr-rollback', $o['threw'] ?? null, 'RuntimeException: lab: the surrounding work failed', 'the surrounding work failed as scripted');
            $book->is($s, 'corr-rollback', [$o['sponsor_after'] ?? null, $o['audit_rows'] ?? null], [$o['a'] ?? 'unset', 0], 'a rolled-back correction leaves no sponsor change and no audit row');
            $book->is($s, 'corr-rollback', $o['events'] ?? null, [], 'and no SponsorCorrected: the event waits for the commit');
        }
        if (($o = $book->obs($s, 'corr-validation')) !== null) {
            foreach (['no_reason' => 'InvalidInput', 'no_actor' => 'InvalidInput', 'same_sponsor' => 'InvalidInput', 'no_sponsor_yet' => 'InvalidInput', 'to_self' => 'SelfReferral'] as $key => $class) {
                if (! $throws($o[$key] ?? null, self::EX.$class)) {
                    $book->problem($s, "corr-validation: {$key} was not refused with {$class} (got ".StepBook::short($o[$key] ?? null).')');
                }
            }
            $book->is($s, 'corr-validation', $o['audit_rows'] ?? null, 0, 'a refused correction is never audited');
        }
        if (($o = $book->obs($s, 'corr-append-only')) !== null) {
            foreach (['update' => 'rewriting', 'delete' => 'deleting'] as $key => $what) {
                if (! str_contains((string) ($o[$key] ?? ''), 'append-only')) {
                    $book->problem($s, "corr-append-only: {$what} an audit row is not refused by the database (got ".StepBook::short($o[$key] ?? null).')');
                }
            }
            if (! str_contains((string) ($o['replay'] ?? ''), $guard)) {
                $book->problem($s, 'corr-append-only: a raw update moved the sponsor back, outside any correction');
            }
            $book->is($s, 'corr-append-only', [$o['sponsor_after'] ?? null, $o['audit_rows'] ?? null, $o['reason_after'] ?? null], [$o['b'] ?? 'unset', 1, 'Support ticket 44'],
                'the corrected sponsor and its one audit row stand unchanged');
        }

        // -------------------------------------------------------------------- privacy
        $s = 'privacy';
        if ($visible) {
            $book->look($s);
            $db = (array) ($live['db'] ?? []);
            $scans = (array) ($db['mlm_referral_scans'] ?? []);
            if (count($scans) < 2) {
                $book->unknown($s, 'the live leg stored fewer than two scans, so there was nothing to search for personal data');
            }
            $dump = (string) json_encode($db, JSON_UNESCAPED_SLASHES);
            foreach (['user agent' => $doc['live']['user_agent'], 'forwarded IP' => $doc['live']['forwarded_for'], 'client IP' => '127.0.0.1'] as $what => $needle) {
                if (str_contains($dump, (string) $needle)) {
                    $book->problem($s, "live: the {$what} the visitor sent is stored in the fancy-mlm tables");
                }
            }
            foreach ($scans as $i => $scan) {
                if (! in_array($scan['context'] ?? null, [null, '[]', '{}'], true)) {
                    $book->problem($s, "live: scan #{$i} stored context the host never passed: ".StepBook::short($scan['context']));
                }
            }
        }
        if (($o = $book->obs($s, 'privacy-hash-keyed')) !== null) {
            $book->is($s, 'privacy-hash-keyed', $o['stored'] ?? null, $o['keyed'] ?? 'unset', 'a scan stores the keyed hash of the session token');
            foreach (['raw' => 'the raw token', 'unkeyed' => 'an unkeyed SHA-256 of it (reversible by dictionary)', 'other_key' => 'the hash under another key'] as $key => $what) {
                if (($o['stored'] ?? null) === ($o[$key] ?? 'unset-'.$key)) {
                    $book->problem($s, "privacy-hash-keyed: the stored session hash equals {$what}");
                }
            }
            $personal = array_intersect(array_map('strtolower', (array) ($o['columns'] ?? [])), ['ip', 'ip_address', 'user_agent', 'session_id', 'useragent']);
            if ($personal !== [] || ($o['columns'] ?? []) === []) {
                $book->problem($s, 'privacy-hash-keyed: the scans table has a column for '.StepBook::short(array_values($personal ?: ['(no columns read)'])));
            }
        }

        // ------------------------------------------------------------------ retention
        $s = 'retention';
        if (($o = $book->obs($s, 'retention-refuses')) !== null) {
            $book->is($s, 'retention-refuses', $o['exit'] ?? null, 1, 'mlm:prune-scans refuses a retention shorter than the attribution window');
            $book->is($s, 'retention-refuses', $o['scans_after'] ?? null, 1, 'and deletes nothing');
        }
        if (($o = $book->obs($s, 'retention-prunes')) !== null) {
            $book->is($s, 'retention-prunes', $o['attributed'] ?? null, true, 'the old scan attributed a signup in its day');
            $book->is($s, 'retention-prunes', $o['exit'] ?? null, 0, 'a retention at least the window prunes');
            $book->is($s, 'retention-prunes', $o['scans_after'] ?? null, 1, 'only the scan older than the retention is deleted');
            $book->is($s, 'retention-prunes', $o['attributions_after'] ?? null, 1, 'the signup outlives the scan that caused it');
        }

        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }
}
