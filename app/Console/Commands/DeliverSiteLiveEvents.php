<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Lab\Sites\SiteLiveEvents;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Operator recovery of known unsent invalidations; never reapply CMS edits. */
final class DeliverSiteLiveEvents extends Command
{
    protected $signature = 'sites:live-deliver {--limit=20 : Maximum events to try, from 1 to 100}';

    protected $description = 'Explicitly retry pending/failed site invalidations, at most three attempts per event';

    public function handle(SiteLiveEvents $events): int
    {
        $limit = (string) $this->option('limit');
        if (config('site-live.enabled') !== true || ! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 100 || (string) (int) $limit !== $limit) {
            $this->error('Live delivery must be enabled and --limit must be from 1 to 100.');

            return 2;
        }
        $ids = DB::table('site_page_events')->whereIn('delivery', ['pending', 'failed'])->where('attempts', '<', 3)
            ->orderBy('id')->limit((int) $limit)->pluck('id')->all();
        foreach ($ids as $id) {
            $events->deliver((int) $id);
        }
        $failed = $ids === [] ? 0 : DB::table('site_page_events')->whereIn('id', $ids)->where('delivery', '!=', 'delivered')->count();
        $this->line(json_encode(['examined' => count($ids), 'not_delivered' => $failed], JSON_THROW_ON_ERROR));

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
