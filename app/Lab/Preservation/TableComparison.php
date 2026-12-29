<?php

declare(strict_types=1);

namespace App\Lab\Preservation;

use RuntimeException;

/** Row witnesses stay strict; only reopened cache/session tables are volatile. */
final class TableComparison
{
    public static function shouldCompare(string $table, bool $applicationDown): bool
    {
        return $applicationDown || ! in_array($table, ['cache', 'sessions'], true);
    }

    public static function assertRows(string $table, int $missing, int $extra, ?int $allowedExtra): void
    {
        if ($missing !== 0) {
            throw new RuntimeException('Preservation mismatch in '.$table.': a prior row changed or disappeared.');
        }
        if ($allowedExtra !== null && $extra !== $allowedExtra) {
            throw new RuntimeException('Preservation mismatch in '.$table.': an unexpected row was added.');
        }
    }
}
