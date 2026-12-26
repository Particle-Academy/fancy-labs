<?php

declare(strict_types=1);

namespace App\Lab\HashChain;

final class HashChainBrief
{
    public const SLUG = 'hash-chain-storage-v1';

    public static function get(): array
    {
        return ['slug' => self::SLUG, 'title' => 'Hash chains: multi-process database persistence and retained anchors',
            'brief' => 'Use only the selected fancy-hash-chain Composer candidate in an isolated PHP consumer. Separate processes append four rows to a real SQLite table. Verify by streaming database rows into the public verifier. Check intact, changed, deleted and reordered rows with exact problem and sequence; a removed newest row is accepted by verify alone but rejected by a separately retained head/count. Round-trip empty objects versus lists, numeric-looking keys, emoji and an integer above 2^53. Float and strict-integer refusals leave storage unchanged. Try private PostgreSQL text/json/jsonb; if unavailable, explicitly report why it was not covered. No paid model or network provider calls.',
            'structural' => 'The native driver exits zero, proves selected source bytes and separate writer processes, streams directly from PDO without materializing rows, retains exact independent expected hashes and corruption diagnostics, proves retained-anchor detection, type/integer preservation and unchanged storage on refusals. PostgreSQL availability is explicit; available PostgreSQL must cover text, json and jsonb and must use only an owned throwaway database. A missing scenario or provenance is a failure.',
            'semantic' => 'Deterministic checks only. No model judge; zero paid. Raw jsonb representation may change while canonicalized decoded payloads remain valid.'];
    }
}
