<?php

declare(strict_types=1);

namespace App\Lab\Gc;

use Illuminate\Support\Carbon;
use RuntimeException;

/**
 * What the lab's storage needs from the owner, as "Needs you?" items
 * (OwnerAttention's `storage` source): the drive below the free-space guard,
 * a storage sweep that failed a deletion or never finished, and a sweep
 * overdue because the scheduler is not running.
 *
 * A drive whose free space cannot be read throws, so the banner says it could
 * not check rather than "nothing needs you".
 */
final class StorageAttention
{
    public function __construct(private readonly LabGc $gc) {}

    /** @return list<array{kind:string, text:string, href:string}> */
    public function items(): array
    {
        $items = [];
        $href = '/records/storage';
        $disk = $this->gc->disk();
        if ($disk['free'] === null) {
            throw new RuntimeException('Could not read the free space on the lab\'s drive.');
        }
        $gb = static fn (float $b): string => number_format($b / 1024 ** 3, 1).' GB';
        if ($disk['below']) {
            $urgent = LabGc::latest(['urgent']);
            $items[] = ['kind' => 'storage', 'href' => $href, 'text' => "free up space on the lab's drive: {$gb($disk['free'])} free, below the {$gb($disk['threshold'])} guard"
                .($urgent === null ? '; no urgent sweep has run yet' : "; the urgent sweep at {$urgent['started_at']} freed {$gb((float) $urgent['freed_bytes'])}, so the rest has to be freed outside what the lab may delete")];
        }

        $last = LabGc::latest(['daily', 'manual', 'urgent']);
        if ($last === null) {
            return $items;
        }
        $problems = count((array) ($last['errors'] ?? []));
        $stuck = $last['status'] === 'running' && Carbon::parse($last['started_at'])->lt(now()->subHours(6));
        if ($stuck) {
            $items[] = ['kind' => 'storage', 'href' => $href, 'text' => "check storage sweep #{$last['id']}: it started at {$last['started_at']} and never finished"];
        } elseif (in_array($last['status'], ['partial', 'failed'], true)) {
            $items[] = ['kind' => 'storage', 'href' => $href, 'text' => "check storage sweep #{$last['id']} ({$last['started_at']}): {$problems} ".($problems === 1 ? 'problem' : 'problems').' (a deletion failed or a record could not be read)'];
        }
        $stale = (float) config('lab.gc.stale_sweep_hours', 48);
        if (! $stuck && $last['status'] !== 'running' && Carbon::parse($last['started_at'])->lt(now()->subMinutes((int) round($stale * 60)))) {
            $items[] = ['kind' => 'storage', 'href' => $href, 'text' => "check the lab's scheduler: the last storage sweep was at {$last['started_at']}, and one runs daily"];
        }

        return $items;
    }
}
