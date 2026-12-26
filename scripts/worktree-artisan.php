<?php

use App\Support\Database\WorktreeDatabaseGuard;

// Defense in depth: clear every inherited DB_* key in every PHP precedence
// channel before Dotenv/Laravel is loaded. The application guard remains binding.
foreach (array_unique(array_merge(array_keys(getenv()), array_keys($_ENV), array_keys($_SERVER))) as $key) {
    if (str_starts_with(strtoupper($key), 'DB_') || strtoupper($key) === 'FLABS_DB_DATABASE') {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);
    }
}

require __DIR__.'/../vendor/autoload.php';

$guard = new WorktreeDatabaseGuard(dirname(__DIR__));
$database = $guard->localDatabase();
$guard->validate(['driver' => 'sqlite', 'database' => $database]);
if (! is_file($database) && ! touch($database)) {
    fwrite(STDERR, "Cannot create worktree SQLite database.\n");
    exit(1);
}
foreach (['DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => $database, 'DB_URL' => '', 'FLABS_DB_DATABASE' => ''] as $key => $value) {
    putenv($key.'='.$value);
    $_ENV[$key] = $_SERVER[$key] = $value;
}

require __DIR__.'/../artisan';
