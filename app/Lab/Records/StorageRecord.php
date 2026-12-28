<?php

declare(strict_types=1);

namespace App\Lab\Records;

use App\Lab\Gc\LabGc;
use App\Lab\Gc\StorageAttention;
use Throwable;

/**
 * Records > Storage: what `lab:gc` reports, read from the same class.
 *
 * The page reads; it never sweeps or measures. Measuring the storage walks
 * every file (half a gigabyte of node_modules per golden host), so usage and
 * the next sweep's plan come from the latest dry run, which the scheduler runs
 * every six hours, and the page says when that was. Free space is read live.
 */
final class StorageRecord
{
    public function __construct(private readonly LabGc $gc, private readonly StorageAttention $attention) {}

    /** @return array<string,mixed> */
    public function present(): array
    {
        $preview = LabGc::latest(['dry-run']);
        $history = LabGc::history();
        try {
            $needs = $this->attention->items();
        } catch (Throwable $e) {
            $needs = [['kind' => 'storage', 'text' => $e->getMessage(), 'href' => '/records/storage']];
        }

        return [
            'disk' => $this->gc->disk(),
            'settings' => $this->gc->settings(),
            'urgentSettings' => $this->gc->settings(true),
            'categories' => LabGc::CATEGORIES,
            'report' => $preview,
            // A sweep after the preview has changed what it describes.
            'previewStale' => $preview !== null && $history !== [] && $history[0]['id'] > $preview['id'],
            'sweeps' => $history,
            'needs' => $needs,
        ];
    }
}
