<?php

declare(strict_types=1);

namespace App\Lab\Advisor;

use Illuminate\Support\Facades\File;
use RuntimeException;

/** A run approval is consumed once; keep these records outside disposable host caches. */
final class AdvisorPaidGrant
{
    private static function path(): string
    {
        AdvisorRunner::assertPaidApproval();

        return rtrim((string) config('advisor_lab.approval_root'), '/\\').'/'.hash('sha256', (string) config('advisor_lab.paid_approval')).'.json';
    }

    public static function claim(int $runId): void
    {
        if ($runId < 1) {
            throw new RuntimeException('An advisor paid approval needs a real run id.');
        }
        $path = self::path();
        File::ensureDirectoryExists(dirname($path));
        $handle = fopen($path, 'c+');
        if ($handle === false || ! flock($handle, LOCK_EX)) {
            throw new RuntimeException('Cannot lock the owner paid approval.');
        }
        try {
            $raw = stream_get_contents($handle);
            if ($raw === false) {
                throw new RuntimeException('Cannot read the owner paid approval.');
            }
            if ($raw !== '') {
                $record = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                if (($record['run_id'] ?? null) !== $runId || ($record['approval'] ?? null) !== config('advisor_lab.paid_approval')) {
                    throw new RuntimeException('This owner paid approval is already bound to another run.');
                }

                return;
            }
            $record = json_encode(['run_id' => $runId, 'approval' => config('advisor_lab.paid_approval'), 'at' => gmdate('c')], JSON_THROW_ON_ERROR);
            if (fwrite($handle, $record) !== strlen($record) || ! fflush($handle) || ! fsync($handle)) {
                throw new RuntimeException('Cannot durably bind the owner paid approval.');
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    public static function assertForRun(int $runId): void
    {
        $path = self::path();
        $record = is_file($path) ? json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR) : [];
        if (($record['run_id'] ?? null) !== $runId || ($record['approval'] ?? null) !== config('advisor_lab.paid_approval')) {
            throw new RuntimeException('No owner paid approval is bound to this run.');
        }
    }
}
