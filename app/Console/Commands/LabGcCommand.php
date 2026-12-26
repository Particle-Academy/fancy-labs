<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Gc\LabGc;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * The lab's garbage collection (App\Lab\Gc\LabGc). Records > Storage shows
 * the same plan and every sweep.
 *
 *   php artisan lab:gc --dry-run    what a sweep would remove, kept and why (stored as the preview)
 *   php artisan lab:gc              sweep now (the scheduler runs it daily)
 *   php artisan lab:gc --guard      below the free-space guard: one urgent sweep
 *
 * Exits non-zero when anything failed or could not be read, and when the drive
 * is still below the guard after an urgent sweep: a sweep never fails quietly.
 */
final class LabGcCommand extends Command
{
    protected $signature = 'lab:gc
        {--dry-run : Report what a sweep would remove and keep; remove nothing}
        {--guard : Check free space; below lab.gc.guard_free_gb, run one urgent sweep}
        {--urgent : Sweep with the urgent limits (lab.gc.urgent.*)}
        {--scheduled : Record the sweep as the daily one}
        {--json : Print the report as JSON}';

    protected $description = 'Remove idle build caches, old temp and old runs from the lab storage. Keeps cited, running, judged and the latest runs. Audited.';

    public function handle(LabGc $gc): int
    {
        try {
            if ($this->option('guard')) {
                return $this->guard($gc);
            }
            if ($this->option('dry-run')) {
                $plan = $gc->dryRun($this->actor());
                $this->option('json') ? $this->line((string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) : $this->describePlan($plan);

                return $plan['errors'] === [] ? self::SUCCESS : self::FAILURE;
            }
            $mode = $this->option('urgent') ? 'urgent' : ($this->option('scheduled') ? 'daily' : 'manual');

            return $this->report($gc->sweep($mode, $this->actor()));
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function guard(LabGc $gc): int
    {
        $r = $gc->guard($this->actor());
        $free = self::gb($r['disk']['free']);
        $limit = self::gb($r['disk']['threshold']);
        if ($r['swept'] === null && $r['cooling'] === null) {
            $this->info("{$free} free on the lab's drive, above the {$limit} guard. Nothing to do.");

            return self::SUCCESS;
        }
        if ($r['cooling'] !== null) {
            $this->warn("{$free} free, below the {$limit} guard. An urgent sweep (#{$r['cooling']['id']}) already ran at {$r['cooling']['started_at']}; the next is allowed after the cooldown.");

            return self::FAILURE;
        }
        $this->warn("{$free} free, below the {$limit} guard: ran an urgent sweep.");
        $code = $this->report($r['swept']);
        $after = $r['after']['free'] ?? null;
        if ($after !== null && $after < $r['disk']['threshold']) {
            $this->error('Still below the guard after the urgent sweep ('.self::gb($after).' free). The rest has to be freed outside what the lab may delete.');

            return self::FAILURE;
        }

        return $code;
    }

    /** @param array<string,mixed> $sweep */
    private function report(array $sweep): int
    {
        if ($this->option('json')) {
            $this->line((string) json_encode($sweep, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info("Storage sweep #{$sweep['id']} ({$sweep['mode']}): freed {$sweep['freed_bytes']} bytes (".self::gb((float) $sweep['freed_bytes']).').');
            foreach ($sweep['counts'] as $category => $c) {
                $this->line(sprintf('  %-6s removed %d, kept at delete time %d, failed %d, %s', $category, $c['removed'], $c['kept'], $c['failed'], self::gb((float) $c['bytes'])));
            }
            foreach ($sweep['errors'] as $error) {
                $this->error('  '.$error);
            }
        }

        return $sweep['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /** @param array<string,mixed> $plan */
    private function describePlan(array $plan): void
    {
        $total = array_sum(array_column($plan['totals'], 'bytes'));
        $this->info("Dry run #{$plan['id']}: a sweep would free {$total} bytes (".self::gb((float) $total).'), removing '.count($plan['remove']).' items. Nothing was removed.');
        foreach ($plan['totals'] as $category => $t) {
            $this->line(sprintf('  %-6s %d items, %s', $category, $t['items'], self::gb((float) $t['bytes'])));
        }
        foreach ($plan['remove'] as $item) {
            $what = $item['path'] ?? 'run #'.$item['run_id'];
            $this->line("  remove [{$item['category']}] {$what}  (".self::gb((float) $item['bytes']).": {$item['why']})");
        }
        foreach ($plan['keep'] as $item) {
            $what = $item['path'] ?? 'run #'.$item['run_id'];
            $this->line("  keep   [{$item['category']}] {$what}  ({$item['why']})", null, 'v');
        }
        $this->line('  kept: '.count($plan['keep']).' items (-v lists them)');
        foreach ($plan['errors'] as $error) {
            $this->error('  '.$error);
        }
        $disk = $plan['disk'];
        $this->line('  drive: '.self::gb($disk['free']).' free of '.self::gb($disk['total']).', guard '.self::gb($disk['threshold']));
    }

    private static function gb(?float $bytes): string
    {
        return $bytes === null ? 'unknown' : number_format($bytes / 1024 ** 3, 2).' GB';
    }

    private function actor(): string
    {
        $user = getenv('USERNAME') ?: getenv('USER') ?: '';

        return 'cli'.($user !== '' ? ':'.$user : '');
    }
}
