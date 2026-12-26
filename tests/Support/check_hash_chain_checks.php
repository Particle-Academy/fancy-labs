<?php

declare(strict_types=1);
use LabHashChain\Checks;
use Tests\Support\HashChainEvidence;

require __DIR__.'/HashChainEvidence.php';
$source = dirname(__DIR__, 2).'/lanes/hash-chain/host/Checks.php';
if (! is_file($source)) {
    throw new RuntimeException('The database hash-chain evidence checker is missing.');
}
require dirname($source).'/Provenance.php';
require $source;
$candidate = HashChainEvidence::candidate();
$matrix = HashChainEvidence::matrix();
$assert = static function (bool $ok, string $why): void {
    if (! $ok) {
        throw new RuntimeException($why);
    }
};
$assert(Checks::evaluate($matrix, $candidate, 0)['failures'] === [], 'The complete independent transport must pass.');
$changes = [
    'driver' => static function (array &$m): void {
        $m['external_model_calls'] = 1;
    },
    'changed' => static function (array &$m): void {
        $m['captures']['sqlite-text']['changed']['result']['ok'] = true;
    },
    'deleted' => static function (array &$m): void {
        $m['captures']['sqlite-text']['deleted']['result']['seq'] = 2;
    },
    'reordered' => static function (array &$m): void {
        $m['captures']['sqlite-text']['reordered']['result']['problem'] = 'broken_link';
    },
    'streaming' => static function (array &$m): void {
        $m['captures']['sqlite-text']['changed']['stream']['fetched'] = 4;
    },
    'tail-anchor' => static function (array &$m): void {
        $m['captures']['sqlite-text']['anchor'] = ['count' => 3, 'head' => $m['captures']['sqlite-text']['tail']['result']['head']];
    },
    'roundtrip' => static function (array &$m): void {
        $m['captures']['sqlite-text']['roundtrip'][0]['raw'] = '{"purpose":"hash-chain-lab/1","seq":1,"data":{"object":[],"list":[]}}';
    },
    'refusals' => static function (array &$m): void {
        $m['captures']['sqlite-text']['refusals'][0]['after']['count']++;
    },
    'postgres' => static function (array &$m): void {
        $m['postgres'] = ['status' => 'unavailable', 'reason' => ''];
    },
    'separate-processes' => static function (array &$m): void {
        foreach ($m['captures']['sqlite-text']['writers'] as &$w) {
            $w['pid'] = 1;
        }
    },
    'candidate' => static function (array &$m): void {
        $m['captures']['sqlite-text']['intact']['candidate']['commit'] = str_repeat('d', 40);
    },
];
foreach ($changes as $check => $change) {
    $copy = $matrix;
    $change($copy);
    $failures = Checks::evaluate($copy, $candidate, 0)['failures'];
    $assert(in_array($check, array_column($failures, 'check'), true), 'Missing negative evidence check: '.$check);
}
$assert(Checks::evaluate($matrix, $candidate, 17)['failures'] !== [], 'A nonzero process must fail even with plausible evidence.');
echo json_encode(['ok' => true, 'negative_controls' => count($changes) + 1], JSON_THROW_ON_ERROR)."\n";
