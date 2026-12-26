<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\SiteConfigs;
use Illuminate\Console\Command;

/**
 * Save a site configuration for every website lane that ran before lanes saved
 * their own (App\Lab\Sites\SiteConfigs), recovered from its stored page
 * session. Idempotent: a lane that already has one is left alone.
 *
 *   php artisan lab:site-config-backfill --dry-run
 *   php artisan lab:site-config-backfill
 */
final class LabSiteConfigBackfillCommand extends Command
{
    protected $signature = 'lab:site-config-backfill {--dry-run : Count what would be recovered; save nothing}';

    protected $description = 'Recover saved site configurations for website lanes from their stored pages, and report what could not be.';

    public function handle(SiteConfigs $configs): int
    {
        $dry = (bool) $this->option('dry-run');
        $result = $configs->backfill($dry);
        $saved = $result['saved']['finished'] + $result['saved']['draft'];

        $this->info(($dry ? 'Would save ' : 'Saved ').$saved." ({$result['saved']['finished']} finished, {$result['saved']['draft']} last drafts of builds that never finished).");
        $this->line("Already saved: {$result['already']}.");
        foreach ($result['unrecoverable'] as $reason => $lanes) {
            $this->line('Not recoverable, '.count($lanes).' '.(count($lanes) === 1 ? 'lane' : 'lanes')." ({$reason}): ".implode(', ', $lanes));
        }
        foreach ($result['other_kinds'] as $kind => $count) {
            $this->line("Not a built site, {$count} {$kind} lane(s): a hand-written reference served by a host, nothing a builder made.");
        }

        return self::SUCCESS;
    }
}
