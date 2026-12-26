<?php

declare(strict_types=1);

namespace App\Lab\Gc;

/**
 * Free and total space on the drive a path lives on. A class so the disk guard
 * and the "Needs you?" banner can be tested without reading the real drive
 * (TestCase binds a roomy fake; a guard test binds a full one).
 *
 * Null means the drive could not be read: callers report that as unknown,
 * never as "plenty of room".
 */
class DiskSpace
{
    public function free(string $path): ?float
    {
        $free = @disk_free_space($path);

        return $free === false ? null : (float) $free;
    }

    public function total(string $path): ?float
    {
        $total = @disk_total_space($path);

        return $total === false ? null : (float) $total;
    }
}
