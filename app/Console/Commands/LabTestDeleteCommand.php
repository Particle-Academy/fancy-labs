<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\RunDeletion;
use App\Lab\Tests\LabTests;
use App\Lab\Tests\TestNotDeletable;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Delete a test, every revision it superseded, their lanes, and every run with
 * every file it wrote. The test page's "Delete this test" does the same
 * (LabTests::delete): each run goes through RunDeletion and is audited, and if
 * any run must be kept (still running, a certificate's evidence, judged, ...)
 * nothing is deleted and every reason is listed.
 *
 *   php artisan lab:test-delete 42 --dry-run
 *   php artisan lab:test-delete 42
 */
final class LabTestDeleteCommand extends Command
{
    protected $signature = 'lab:test-delete
        {id : The test id (lab_tests.id)}
        {--dry-run : List the revisions and runs it would delete, or why it is refused; remove nothing}';

    protected $description = 'Delete a test with its revisions, lanes, and every run and file they produced. Refused if any run must be kept.';

    public function handle(RunDeletion $deletion, LabTests $tests): int
    {
        $id = (int) $this->argument('id');
        try {
            $plan = $deletion->planTest($id);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($plan['refusals'] !== []) {
            $this->refused($id, $plan['refusals']);

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            $this->info("Test {$id} would be deleted: ".count($plan['tests']).' revision(s), '.count($plan['runs']).' run(s).');
            foreach ($plan['runs'] as $run) {
                $files = array_sum(array_column($run['paths'], 'files'));
                $this->line("  run #{$run['run']['id']} ({$run['run']['lab']}): ".array_sum($run['rows'])." rows, {$files} files");
            }

            return self::SUCCESS;
        }

        try {
            $removed = $tests->delete($id, 'cli', 'cli'.((getenv('USERNAME') ?: getenv('USER')) ? ':'.(getenv('USERNAME') ?: getenv('USER')) : ''));
        } catch (TestNotDeletable $e) {
            $this->refused($id, $e->reasons);

            return self::FAILURE;
        }
        $this->info("Test {$id} deleted: {$removed['revisions']} revision(s), {$removed['runs']} run(s), {$removed['files']} file(s).");

        return self::SUCCESS;
    }

    /** @param list<string> $reasons */
    private function refused(int $id, array $reasons): void
    {
        $this->error("Test {$id} will not be deleted; nothing was removed:");
        foreach ($reasons as $why) {
            $this->line('  - '.$why);
        }
    }
}
