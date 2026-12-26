<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Owner\StepUpTrail;
use Illuminate\Console\Command;

/**
 * Re-verify every owner step-up in the council audit log from the log alone
 * (App\Lab\Owner\StepUpTrail): the signed challenge is sha256 of the recorded
 * action, and the signature verifies with the recorded public key. The same
 * rows, verified the same way, are on /owner/passkeys.
 *
 *   php artisan lab:step-up-verify
 *
 * Exits non-zero when any step-up does not verify. Reads only; it cannot
 * enrol, revoke or reset anything (an agent can run any command).
 */
final class LabStepUpVerifyCommand extends Command
{
    protected $signature = 'lab:step-up-verify';

    protected $description = 'Re-verify every owner passkey step-up recorded in the council audit log, from the log alone.';

    public function handle(): int
    {
        $rows = StepUpTrail::all();
        $this->table(['seq', 'at', 'event', 'action', 'passkey', 'verified'], array_map(static fn (array $r): array => [
            $r['seq'], $r['at'], $r['type'], trim(implode(' ', array_filter([$r['action'], $r['ref'], $r['address']]))) ?: '-',
            $r['credential_id'] === null ? '-' : substr((string) $r['credential_id'], 0, 12),
            $r['break_glass'] ? 'break-glass (no assertion)' : ($r['ok'] ? 'OK'.($r['user_verified'] ? ', user verified' : '') : 'FAIL: '.implode('; ', $r['problems'])),
        ], $rows));

        $bad = array_filter($rows, static fn (array $r): bool => ! $r['ok']);
        $this->line(count($rows).' step-up event(s), '.count($bad).' not verified.');

        return $bad === [] ? self::SUCCESS : self::FAILURE;
    }
}
