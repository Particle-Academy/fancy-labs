<?php

declare(strict_types=1);

namespace Tests\Support;

/** Synthetic transport only: native proof is a separate real-candidate gate. */
final class HashChainEvidence
{
    public static function candidate(): array
    {
        return ['name' => 'particle-academy/fancy-hash-chain', 'commit' => str_repeat('a', 40), 'version' => '0.1.0',
            'files' => ['src/CanonicalJson.php' => str_repeat('b', 64), 'src/HashChain.php' => str_repeat('c', 64)]];
    }

    public static function matrix(?array $candidate = null): array
    {
        $candidate ??= self::candidate();
        $rows = json_decode(file_get_contents(dirname(__DIR__, 2).'/lanes/hash-chain/host/cases.json'), true, flags: JSON_THROW_ON_ERROR)['rows'];
        $proof = ['name' => $candidate['name'], 'commit' => $candidate['commit'], 'loaded_files' => $candidate['files']];
        $head = $rows[3]['hash'];
        $writers = array_map(static fn ($r) => ['seq' => $r['seq'], 'pid' => 100 + $r['seq'], 'hash' => $r['hash'], 'canonical' => $r['canonical'], 'candidate' => $proof], $rows);
        $pass = static fn (int $count, string $hash): array => ['ok' => true, 'checked' => $count, 'head' => $hash];
        $fail = static fn (int $seq, string $problem): array => ['ok' => false, 'checked' => 1, 'head' => $rows[0]['hash'], 'seq' => $seq, 'problem' => $problem];
        $observation = static fn (array $result, int $fetched): array => ['result' => $result, 'stream' => ['type' => 'Generator', 'fetched' => $fetched], 'pid' => 200, 'candidate' => $proof];
        $before = ['count' => 4, 'head' => $head];

        return ['schema' => 'hash-chain-database-v1', 'cost_usd' => 0, 'external_model_calls' => 0,
            'postgres' => ['status' => 'unavailable', 'reason' => 'Synthetic transport has no native server.',
                'cleanup' => ['created' => false, 'database' => null, 'dropped' => null, 'terminated_other_sessions' => false]],
            'captures' => ['sqlite-text' => ['backend' => 'sqlite', 'column' => 'text', 'database_owned' => true,
                'writers' => $writers, 'anchor' => $before,
                'intact' => $observation($pass(4, $head), 4),
                'changed' => $observation($fail(2, 'hash_mismatch'), 2),
                'deleted' => $observation($fail(3, 'sequence_gap'), 2),
                'reordered' => $observation($fail(3, 'sequence_gap'), 2),
                'broken-link' => $observation($fail(2, 'broken_link'), 2),
                'tail' => $observation($pass(3, $rows[2]['hash']), 3),
                'roundtrip' => array_map(static fn ($r) => ['seq' => $r['seq'], 'raw' => $r['raw'], 'column_type' => 'text'], $rows),
                'refusals' => array_map(static fn ($name) => ['name' => $name, 'exception' => 'InvalidArgumentException', 'before' => $before, 'after' => $before], ['float', 'nested-float', 'strict-positive', 'strict-negative'])]]];
    }
}
