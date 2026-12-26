<?php

declare(strict_types=1);

namespace App\Lab\Sites;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/** Small durable invalidations, atomically recorded with their CMS mutation. */
final class SiteLiveEvents
{
    public function record(int $laneId, string $revision, string $kind, string $actor, int $opCount): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Site changes must be recorded inside their transaction.');
        }
        $enabled = config('site-live.enabled') === true;
        $id = DB::table('site_page_events')->insertGetId([
            'lane_id' => $laneId, 'revision' => $revision, 'kind' => $kind,
            'actor' => $actor, 'op_count' => $opCount,
            'delivery' => $enabled ? 'pending' : 'disabled',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        if ($enabled) {
            // A queued broadcast on the model's single worker would sit behind
            // the entire build. The first-party HTTP publisher is bounded and
            // runs after commit; failure never replays an accepted CMS edit.
            DB::afterCommit(function () use ($id): void {
                try {
                    $this->deliver($id);
                } catch (Throwable) {
                    // Even bookkeeping may fail after commit. The durable
                    // pending/delivering fact remains; never report a committed
                    // edit as failed and induce a second application.
                }
            });
        }
    }

    /** Explicit retries are bounded; a crash during delivery remains visible. */
    public function deliver(int $id): void
    {
        if (config('site-live.enabled') !== true) {
            return;
        }
        $row = DB::transaction(function () use ($id): ?object {
            $row = DB::table('site_page_events')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || ! in_array($row->delivery, ['pending', 'failed'], true) || $row->attempts >= 3) {
                return null;
            }
            $claimed = DB::table('site_page_events')->where('id', $id)->where('delivery', $row->delivery)->where('attempts', $row->attempts)
                ->update(['delivery' => 'delivering', 'attempts' => $row->attempts + 1, 'last_attempt_at' => now(), 'updated_at' => now()]);

            return $claimed === 1 ? $row : null;
        });
        if ($row === null) {
            return;
        }
        $delivery = 'delivered';
        $failure = null;
        try {
            Broadcast::connection('fancy-live')->broadcast([new PrivateChannel('sites.'.$row->lane_id)], 'site.changed', [
                'id' => (int) $row->id, 'lane_id' => (int) $row->lane_id,
                'revision' => $row->revision, 'kind' => $row->kind, 'actor' => $row->actor,
                'op_count' => (int) $row->op_count, 'at' => $row->created_at,
            ]);
        } catch (Throwable) {
            $delivery = 'failed';
            $failure = 'transport_unavailable';
        }
        DB::table('site_page_events')->where('id', $id)->where('delivery', 'delivering')->update([
            'delivery' => $delivery, 'failure_code' => $failure, 'updated_at' => now(),
        ]);
    }
}
