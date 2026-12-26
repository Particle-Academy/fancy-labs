<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Lanes\LabRuns;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

/**
 * Cancel one queued or stuck-running lane, audited. The run room's
 * "Cancel stuck lane" does the same (LabRuns::cancelLane).
 *
 *   php artisan lab:lane-cancel 758 --reason="Worker died when the run was interrupted."
 *
 * Deletes nothing: the lane's report, activity and spend stay.
 */
final class LabLaneCancelCommand extends Command
{
    protected $signature = 'lab:lane-cancel
        {id : The lane id (lab_lanes.id)}
        {--reason= : Why (required; it goes in the lane activity audit)}';

    protected $description = 'Cancel one queued or stuck-running lane, with an audited reason. Deletes nothing.';

    public function handle(): int
    {
        $id = (int) $this->argument('id');
        try {
            $run = (new LabRuns)->cancelLane($id, (string) $this->option('reason'), 'cli');
        } catch (InvalidArgumentException|RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        $this->info("Lane {$id} cancelled. Run #{$run['id']} is {$run['state']}.");

        return self::SUCCESS;
    }
}
