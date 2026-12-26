<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

/**
 * Genie hands every process in the fancy.agi workspace the SHOWCASE's database
 * (DB_CONNECTION, DB_DATABASE and the rest), and a real environment variable
 * beats .env. On 2026-11-05 that pointed the live lab at the showcase's
 * Postgres. The lab now names its own database with FLABS_DB_DATABASE, which
 * nothing else sets.
 */
final class LabDatabaseIsItsOwnTest extends TestCase
{
    /**
     * Reads config/database.php with the given variables, then puts every one
     * back EXACTLY as it was. Unsetting instead once leaked the showcase's
     * DB_DATABASE (Genie writes it into .env) into every later test.
     *
     * @param  array<string, string|null>  $vars  null means "not set"
     */
    private function databaseConfigWith(array $vars): array
    {
        $saved = [];
        foreach ($vars as $key => $value) {
            $saved[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null,
                array_key_exists($key, $_ENV), array_key_exists($key, $_SERVER)];
            $this->setVariable($key, $value);
        }

        try {
            return require base_path('config/database.php');
        } finally {
            foreach ($saved as $key => [$process, $env, $server, $hadEnv, $hadServer]) {
                $process === false ? putenv($key) : putenv("{$key}={$process}");
                if ($hadEnv) {
                    $_ENV[$key] = $env;
                } else {
                    unset($_ENV[$key]);
                }
                if ($hadServer) {
                    $_SERVER[$key] = $server;
                } else {
                    unset($_SERVER[$key]);
                }
            }
        }
    }

    private function setVariable(string $key, ?string $value): void
    {
        if ($value === null) {
            putenv($key);
            unset($_ENV[$key], $_SERVER[$key]);

            return;
        }
        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    public function test_flabs_db_database_beats_the_db_database_every_process_inherits(): void
    {
        $config = $this->databaseConfigWith([
            'DB_DATABASE' => 'the_showcase_database',
            'FLABS_DB_DATABASE' => 'flabs',
        ]);

        $this->assertSame('flabs', $config['connections']['pgsql']['database']);
    }

    public function test_it_falls_back_to_db_database_when_flabs_db_database_is_unset(): void
    {
        $config = $this->databaseConfigWith(['DB_DATABASE' => 'something_else', 'FLABS_DB_DATABASE' => null]);

        $this->assertSame('something_else', $config['connections']['pgsql']['database']);
    }

    public function test_the_suite_itself_never_runs_against_a_real_database(): void
    {
        // phpunit.xml pins both with <env force> and <server force>. If this ever
        // reads pgsql or a real database name, RefreshDatabase is aimed at live data.
        $this->assertSame('sqlite', config('database.default'));
        $this->assertSame(':memory:', config('database.connections.sqlite.database'));
    }
}
