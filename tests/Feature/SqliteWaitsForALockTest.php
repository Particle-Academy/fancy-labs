<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * The lab's SQLite connection waits for a lock instead of failing on it.
 *
 * The queue worker and every web request write to one file. With no busy
 * timeout and the rollback journal, a lane's build met a lock and failed at once
 * -- "SQLSTATE[HY000]: General error: 5 database is locked" -- halfway through
 * writing the harness's thread, and the lane recorded the package as failing.
 *
 * Asserted on a REAL file connection built from the app's own config, reading
 * the pragmas back from SQLite: a config array can say anything; the connection
 * is what the worker gets.
 */
final class SqliteWaitsForALockTest extends TestCase
{
    public function test_a_file_connection_waits_on_a_lock_and_uses_the_write_ahead_log(): void
    {
        $path = storage_path('framework/testing/flabs-lock-'.bin2hex(random_bytes(4)).'.sqlite');
        File::ensureDirectoryExists(dirname($path));
        touch($path);

        config(['database.connections.lock_check' => array_merge(config('database.connections.sqlite'), ['database' => $path])]);

        try {
            $connection = DB::connection('lock_check');

            $this->assertGreaterThanOrEqual(5000, (int) array_values((array) $connection->selectOne('pragma busy_timeout'))[0], 'A writer that meets a lock must wait for it.');
            $this->assertSame('wal', strtolower((string) array_values((array) $connection->selectOne('pragma journal_mode'))[0]), 'Readers and one writer must be able to overlap.');
        } finally {
            DB::purge('lock_check');
            foreach ([$path, $path.'-wal', $path.'-shm'] as $file) {
                @unlink($file);
            }
        }
    }
}
