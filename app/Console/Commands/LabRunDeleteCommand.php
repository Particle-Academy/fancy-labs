<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\RunDeletion;
use App\Lab\Lanes\RunNotDeletable;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Delete lab runs, and every file each one wrote. The run room's "Delete run"
 * does the same through the same class (App\Lab\Lanes\RunDeletion), so the two
 * refuse the same runs for the same reasons.
 *
 *   php artisan lab:run-delete 512 513 --dry-run
 *   php artisan lab:run-delete 512
 *
 * Refused: a run still running, a run a lab certificate cites, a run in a site
 * RSI session, a run whose scoring point a calibration measured. Each delete is
 * audited (/records/deletions).
 */
final class LabRunDeleteCommand extends Command
{
    protected $signature = 'lab:run-delete
        {runs* : One or more run ids (lab_runs.id)}
        {--dry-run : List what would be removed and why a run would be refused; remove nothing}';

    protected $description = 'Delete lab runs with every row and file they created. Refuses running and certified runs. Audited.';

    public function handle(RunDeletion $deletion): int
    {
        $failed = false;
        foreach (array_map('intval', (array) $this->argument('runs')) as $id) {
            try {
                $plan = $deletion->plan($id);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());
                $failed = true;

                continue;
            }

            if ($plan['refusals'] !== []) {
                $this->error("Run {$id} will not be deleted:");
                foreach ($plan['refusals'] as $why) {
                    $this->line('  - '.$why);
                }
                $failed = true;

                continue;
            }

            if ($this->option('dry-run')) {
                $this->info("Run {$id} ({$plan['run']['lab']}) would be deleted:");
                $this->describe($plan);

                continue;
            }

            try {
                $summary = $deletion->delete($id, 'cli', $this->actor());
            } catch (RunNotDeletable $e) {
                $this->error("Run {$id} will not be deleted:");
                foreach ($e->reasons as $why) {
                    $this->line('  - '.$why);
                }
                $failed = true;

                continue;
            }
            $this->info("Run {$id} deleted: ".array_sum($summary['rows']).' rows, '.$summary['files'].' files ('.$summary['bytes'].' bytes).');
            foreach ($summary['failed'] as $path) {
                $this->warn('  could not remove '.$path);
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string,mixed> $plan */
    private function describe(array $plan): void
    {
        foreach (array_filter($plan['rows']) as $table => $count) {
            $this->line("  {$count} row(s) in {$table}");
        }
        foreach ($plan['paths'] as $path) {
            $this->line("  {$path['path']}  [{$path['kind']}: {$path['files']} files, {$path['bytes']} bytes]");
        }
        foreach ($plan['shared'] as $shared) {
            $this->line("  kept {$shared['path']}: {$shared['why']}");
        }
        if ($plan['spend_usd'] > 0) {
            $this->line('  spend recorded against the run: $'.number_format($plan['spend_usd'], 4).' (kept in the audit line)');
        }
    }

    private function actor(): string
    {
        $user = getenv('USERNAME') ?: getenv('USER') ?: '';

        return 'cli'.($user !== '' ? ':'.$user : '');
    }
}
