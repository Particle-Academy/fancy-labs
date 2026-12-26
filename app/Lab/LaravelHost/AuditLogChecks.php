<?php

declare(strict_types=1);

namespace App\Lab\LaravelHost;

/** Independent expectations over recorded HTTP, SQL rows and full artisan output. */
final class AuditLogChecks implements PackageChecks
{
    public const REPO = 'fancy-audit-log';

    public const STEPS = ['auth-events', 'tenant-isolation', 'read-policy', 'verification', 'tamper-detection', 'erasure', 'erasure-restoration', 'pruning', 'host-boots', 'versions'];

    public static function steps(): array
    {
        return self::STEPS;
    }

    public static function passSummary(): string
    {
        return 'two real users record sign-ins and business changes in separate tenants, reads deny by default, verification detects changed entries and restored erased values, and erasure and pruning preserve verification.';
    }

    public static function evaluate(array $run): array
    {
        $book = new StepBook(self::STEPS, (array) ($run['inproc']['scenarios'] ?? []));
        if ($book->unknownWhenInvisible($run, ['auth-events', 'tenant-isolation', 'read-policy'])) {
            foreach (['tenant-a', 'tenant-b'] as $tenant) {
                $live = (array) ($run['live']['tenants'][$tenant] ?? []);
                foreach (['login' => 200, 'business' => 201, 'events' => 200] as $key => $status) {
                    if (($r = $book->live('auth-events', $tenant.' '.$key, $live[$key] ?? null)) !== null) {
                        $book->is('auth-events', $tenant.' '.$key, $r['status'] ?? null, $status, 'the real auth or business route has the expected outcome');
                    }
                }
                $failed = (array) ($live['failed'] ?? []);
                $failedStatus = $failed['status'] ?? null;
                if ($failedStatus !== 422 && ! ($failedStatus === 302
                    && ($failed['location'] ?? null) === rtrim((string) ($run['base'] ?? ''), '/').'/__lab/audit-log')) {
                    $book->problem('auth-events', $tenant.' wrong credentials were not refused by validation');
                }
                $probe = (array) ($live['failed_business'] ?? []);
                if (($probe['status'] ?? null) !== 401 && ! (($probe['status'] ?? null) === 302
                    && ($probe['location'] ?? null) === rtrim((string) ($run['base'] ?? ''), '/').'/login')) {
                    $book->problem('auth-events', $tenant.' could reach a protected business action after the failed sign-in');
                }
                $page = json_decode((string) ($live['events']['body'] ?? ''), true);
                $business = json_decode((string) ($live['business']['body'] ?? ''), true);
                $book->is('auth-events', $tenant.' business row', $business['invoice']['status'] ?? null, 'approved', 'the business transaction saved its change');
                $book->is('auth-events', $tenant.' business owner', $business['invoice']['tenant'] ?? null, $tenant, 'the business row belongs to the acting tenant');
                $entries = is_array($page['entries'] ?? null) ? $page['entries'] : [];
                $entries = array_values(array_filter($entries, 'is_array'));
                foreach (['auth.sign_in_failed', 'auth.signed_in', 'invoice.approved'] as $event) {
                    if (! in_array($event, array_column($entries, 'event'), true)) {
                        $book->problem('auth-events', $tenant.' did not record '.$event);
                    }
                }
                if (array_filter($entries, static fn (array $entry): bool => ($entry['event'] ?? null) === 'auth.sign_in_failed' && ($entry['outcome'] ?? null) === 'refused') === []) {
                    $book->problem('auth-events', $tenant.' did not record a refused authentication outcome');
                }
                $book->look('tenant-isolation');
                $book->is('tenant-isolation', $tenant.' foreign read', $live['foreign']['status'] ?? null, 403, 'the other tenant is forbidden');
                if ($entries === [] || array_filter($entries, static fn (array $e): bool => ($e['chain'] ?? null) !== 't:'.$tenant) !== []) {
                    $book->problem('tenant-isolation', $tenant.' did not return only its own non-empty log');
                }
                $book->look('read-policy');
                $book->is('read-policy', $tenant.' without a policy', $live['unbound']['status'] ?? null, 403, 'reads are denied until the app binds a policy');
            }
        }
        if (($o = $book->obs('verification', 'verify-tamper')) !== null) {
            self::clean($book, 'verification', $o['clean'] ?? []);
        }
        if (($o = $book->obs('tamper-detection', 'verify-tamper')) !== null) {
            if (! is_string($o['before_body'] ?? null) || ! is_string($o['after_body'] ?? null) || $o['before_body'] === $o['after_body']) {
                $book->problem('tamper-detection', 'no stored entry body was actually changed');
            }
            $row = (array) ($o['row'] ?? []);
            $output = (string) ($o['tampered']['output'] ?? '');
            if (($o['tampered']['exit'] ?? 0) === 0 || ! is_int($row['seq'] ?? null)
                || ! str_contains($output, '['.($row['chain'] ?? '?').'] FAILED at entry '.($row['seq'] ?? '?').':')
                || ! str_contains($output, 'hash_mismatch')) {
                $book->problem('tamper-detection', 'full verification did not fail and name the changed chain and entry');
            }
        }
        if (($o = $book->obs('erasure', 'erase-restore')) !== null) {
            $before = json_encode($o['before_tables'] ?? []);
            $after = json_encode($o['after_tables'] ?? []);
            $markers = $o['markers'] ?? [];
            if (count($markers) < 2 || ! is_array($o['after_tables']['audit_log_erased'][0] ?? null)) {
                $book->problem('erasure', 'the personal data or erasure record was not observed');
            }
            foreach ($markers as $marker) {
                if (! is_string($marker) || $marker === '' || ! str_contains($before, $marker) || str_contains($after, $marker)) {
                    $book->problem('erasure', 'a synthetic personal value was not present before and absent from all audit tables after erasure');
                }
            }
            $rows = $o['after_tables']['audit_log_personal'] ?? [];
            foreach (['chains', 'entries', 'inbox', 'personal', 'erased'] as $suffix) {
                if (! is_array($o['before_tables']['audit_log_'.$suffix] ?? null) || ! is_array($o['after_tables']['audit_log_'.$suffix] ?? null)) {
                    $book->problem('erasure', 'a before or after SQL table snapshot is missing');
                }
            }
            $afterById = array_column($rows, null, 'id');
            $pseudonyms = array_column($o['after_tables']['audit_log_erased'] ?? [], 'pseudonym');
            foreach ($o['before_tables']['audit_log_personal'] ?? [] as $beforeRow) {
                if (($beforeRow['person_type'] ?? null) !== 'user' || ($beforeRow['person_id'] ?? null) !== ($o['person'] ?? '?')) {
                    continue;
                }
                $afterRow = $afterById[$beforeRow['id']] ?? null;
                $identityCleared = $afterRow !== null && (($afterRow['person_id'] ?? null) === null
                    || (($afterRow['person_type'] ?? null) === 'erased' && in_array($afterRow['person_id'] ?? null, $pseudonyms, true)));
                if ($afterRow === null || ($afterRow['value'] ?? null) !== null || ($afterRow['salt'] ?? null) !== null
                    || ! $identityCleared || ! is_string($afterRow['erased_by'] ?? null)) {
                    $book->problem('erasure', 'the erased person still has values, salts or identity, or its row disappeared');
                }
            }
            if ($rows === [] || array_filter($rows, static fn (array $r): bool => ($r['person_type'] ?? null) === 'user' && ($r['person_id'] ?? null) === ($o['person'] ?? '?')) !== []) {
                $book->problem('erasure', 'the personal rows or cleared identity were not observed');
            }
            self::clean($book, 'erasure', $o['erased_verify'] ?? []);
        }
        if (($o = $book->obs('erasure-restoration', 'erase-restore')) !== null) {
            $restored = (array) ($o['restored_row'] ?? []);
            $original = array_column($o['before_tables']['audit_log_personal'] ?? [], null, 'id')[$restored['id'] ?? ''] ?? [];
            foreach (['value', 'salt', 'person_type', 'person_id'] as $field) {
                if (! isset($original[$field]) || ($restored[$field] ?? null) !== $original[$field]) {
                    $book->problem('erasure-restoration', 'a complete original personal row was not actually restored to SQL');
                }
            }
            if (! is_string($o['restored_value'] ?? null) || $o['restored_value'] === '' || ($o['restored_verify']['exit'] ?? 0) === 0
                || ! str_contains((string) ($o['restored_verify']['output'] ?? ''), 'erasure_undone')) {
                $book->problem('erasure-restoration', 'a value was not restored to SQL and reported as erasure_undone by full verification');
            }
        }
        if (($o = $book->obs('pruning', 'prune')) !== null) {
            $removed = array_diff($o['before_seq'] ?? [], $o['after_seq'] ?? []);
            if (! is_int($o['before_count'] ?? null) || ! is_int($o['after_count'] ?? null)
                || $o['after_count'] >= $o['before_count'] || $removed === [] || ($o['dry_run']['exit'] ?? null) !== 0 || ($o['pruned']['exit'] ?? null) !== 0
                || ! str_contains((string) ($o['dry_run']['output'] ?? ''), 'Would remove '.count($removed).' entries')
                || ! str_contains((string) ($o['pruned']['output'] ?? ''), 'Removed '.count($removed).' entries')) {
                $book->problem('pruning', 'dry-run, actual removal of an old prefix, and SQL counts did not agree');
            }
            self::clean($book, 'pruning', $o['verify'] ?? []);
        }
        $book->hostBoots($run);
        $book->versions($run, self::REPO);

        return $book->result(StepBook::errors($run));
    }

    private static function clean(StepBook $book, string $step, array $command): void
    {
        if (($command['exit'] ?? null) !== 0 || ! str_contains((string) ($command['output'] ?? ''), 'verified to entry ')
            || str_contains((string) ($command['output'] ?? ''), 'FAILED')) {
            $book->problem($step, 'full audit-log:verify did not verify a non-empty chain cleanly');
        }
    }
}
