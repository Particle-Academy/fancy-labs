<?php

declare(strict_types=1);

namespace LabHashChain;

use PDO;
use RuntimeException;

final class Connection
{
    public static function assertName(string $expected, string $actual): void
    {
        if (preg_match('/^flabs_hash_chain_[0-9a-f]{16}$/D', $expected) !== 1 || $actual !== $expected) {
            throw new RuntimeException('The hash-chain connection is not its exact owned throwaway database.');
        }
    }

    public static function open(array $job, array $private): PDO
    {
        if ($job['backend'] === 'sqlite') {
            $database = $job['database'];
            $parent = realpath(dirname($database));
            if ($parent === false || $parent !== realpath($job['run_dir']) || basename($database) !== 'chain.sqlite' || is_link($database)) {
                throw new RuntimeException('SQLite must use the capture-owned file.');
            }
            $pdo = new PDO('sqlite:'.$database);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->exec('PRAGMA busy_timeout = '.(int) $job['limits']['sqlite_busy_timeout_ms']);

            return $pdo;
        }
        if ($job['backend'] !== 'pgsql' || ! isset($private['host'], $private['port'], $private['username'], $private['password'])) {
            throw new RuntimeException('A dedicated PostgreSQL transport is required; no default connection is used.');
        }
        $expected = $private['database'] ?? '';
        // Bind the public job to the name retained privately by the creator.
        self::assertName($expected, $job['database']);
        foreach (['host', 'username'] as $key) {
            if (! is_string($private[$key]) || preg_match('/[;\x00\r\n]/', $private[$key])) {
                throw new RuntimeException('Invalid private PostgreSQL transport.');
            }
        }
        $port = filter_var($private['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new RuntimeException('Invalid private PostgreSQL port.');
        }
        $dsn = 'pgsql:host='.$private['host'].';port='.$port.';dbname='.$job['database'].';connect_timeout='.(int) $job['limits']['connect_timeout'];
        $pdo = new PDO($dsn, $private['username'], $private['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
        // This is checked on every independent writer/reader before any write.
        self::assertName($expected, $pdo->query('select current_database()')->fetchColumn());
        $pdo->exec('SET statement_timeout = '.(int) $job['limits']['database_timeout_ms']);

        return $pdo;
    }

    public static function table(string $column): string
    {
        if (! in_array($column, ['text', 'json', 'jsonb'], true)) {
            throw new RuntimeException('Unknown fixture column type.');
        }

        return 'hash_chain_'.$column;
    }
}
