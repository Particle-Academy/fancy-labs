<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Recognizes a historical migration without publishing its deployment name. */
final class LegacyMigrationIdentity
{
    public static function applied(string $fingerprint): bool
    {
        if (! Schema::hasTable('migrations')) {
            return false;
        }
        foreach (DB::table('migrations')->pluck('migration') as $name) {
            if (hash_equals($fingerprint, hash('sha256', $name))) {
                return true;
            }
        }

        return false;
    }
}
