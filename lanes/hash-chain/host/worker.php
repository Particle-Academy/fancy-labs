<?php

declare(strict_types=1);

use LabHashChain\Connection;
use LabHashChain\Provenance;
use LabHashChain\Store;

require dirname(__DIR__).'/vendor/autoload.php';
try {
    $job = json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR);
    $private = json_decode(stream_get_contents(STDIN) ?: '{}', true, flags: JSON_THROW_ON_ERROR);
    $pdo = Connection::open($job, $private);
    $mode = $argv[2] ?? '';
    $result = match ($mode) {
        'setup' => (static function () use ($pdo, $job): array {
            Store::setup($pdo, $job);

            return ['database_owned' => true];
        })(),
        'baseline' => (static function () use ($pdo, $job): array {
            Store::saveBaseline($pdo, $job);

            return ['saved' => true];
        })(),
        'append' => (static function () use ($pdo, $job, $argv): array {
            $rows = json_decode(file_get_contents(__DIR__.'/cases.json'), true, flags: JSON_THROW_ON_ERROR)['rows'];
            $row = $rows[(int) ($argv[3] ?? -1)] ?? throw new RuntimeException('Missing append input.');
            $payload = json_decode($row['raw'], false, 512, JSON_THROW_ON_ERROR);

            return Store::append($pdo, $job, $payload, $row['raw']) + ['candidate' => Provenance::loaded(dirname(__DIR__), $job['candidate'])];
        })(),
        'verify' => (static function () use ($pdo, $job, $argv): array {
            Store::scenario($pdo, $job, $argv[3] ?? '');

            return Store::verify($pdo, $job) + ['candidate' => Provenance::loaded(dirname(__DIR__), $job['candidate'])];
        })(),
        'refusals' => ['refusals' => Store::refusals($pdo, $job)],
        default => throw new RuntimeException('Unknown database worker operation.'),
    };
    $pdo = null;
    echo json_encode($result + ['pid' => getmypid()], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
} catch (Throwable $error) {
    echo json_encode(['error_class' => get_class($error), 'sqlstate' => $error instanceof PDOException ? (string) $error->getCode() : null], JSON_THROW_ON_ERROR)."\n";
    exit(1);
}
