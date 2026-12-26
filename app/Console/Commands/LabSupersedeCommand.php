<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Tests\LabTests;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Retire an approved test in favour of another approved test that replaces it
 * (LabTests::supersedeBy). The test page's "Supersede this test" does the same.
 * The retired test keeps its row and runs, so the evidence its published
 * certificates cite stays; it stops gating certification; the change is
 * audited in lab_test_amendments like an amendment.
 *
 *   php artisan lab:supersede test-83 --by=86 --reason="Reverb refused (q_63a8ab0c)"
 */
final class LabSupersedeCommand extends Command
{
    protected $signature = 'lab:supersede
        {id : The test to retire, as 83 or test-83}
        {--by= : The approved test that replaces it, as 86 or test-86}
        {--reason= : Why; recorded in the audit}';

    protected $description = 'Supersede an approved test by another approved test: kept as evidence, no longer gating certification, audited.';

    public function handle(LabTests $tests): int
    {
        $id = self::testId((string) $this->argument('id'));
        $by = self::testId((string) $this->option('by'));
        if ($id === null || $by === null) {
            $this->error('Name both tests by id, as 83 or test-83: lab:supersede <id> --by=<id> --reason="...".');

            return self::FAILURE;
        }

        $user = getenv('USERNAME') ?: getenv('USER');
        try {
            $result = $tests->supersedeBy($id, $by, (string) $this->option('reason'), 'cli'.($user ? ':'.$user : ''));
        } catch (RuntimeException $e) {
            $this->error("Test {$id} was not superseded; nothing changed: ".$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Test {$id} is superseded by test {$by} ({$result['to']['title']}). It keeps its runs and no longer gates certification.");

        return self::SUCCESS;
    }

    private static function testId(string $value): ?int
    {
        return preg_match('/^(?:test-)?([1-9][0-9]*)$/', trim($value), $m) === 1 ? (int) $m[1] : null;
    }
}
