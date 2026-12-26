<?php

declare(strict_types=1);

namespace App\Lab;

use App\Models\User;

/**
 * Who the lab's web requests act as: its OWNER.
 *
 * The lab has no sign-in (owner, 2026-11-07): "this is local only. we don't
 * need user auth at all. assume all web interaction is the user (me)". So
 * there is no "may this user approve" question any more -- the `lab-owner`
 * gate is gone -- only "who is the user", which is the FIRST email in
 * `council.owners` (COUNCIL_OWNERS), the same list the Change Council answers
 * to, compared trimmed and case-insensitively. One list for one person.
 *
 * The lab's service accounts are never the owner, whatever the list says. The
 * Overseer and the lab runner act through code paths that sign them in as
 * users, and an approval must never be recorded as theirs.
 */
final class LabOwners
{
    /** The lab's own agents. Never owners. */
    public const SERVICE_ACCOUNTS = ['overseer@flabs.local', 'lab@flabs.local'];

    /**
     * The owner every lab web request acts as, created on first use if no
     * such login exists yet. Null when the list is empty or its first entry is
     * a service account.
     */
    public static function owner(): ?User
    {
        $first = strtolower(trim((string) (array_values(array_filter(
            array_map(static fn (mixed $owner): string => trim((string) $owner), (array) config('council.owners', [])),
        ))[0] ?? '')));

        if ($first === '' || in_array($first, self::SERVICE_ACCOUNTS, true)) {
            return null;
        }

        return User::query()->whereRaw('lower(email) = ?', [$first])->first()
            ?? User::query()->create([
                'email' => $first,
                'name' => strstr($first, '@', true) ?: $first,
                'password' => bin2hex(random_bytes(32)),
            ]);
    }
}
