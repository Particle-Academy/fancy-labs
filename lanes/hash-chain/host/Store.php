<?php

declare(strict_types=1);

namespace LabHashChain;

use FancyHashChain\CanonicalJson;
use FancyHashChain\HashChain;
use Generator;
use PDO;
use RuntimeException;
use Throwable;

/** Storage and locking belong to the app; hashing belongs to the candidate. */
final class Store
{
    public static function setup(PDO $pdo, array $job): void
    {
        $table = Connection::table($job['column']);
        $pdo->exec('CREATE TABLE '.$table.' (seq INTEGER PRIMARY KEY, position INTEGER NOT NULL, prev_hash TEXT NOT NULL, hash TEXT NOT NULL, payload '.$job['column'].' NOT NULL)');
        $pdo->exec('CREATE TABLE '.$table.'_anchor (id INTEGER PRIMARY KEY, count INTEGER NOT NULL, head TEXT NOT NULL)');
        $insert = $pdo->prepare('INSERT INTO '.$table.'_anchor (id, count, head) VALUES (1, 0, ?)');
        $insert->execute([HashChain::GENESIS]);
    }

    public static function append(PDO $pdo, array $job, mixed $payload, string $raw, bool $strict = false): array
    {
        $canonical = CanonicalJson::encode($payload, strictIntegers: $strict);
        $table = Connection::table($job['column']);
        $sqlite = $job['backend'] === 'sqlite';
        $sqlite ? $pdo->exec('BEGIN IMMEDIATE') : $pdo->beginTransaction();
        try {
            $last = $pdo->query('SELECT count, head FROM '.$table.'_anchor WHERE id = 1'.($sqlite ? '' : ' FOR UPDATE'))->fetch(PDO::FETCH_ASSOC);
            $seq = (int) $last['count'] + 1;
            if (! is_object($payload) || ($payload->seq ?? null) !== $seq) {
                throw new RuntimeException('The writer sequence does not match its locked stream.');
            }
            $hash = HashChain::hashOf($last['head'], $payload);
            $insert = $pdo->prepare('INSERT INTO '.$table.' (seq, position, prev_hash, hash, payload) VALUES (?, ?, ?, ?, ?)');
            $insert->execute([$seq, $seq, $last['head'], $hash, $raw]);
            $update = $pdo->prepare('UPDATE '.$table.'_anchor SET count = ?, head = ? WHERE id = 1');
            $update->execute([$seq, $hash]);
            $sqlite ? $pdo->exec('COMMIT') : $pdo->commit();
        } catch (Throwable $error) {
            $sqlite ? $pdo->exec('ROLLBACK') : $pdo->rollBack();
            throw $error;
        }

        return ['seq' => $seq, 'hash' => $hash, 'canonical' => $canonical];
    }

    public static function state(PDO $pdo, array $job): array
    {
        $table = Connection::table($job['column']);

        return ['count' => (int) $pdo->query('SELECT count(*) FROM '.$table)->fetchColumn(),
            'head' => $pdo->query('SELECT hash FROM '.$table.' ORDER BY seq DESC LIMIT 1')->fetchColumn()];
    }

    public static function saveBaseline(PDO $pdo, array $job): void
    {
        $table = Connection::table($job['column']);
        $pdo->exec('CREATE TABLE '.$table.'_baseline AS SELECT * FROM '.$table);
    }

    public static function scenario(PDO $pdo, array $job, string $scenario): void
    {
        if (! in_array($scenario, ['intact', 'changed', 'deleted', 'reordered', 'broken-link', 'tail'], true)) {
            throw new RuntimeException('Unknown corruption scenario.');
        }
        $table = Connection::table($job['column']);
        $pdo->exec('DELETE FROM '.$table);
        $pdo->exec('INSERT INTO '.$table.' SELECT * FROM '.$table.'_baseline');
        if ($scenario === 'changed') {
            $update = $pdo->prepare('UPDATE '.$table.' SET payload = ? WHERE seq = 2');
            $update->execute(['{"purpose":"hash-chain-lab/1","seq":2,"data":{"changed":true}}']);
        } elseif ($scenario === 'broken-link') {
            $update = $pdo->prepare('UPDATE '.$table.' SET prev_hash = ? WHERE seq = 2');
            $update->execute([HashChain::GENESIS]);
        } elseif ($scenario === 'deleted') {
            $pdo->exec('DELETE FROM '.$table.' WHERE seq = 2');
        } elseif ($scenario === 'tail') {
            $pdo->exec('DELETE FROM '.$table.' WHERE seq = 4');
        } elseif ($scenario === 'reordered') {
            $pdo->exec('UPDATE '.$table.' SET position = CASE seq WHEN 2 THEN 3 WHEN 3 THEN 2 ELSE position END');
        }
    }

    public static function verify(PDO $pdo, array $job): array
    {
        $table = Connection::table($job['column']);
        $type = $job['backend'] === 'pgsql' ? 'pg_typeof(payload)::text' : 'typeof(payload)';
        $statement = $pdo->query('SELECT seq, prev_hash, hash, payload, '.$type.' AS column_type FROM '.$table.' ORDER BY position');
        $fetched = 0;
        $observed = [];
        $stream = (static function () use ($statement, &$fetched, &$observed): Generator {
            while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
                $fetched++;
                $observed[] = ['seq' => (int) $row['seq'], 'raw' => $row['payload'], 'column_type' => $row['column_type']];
                yield $row;
            }
        })();
        // The verifier receives the database generator, never the observation array.
        $result = HashChain::verify($stream, static fn (array $row): mixed => json_decode($row['payload'], false, 512, JSON_THROW_ON_ERROR));
        $statement->closeCursor();

        return ['result' => $result, 'stream' => ['type' => get_debug_type($stream), 'fetched' => $fetched], 'rows' => $observed];
    }

    public static function refusals(PDO $pdo, array $job): array
    {
        self::scenario($pdo, $job, 'intact');
        $values = ['float' => [1.0, false], 'nested-float' => [(object) ['nested' => 1.5], false],
            'strict-positive' => [9007199254740993, true], 'strict-negative' => [-9007199254740993, true]];
        $result = [];
        foreach ($values as $name => [$value, $strict]) {
            $before = self::state($pdo, $job);
            $payload = (object) ['purpose' => 'hash-chain-lab/1', 'seq' => 5, 'data' => $value];
            $exception = null;
            try {
                self::append($pdo, $job, $payload, json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), $strict);
            } catch (Throwable $error) {
                $exception = get_class($error);
            }
            $result[] = ['name' => $name, 'exception' => $exception, 'before' => $before, 'after' => self::state($pdo, $job)];
        }

        return $result;
    }
}
