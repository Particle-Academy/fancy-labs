<?php

declare(strict_types=1);

namespace LabHashChain;

use stdClass;

/** Judge observed results against independent vectors, never a driver's pass flag. */
final class Checks
{
    public static function evaluate(array $matrix, array $candidate, int $exit): array
    {
        $rows = json_decode(file_get_contents(__DIR__.'/cases.json'), true, flags: JSON_THROW_ON_ERROR)['rows'];
        $head = $rows[3]['hash'];
        $anchor = ['count' => 4, 'head' => $head];
        $steps = [];
        $failures = [];
        $add = static function (string $backend, string $check, bool $pass, string $detail) use (&$steps, &$failures): void {
            $steps[] = ['backend' => $backend, 'check' => $check, 'pass' => $pass, 'detail' => $detail];
            if (! $pass) {
                $failures[] = ['backend' => $backend, 'check' => $check, 'step' => null, 'detail' => $detail];
            }
        };
        $add('matrix', 'driver', $exit === 0 && ($matrix['schema'] ?? null) === 'hash-chain-database-v1'
            && ($matrix['external_model_calls'] ?? null) === 0 && in_array($matrix['cost_usd'] ?? null, [0, 0.0], true),
            'A complete zero-exit, zero-paid native capture is required.');
        $pg = $matrix['postgres'] ?? [];
        $available = ($pg['status'] ?? null) === 'available';
        $unavailable = ($pg['status'] ?? null) === 'unavailable' && is_string($pg['reason'] ?? null) && trim($pg['reason']) !== '';
        $add('matrix', 'postgres', $available || $unavailable,
            $available ? 'Private PostgreSQL must cover text, json and jsonb.' : 'PostgreSQL NOT COVERED: '.($pg['reason'] ?? 'availability was not reported'));
        $cleanup = $pg['cleanup'] ?? [];
        $created = $cleanup['created'] ?? null;
        $add('matrix', 'database-cleanup', is_bool($created) && ($cleanup['terminated_other_sessions'] ?? null) === false
            && ($created ? (($cleanup['dropped'] ?? null) === true && ($cleanup['absent_after_drop'] ?? null) === true && preg_match('/^flabs_hash_chain_[0-9a-f]{16}$/D', (string) ($cleanup['database'] ?? '')) === 1)
                : (($cleanup['database'] ?? null) === null && ($cleanup['dropped'] ?? null) === null))
            && ($cleanup['private_cluster_stopped'] ?? true) !== false,
            'Only an actually created, exact owned database may be dropped; leftover names must fail and be reported.');
        if ($available) {
            $add('matrix', 'postgres', ($pg['identity_guarded'] ?? null) === true && ($created === true)
                && ($cleanup['database'] ?? null) === ($pg['database'] ?? null), 'Every PostgreSQL capture must use the same guarded, created database.');
        }
        $backends = ['sqlite-text', ...($available ? ['postgres-text', 'postgres-json', 'postgres-jsonb'] : [])];
        $actual = array_keys($matrix['captures'] ?? []);
        sort($actual);
        $expectedKeys = $backends;
        sort($expectedKeys);
        $add('matrix', 'postgres', $actual === $expectedKeys, 'No backend can disappear silently or be claimed without its availability proof.');

        foreach ($backends as $key) {
            $capture = $matrix['captures'][$key] ?? [];
            [$backend, $column] = explode('-', $key);
            $add($key, 'database', ($capture['database_owned'] ?? null) === true
                && ($capture['backend'] ?? null) === ($backend === 'postgres' ? 'pgsql' : 'sqlite')
                && ($capture['column'] ?? null) === $column, 'Only the fixture-owned database and declared SQL column type are accepted.');
            if ($backend === 'postgres') {
                $add($key, 'database', ($capture['database'] ?? null) === ($pg['database'] ?? null), 'PostgreSQL connections must name the exact database created for this capture.');
            }
            $writers = $capture['writers'] ?? [];
            $pids = array_column($writers, 'pid');
            $add($key, 'separate-processes', count($writers) === 4 && array_column($writers, 'seq') === [1, 2, 3, 4]
                && count(array_unique($pids)) >= 2 && count(array_filter($pids, static fn ($pid) => is_int($pid) && $pid > 0)) === 4,
                'The four appends must be persisted by separate PHP processes.');
            $correctWrites = count($writers) === 4;
            foreach ($rows as $i => $row) {
                $correctWrites = $correctWrites && ($writers[$i]['hash'] ?? null) === $row['hash']
                    && ($writers[$i]['canonical'] ?? null) === $row['canonical'];
            }
            $add($key, 'intact', $correctWrites, 'Each persisted append must match independently generated canonical bytes and SHA-256.');
            $expected = [
                'intact' => ['ok' => true, 'checked' => 4, 'head' => $head],
                'changed' => ['ok' => false, 'checked' => 1, 'head' => $rows[0]['hash'], 'seq' => 2, 'problem' => 'hash_mismatch'],
                'deleted' => ['ok' => false, 'checked' => 1, 'head' => $rows[0]['hash'], 'seq' => 3, 'problem' => 'sequence_gap'],
                'reordered' => ['ok' => false, 'checked' => 1, 'head' => $rows[0]['hash'], 'seq' => 3, 'problem' => 'sequence_gap'],
                'broken-link' => ['ok' => false, 'checked' => 1, 'head' => $rows[0]['hash'], 'seq' => 2, 'problem' => 'broken_link'],
                'tail' => ['ok' => true, 'checked' => 3, 'head' => $rows[2]['hash']],
            ];
            foreach ($expected as $name => $value) {
                $add($key, $name === 'tail' ? 'tail-anchor' : $name, ($capture[$name]['result'] ?? null) === $value,
                    'The database-streamed '.$name.' result must keep its exact outcome, head, count, problem and sequence.');
                $fetched = match ($name) {
                    'intact' => 4, 'tail' => 3, default => 2
                };
                $stream = $capture[$name]['stream'] ?? [];
                $add($key, 'streaming', ($stream['type'] ?? null) === 'Generator' && ($stream['fetched'] ?? null) === $fetched,
                    'Verification must consume a database generator once, stopping at the first failed row.');
            }
            $tail = $capture['tail']['result'] ?? [];
            $retained = $capture['anchor'] ?? null;
            $add($key, 'tail-anchor', $retained === $anchor && ($tail['ok'] ?? null) === true
                && ['count' => $tail['checked'] ?? null, 'head' => $tail['head'] ?? null] !== $retained,
                'verify alone accepts a valid prefix; the separately retained head/count detects the removed newest row.');

            $readBack = $capture['roundtrip'] ?? [];
            $shape = count($readBack) === 4;
            $rawSame = true;
            foreach ($rows as $i => $row) {
                $actualRow = $readBack[$i] ?? [];
                $raw = $actualRow['raw'] ?? null;
                $shape = $shape && ($actualRow['seq'] ?? null) === $row['seq'] && is_string($raw)
                    && ($actualRow['column_type'] ?? null) === $column
                    && self::sameJson($raw, $row['raw']);
                $rawSame = $rawSame && $raw === $row['raw'];
            }
            $add($key, 'roundtrip', $shape, 'Database read-back must preserve object/list types, numeric-looking keys, Unicode and exact integers.');
            $add($key, 'storage-representation', $column === 'jsonb' ? ! $rawSame : $rawSame,
                $column === 'jsonb' ? 'jsonb changes raw JSON representation; canonicalized decoded payloads must still verify.' : 'Text/json storage must return the original input text exactly.');
            $refusals = $capture['refusals'] ?? [];
            $refused = array_column($refusals, 'name') === ['float', 'nested-float', 'strict-positive', 'strict-negative'];
            foreach ($refusals as $refusal) {
                $refused = $refused && ($refusal['exception'] ?? null) === 'InvalidArgumentException'
                    && ($refusal['before'] ?? null) === $anchor && ($refusal['after'] ?? null) === $anchor;
            }
            $add($key, 'refusals', $refused, 'Float and strict-integer refusals must leave the database count and head unchanged.');

            $proofs = [...array_column($writers, 'candidate')];
            foreach (array_keys($expected) as $name) {
                $proofs[] = $capture[$name]['candidate'] ?? [];
            }
            $identity = count($proofs) === 10 && ($candidate['name'] ?? null) === Provenance::NAME
                && preg_match('/^[0-9a-f]{40}$/D', (string) ($candidate['commit'] ?? '')) === 1;
            foreach ($proofs as $proof) {
                $identity = $identity && ($proof['name'] ?? null) === Provenance::NAME
                    && ($proof['commit'] ?? null) === ($candidate['commit'] ?? null);
                foreach (['src/CanonicalJson.php', 'src/HashChain.php'] as $file) {
                    $hash = $candidate['files'][$file] ?? null;
                    $identity = $identity && is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1
                        && ($proof['loaded_files'][$file] ?? null) === $hash;
                }
            }
            $add($key, 'candidate', $identity, 'Every writer/reader must exercise the selected commit and exact loaded source bytes.');
        }

        return ['steps' => $steps, 'failures' => $failures];
    }

    /** Type-preserving independent JSON comparison; object key order is immaterial. */
    private static function sameJson(string $left, string $right): bool
    {
        try {
            return self::same(json_decode($left, false, 512, JSON_THROW_ON_ERROR), json_decode($right, false, 512, JSON_THROW_ON_ERROR));
        } catch (\Throwable) {
            return false;
        }
    }

    private static function same(mixed $left, mixed $right): bool
    {
        if (gettype($left) !== gettype($right)) {
            return false;
        }
        if ($left instanceof stdClass && $right instanceof stdClass) {
            $left = get_object_vars($left);
            $right = get_object_vars($right);
            ksort($left, SORT_STRING);
            ksort($right, SORT_STRING);
        }
        if (is_array($left) && is_array($right)) {
            if (array_keys($left) !== array_keys($right)) {
                return false;
            }
            foreach ($left as $key => $value) {
                if (! self::same($value, $right[$key])) {
                    return false;
                }
            }

            return true;
        }

        return $left === $right;
    }
}
