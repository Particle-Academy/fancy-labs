<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Certify\KnownRed;
use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Mark, unmark or list KNOWN-RED briefs (App\Lab\Certify\KnownRed).
 *
 *   php artisan lab:known-red                                         # list marks and the audit
 *   php artisan lab:known-red hostile-facts-kit-v1 S11 --reason="..." # mark
 *   php artisan lab:known-red hostile-facts-kit-v1 --unmark --reason="..."
 *
 * Only a recorded finding whose cause is a missing feature is accepted. Every
 * mark and unmark is audited, with the lab acting as the owner.
 */
final class LabKnownRedCommand extends Command
{
    protected $signature = 'lab:known-red
        {test? : Test id, key (test-65) or slug}
        {finding? : A finding id from local deployment findings, e.g. S11}
        {--unmark : Remove the mark}
        {--reason= : Why (required to mark or unmark; it goes in the audit)}';

    protected $description = 'Mark or unmark a brief as known-red against a recorded missing-feature finding, or list them.';

    public function handle(): int
    {
        $store = new KnownRed;
        $handle = $this->argument('test');

        if ($handle === null) {
            $rows = [];
            foreach ($store->all() as $testId => $mark) {
                $test = (new LabTests)->find($testId);
                $finding = KnownRed::findings()[$mark['finding_id']] ?? null;
                $rows[] = [$test['key'] ?? $testId, $test['slug'] ?? '', $mark['finding_id'], $finding['package'] ?? '?', mb_substr((string) ($finding['gap'] ?? ''), 0, 60), $mark['marked_by']];
            }
            $this->table(['test', 'slug', 'finding', 'package', 'gap', 'marked by'], $rows);
            $this->line('  audit: '.DB::table('lab_known_red_events')->count().' event(s) in lab_known_red_events');

            return self::SUCCESS;
        }

        $test = (new LabTests)->resolve((string) $handle);
        if ($test === null) {
            $this->error("No such test: {$handle}");

            return self::FAILURE;
        }

        try {
            if ($this->option('unmark')) {
                $store->unmark((int) $test['id'], (string) $this->option('reason'));
                $this->info("Unmarked {$test['key']} ({$test['slug']}). It is an ordinary brief again: red blocks.");

                return self::SUCCESS;
            }

            $finding = (string) $this->argument('finding');
            if ($finding === '') {
                $this->error('Name the finding it is known-red against, e.g. S11.');

                return self::FAILURE;
            }
            $store->mark((int) $test['id'], $finding, (string) $this->option('reason'));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Marked {$test['key']} ({$test['slug']}) known-red against {$finding}, as ".KnownRed::actor().'.');
        $this->line('  It never certifies anything, and blocks again the moment it fails on any other check.');

        return self::SUCCESS;
    }
}
